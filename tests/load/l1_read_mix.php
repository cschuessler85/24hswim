<?php
/**
 * @doc-file
 * @doc-id tests.load.l1_read_mix
 * @doc-kind test-suite
 * @doc-purpose Lasttest fuer den Lese-Mix der oeffentlichen Seiten (index.php, impressum.php): parallele
 *             Anfragen ueber curl_multi, Laufzeit-Perzentile und Durchsatz zur Kapazitaetsbewertung.
 * @doc-entry CLI: php tests/load/l1_read_mix.php
 * @doc-input TH_BASE_URL, TH_LOAD_CONCURRENCY, TH_LOAD_REQUESTS, TH_LOAD_P95_MS, TH_LOAD_MAX_ERROR_PERCENT.
 * @doc-output PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Fuehrt zahlreiche oeffentliche HTTP-GETs aus; keine Datenbankaenderungen.
 * @doc-note Alle Lastparameter kommen aus th_cfg(); das Zielsystem wird nur mit begrenzter Nebenlaeufigkeit
 *           belastet. Ohne erreichbares Ziel beendet sich die Suite als SKIP.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('load/l1_read_mix', 'Lese-Mix oeffentlicher Seiten unter Last');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$concurrency = max(1, (int)th_cfg('TH_LOAD_CONCURRENCY', 10));
$total       = max(1, (int)th_cfg('TH_LOAD_REQUESTS', 200));
$p95Limit    = (float)th_cfg('TH_LOAD_P95_MS', 1500);
$errRateMax  = (float)th_cfg('TH_LOAD_MAX_ERROR_PERCENT', 1.0);

$paths = ['/index.php', '/impressum.php'];
$requests = [];
for ($i = 0; $i < $total; $i++) {
    $requests[] = [
        'method' => 'GET',
        'url'    => $base . $paths[$i % count($paths)],
        'opt'    => ['follow' => true, 'timeout' => (int)th_cfg('TH_HTTP_TIMEOUT', 15)],
    ];
}

$ramBefore  = th_ram_percent();
$loadBefore = th_load1();

$t0       = microtime(true);
$results  = th_http_multi($requests, $concurrency);
$duration = microtime(true) - $t0;

if ($results === []) {
    th_bail_setup('curl_multi nicht verfuegbar oder keine Antwort erhalten - Lastlauf nicht moeglich.');
}

$times      = [];
$errors     = 0;
$nonSuccess = 0;
foreach ($results as $r) {
    $times[] = (float)$r['time_ms'];
    $status  = (int)$r['status'];
    if ($r['error'] !== '' || $status === 0 || $status >= 400) {
        $errors++;
    }
    if ($status < 200 || $status >= 400) {
        $nonSuccess++;
    }
}

$pct = th_percentiles($times);
$tp  = th_throughput(count($results), $duration, $errors);

th_metric('load.concurrency', $concurrency, 'parallel');
th_metric('load.requests', (int)$tp['requests'], 'Anfragen');
th_metric('load.duration_s', (float)$tp['duration_s'], 's');
th_metric('load.rps', (float)$tp['rps'], 'req/s');
th_metric('load.error_rate', (float)$tp['error_rate'], '%');
th_metric('load.p50_ms', (float)$pct['p50'], 'ms');
th_metric('load.p90_ms', (float)$pct['p90'], 'ms');
th_metric('load.p95_ms', (float)$pct['p95'], 'ms');
th_metric('load.p99_ms', (float)$pct['p99'], 'ms');
th_metric('load.max_ms', (float)$pct['max'], 'ms');
if ($ramBefore !== null) {
    th_metric('load.ram_before', $ramBefore, '%');
}
if ($loadBefore !== null) {
    th_metric('load.load_before', $loadBefore, '');
}

$okErrors = th_check(
    'Lese-Mix: Fehlerrate unter ' . $errRateMax . ' %',
    (float)$tp['error_rate'] < $errRateMax,
    'Fehlerrate=' . $tp['error_rate'] . '% (' . $errors . '/' . count($results) . ')',
    'hoch',
    'Fehlerursachen im Serverlog pruefen und Kapazitaet/Caching anpassen.'
);
$okP95 = th_check(
    'Lese-Mix: p95 unter ' . $p95Limit . ' ms',
    (float)$pct['p95'] < $p95Limit,
    'p50=' . $pct['p50'] . 'ms p95=' . $pct['p95'] . 'ms p99=' . $pct['p99'] . 'ms',
    'mittel',
    'OPcache/Caching pruefen und Nebenlaeufigkeit des Webservers erhoehen.'
);
$okStatus = th_check(
    'Lese-Mix: alle Anfragen mit HTTP 2xx/3xx',
    $nonSuccess === 0,
    $nonSuccess . ' von ' . count($results) . ' ohne 2xx/3xx',
    'mittel',
    'Fehlerhafte Antworten (4xx/5xx) untersuchen.'
);

$passes = (int)$okErrors + (int)$okP95 + (int)$okStatus;
th_resilience($passes === 3 ? 4 : ($passes === 2 ? 3 : ($passes === 1 ? 2 : 1)), 'Lese-Mix unter Last');

th_finish();
exit(th_exit_code());
