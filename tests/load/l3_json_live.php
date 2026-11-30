<?php
/**
 * @doc-file
 * @doc-id tests.load.l3_json_live
 * @doc-kind test-suite
 * @doc-purpose Lasttest fuer das angemeldete Polling von dashboard/json_live.php?format=json mit begrenzter
 *             Nebenlaeufigkeit; prueft HTTP-Status, JSON-Gueltigkeit, Antwortgroesse und Latenz-Perzentile.
 * @doc-entry CLI: php tests/load/l3_json_live.php
 * @doc-input TH_BASE_URL, TH_USER_VIEWER/TH_PASS_VIEWER, TH_LOAD_CONCURRENCY, TH_LOAD_REQUESTS,
 *            TH_LOAD_SESSION_POOL, TH_LOAD_P95_MS.
 * @doc-output PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Meldet Test-Sessions an und fragt die JSON-Route mehrfach ab.
 * @doc-note Es wird ein kleiner Session-Pool genutzt, damit die parallelen Anfragen nicht durch das
 *           serverseitige Session-Locking serialisiert werden.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('load/l3_json_live', 'Angemeldetes Polling der Live-JSON-Route');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$user = (string)th_cfg('TH_USER_VIEWER', 'viewer_tim');
$pass = (string)th_cfg('TH_PASS_VIEWER', '');
if ($pass === '') {
    th_skip('Login-Testkonto konfiguriert (TH_USER_VIEWER/TH_PASS_VIEWER)', 'Kein Passwort gesetzt.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$concurrency = max(1, (int)th_cfg('TH_LOAD_CONCURRENCY', 10));
$total       = max(1, (int)th_cfg('TH_LOAD_REQUESTS', 200));
$poolSize    = max(1, min($concurrency, (int)th_cfg('TH_LOAD_SESSION_POOL', 10)));
$p95Limit    = (float)th_cfg('TH_LOAD_P95_MS', 1500);

$sessions = [];
for ($i = 0; $i < $poolSize; $i++) {
    $login = th_login($user, $pass, $base);
    if (!$login['ok']) {
        break;
    }
    $sessions[] = $login['cookies'];
}
if ($sessions === []) {
    th_skip('Angemeldete Live-Session verfuegbar', 'Login als Viewer fehlgeschlagen.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$url = $base . '/dashboard/json_live.php?format=json';
$requests = [];
for ($i = 0; $i < $total; $i++) {
    $requests[] = [
        'method' => 'GET',
        'url'    => $url,
        'opt'    => [
            'cookies' => $sessions[$i % count($sessions)],
            'headers' => ['Accept' => 'application/json'],
            'follow'  => true,
        ],
    ];
}

$t0       = microtime(true);
$results  = th_http_multi($requests, $concurrency);
$duration = microtime(true) - $t0;

if ($results === []) {
    th_bail_setup('curl_multi nicht verfuegbar oder keine Antwort erhalten.');
}

$times      = [];
$status200  = 0;
$validJson  = 0;
$errors     = 0;
$bytesTotal = 0;
foreach ($results as $r) {
    $times[] = (float)$r['time_ms'];
    $status  = (int)$r['status'];
    $body    = (string)$r['body'];
    $bytesTotal += strlen($body);
    if ($status === 200) {
        $status200++;
    } else {
        $errors++;
    }
    if (is_array(json_decode($body, true))) {
        $validJson++;
    }
}

$pct      = th_percentiles($times);
$tp       = th_throughput(count($results), $duration, $errors);
$avgBytes = count($results) > 0 ? (int)round($bytesTotal / count($results)) : 0;

th_metric('json_live.session_pool', count($sessions), 'Sessions');
th_metric('json_live.requests', (int)$tp['requests'], 'Anfragen');
th_metric('json_live.rps', (float)$tp['rps'], 'req/s');
th_metric('json_live.error_rate', (float)$tp['error_rate'], '%');
th_metric('json_live.p50_ms', (float)$pct['p50'], 'ms');
th_metric('json_live.p95_ms', (float)$pct['p95'], 'ms');
th_metric('json_live.p99_ms', (float)$pct['p99'], 'ms');
th_metric('json_live.avg_response_bytes', $avgBytes, 'B');

$ok200 = th_check(
    'Live-JSON: alle Anfragen mit HTTP 200',
    $status200 === count($results),
    $status200 . '/' . count($results) . ' mit HTTP 200',
    'hoch',
    'Berechtigung participants.read und Bootstrap der JSON-Route pruefen.'
);
$okJson = th_check(
    'Live-JSON: alle Antworten gueltiges JSON',
    $validJson === count($results),
    $validJson . '/' . count($results) . ' gueltig',
    'hoch',
    'JSON-Ausgabe der Route (format=json) pruefen.'
);
$okP95 = th_check(
    'Live-JSON: p95 unter ' . $p95Limit . ' ms',
    (float)$pct['p95'] < $p95Limit,
    'p50=' . $pct['p50'] . 'ms p95=' . $pct['p95'] . 'ms (Groesse ~' . $avgBytes . 'B)',
    'mittel',
    'live_load_overview() und DB-Indizes pruefen.'
);

$passes = (int)$ok200 + (int)$okJson + (int)$okP95;
th_resilience($passes === 3 ? 4 : ($passes === 2 ? 3 : ($passes === 1 ? 2 : 1)), 'Live-JSON unter Last');

th_finish();
exit(th_exit_code());
