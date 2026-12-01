<?php
/**
 * @doc-file
 * @doc-id tests.lane_counter.01_action_load
 * @doc-kind test-suite
 * @doc-purpose Lasttest der LaneCounter-Aktionsroute: parallele Lese-Kommandos (GETB/GET) ueber curl_multi
 *             mit Session-Pool; Messung von Latenz-Perzentilen, Durchsatz, Fehlerrate und Antwortgroesse.
 * @doc-entry CLI: php tests/lane_counter/01_action_load.php
 * @doc-input TH_LC_URL, TH_LC_USER, TH_LC_PASS, TH_LC_CONCURRENCY, TH_LC_REQUESTS, TH_LC_SESSION_POOL,
 *            TH_LC_P95_MS, TH_LC_MAX_ERROR_PERCENT, TH_ABORT_RAM_PERCENT, TH_ABORT_LOAD, TH_ABORT_DISK_PERCENT.
 * @doc-output PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Sendet viele POST /action (nur lesende Kommandos) an die LaneCounter-Instanz.
 * @doc-note Es werden ausschliesslich lesende Kommandos (GETB/GET) gesendet; der Host wird ueber
 *           Abbruchschwellen geschuetzt. Ohne konfiguriertes Ziel endet die Suite sauber als SKIP.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';
require_once dirname(__DIR__) . '/lib/lanecounter.php';

th_boot('lane_counter/01_action_load', 'LaneCounter Aktionsroute unter paralleler Last');

$base = lc_url();
th_require_target($base, 'LaneCounter');

$user = (string)th_cfg('TH_LC_USER', 'admin');
$pass = (string)th_cfg('TH_LC_PASS', '');
if ($pass === '') {
    th_skip('LaneCounter-Login konfiguriert (TH_LC_USER/TH_LC_PASS)', 'Kein Passwort gesetzt.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$concurrency = max(1, (int)th_cfg('TH_LC_CONCURRENCY', 15));
$total       = max(1, (int)th_cfg('TH_LC_REQUESTS', 200));
$poolSize    = max(1, min($concurrency, (int)th_cfg('TH_LC_SESSION_POOL', $concurrency)));
$p95Limit    = (float)th_cfg('TH_LC_P95_MS', 1500);
$errMax      = (float)th_cfg('TH_LC_MAX_ERROR_PERCENT', 1.0);
$ramLimit    = (float)th_cfg('TH_ABORT_RAM_PERCENT', 85);
$loadLimit   = (float)th_cfg('TH_ABORT_LOAD', 8.0);
$diskLimit   = (float)th_cfg('TH_ABORT_DISK_PERCENT', 90);

// Session-Pool: je paralleler Client eine eigene Session (sonst serialisiert PHP-Session-Locking).
$sessions = [];
for ($i = 0; $i < $poolSize; $i++) {
    $login = lc_login($user, $pass, $base);
    if (!$login['ok']) {
        break;
    }
    $sessions[] = $login['cookies'];
}
if ($sessions === []) {
    th_skip('Angemeldete LaneCounter-Session verfuegbar', 'Login fehlgeschlagen (TH_LC_USER/TH_LC_PASS pruefen).');
    th_finish();
    exit(TH_EXIT_SKIP);
}

// Lesemix: ueberwiegend bahnbezogene Reads (GETB), ergaenzt um Tabellen-Reads (GET).
$requests = [];
for ($i = 0; $i < $total; $i++) {
    $cookies = $sessions[$i % count($sessions)];
    if ($i % 4 === 3) {
        $cmd = ['kommando' => 'GET', 'parameter' => [], 'timestamp' => lc_ts()];
    } else {
        $cmd = ['kommando' => 'GETB', 'parameter' => [1, 2, 3], 'timestamp' => lc_ts()];
    }
    $requests[] = [
        'method' => 'POST',
        'url'    => $base . '/action',
        'opt'    => [
            'cookies' => $cookies,
            'json'    => [$cmd],
            'follow'  => false,
            'headers' => ['Accept' => 'application/json'],
        ],
    ];
}

$preAbort = lc_host_abort($ramLimit, $loadLimit, $diskLimit);
if ($preAbort !== null) {
    th_finding('hoch', 'LC-STRESS', 'Lastlauf vorab abgebrochen', 'Host-Schutzschwelle erreicht: ' . $preAbort, 'Last reduzieren bzw. Host-Ressourcen pruefen.');
    th_resilience(1, 'Vorab-Abbruch wegen Host-Schwelle');
    th_finish();
    exit(th_exit_code());
}

$t0       = microtime(true);
$results  = th_http_multi($requests, $concurrency);
$duration = microtime(true) - $t0;

if ($results === []) {
    th_bail_setup('curl_multi nicht verfuegbar oder keine Antwort erhalten - Lastlauf nicht moeglich.');
}

$times      = [];
$errors     = 0;
$validJson  = 0;
$bytesTotal = 0;
foreach ($results as $r) {
    $times[] = (float)$r['time_ms'];
    $status  = (int)$r['status'];
    $body    = (string)$r['body'];
    $bytesTotal += strlen($body);
    if ($r['error'] !== '' || $status === 0 || $status >= 400) {
        $errors++;
    }
    $decoded = json_decode($body, true);
    if (is_array($decoded) && (array_key_exists('results', $decoded) || array_key_exists('updates', $decoded))) {
        $validJson++;
    }
}

$pct      = th_percentiles($times);
$tp       = th_throughput(count($results), $duration, $errors);
$avgBytes = count($results) > 0 ? (int)round($bytesTotal / count($results)) : 0;

th_metric('lc_load.session_pool', count($sessions), 'Sessions');
th_metric('lc_load.concurrency', $concurrency, 'parallel');
th_metric('lc_load.requests', (int)$tp['requests'], 'Anfragen');
th_metric('lc_load.rps', (float)$tp['rps'], 'req/s');
th_metric('lc_load.error_rate', (float)$tp['error_rate'], '%');
th_metric('lc_load.p50_ms', (float)$pct['p50'], 'ms');
th_metric('lc_load.p90_ms', (float)$pct['p90'], 'ms');
th_metric('lc_load.p95_ms', (float)$pct['p95'], 'ms');
th_metric('lc_load.p99_ms', (float)$pct['p99'], 'ms');
th_metric('lc_load.max_ms', (float)$pct['max'], 'ms');
th_metric('lc_load.avg_response_bytes', $avgBytes, 'B');

$okErr = th_check(
    'LC-Last: Fehlerrate unter ' . $errMax . ' %',
    (float)$tp['error_rate'] < $errMax,
    'Fehlerrate=' . $tp['error_rate'] . '% (' . $errors . '/' . count($results) . ')',
    'hoch',
    'Fehlerursachen im LaneCounter-Log pruefen und Kapazitaet (PHP-FPM/DB) anpassen.'
);
$okP95 = th_check(
    'LC-Last: p95 unter ' . $p95Limit . ' ms',
    (float)$pct['p95'] < $p95Limit,
    'p50=' . $pct['p50'] . 'ms p95=' . $pct['p95'] . 'ms p99=' . $pct['p99'] . 'ms',
    'mittel',
    'Indizes/Queries der Aktionsroute und PHP-FPM-Pool pruefen.'
);
$okJson = th_check(
    'LC-Last: alle Antworten plausibles JSON',
    $validJson === count($results),
    $validJson . '/' . count($results) . ' plausibel',
    'mittel',
    'Antwortformat (results/updates) der Aktionsroute pruefen.'
);

$postAbort = lc_host_abort($ramLimit, $loadLimit, $diskLimit);
if ($postAbort !== null) {
    th_finding('hoch', 'LC-STRESS', 'Host-Schwelle nach Lastlauf erreicht', 'Host-Schutzschwelle erreicht: ' . $postAbort, 'Last reduzieren bzw. Host-Ressourcen pruefen.');
}

$passes = (int)$okErr + (int)$okP95 + (int)$okJson;
$score  = $passes === 3 ? 4 : ($passes === 2 ? 3 : ($passes === 1 ? 2 : 1));
if ($postAbort !== null) {
    $score = min($score, 2);
}
th_resilience($score, 'LaneCounter Aktionsroute unter Last');

th_finish();
exit(th_exit_code());
