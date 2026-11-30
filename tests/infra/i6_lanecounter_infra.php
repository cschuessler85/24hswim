<?php
/**
 * @doc-file
 * @doc-id tests.infra.i6_lanecounter_infra
 * @doc-kind test-suite
 * @doc-purpose Prueft die LaneCounter-Infrastruktur (PHP-Variante) rein lesend: Erreichbarkeit und
 *             plausibler HTTP-Status von /login, /action bzw. /v1, dass /admin ohne Anmeldung nicht offen
 *             ist und dass sensible Antworten einen no-store-Cache-Header tragen.
 * @doc-entry CLI: php tests/infra/i6_lanecounter_infra.php
 * @doc-input TH_LC_URL (LaneCounter-Testinstanz).
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel;
 *             Exit-Code 0=OK, 1=FAIL, 3=SKIP (kein Ziel).
 * @doc-side-effects Nur lesende HTTP-GET-Anfragen; keine schreibenden Zugriffe auf LaneCounter.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('infra/i6_lanecounter_infra', 'LaneCounter-Infrastruktur (lesend)');

$lc = rtrim((string)th_cfg('TH_LC_URL', ''), '/');
th_require_target($lc, 'LaneCounter');

$fails = 0;

// --- 1) /login erreichbar mit plausibler Antwort ----------------------------
$login = th_http('GET', $lc . '/login', ['follow' => false, 'timeout' => (int)th_cfg('TH_HTTP_TIMEOUT', 15)]);
th_metric('lc_login_status', $login['status'], 'HTTP');
if (!th_check(
    'LaneCounter /login antwortet plausibel (< 500)',
    $login['status'] > 0 && $login['status'] < 500,
    'HTTP ' . $login['status'],
    'mittel',
    'LaneCounter-Webserver und Routing fuer /login pruefen.'
)) {
    $fails++;
}

// --- 2) /admin ohne Anmeldung nicht offen -----------------------------------
$admin = th_http('GET', $lc . '/admin', ['follow' => false, 'timeout' => 12]);
th_metric('lc_admin_status', $admin['status'], 'HTTP');
$hasLoginForm = preg_match('/type=["\']password["\']/i', $admin['body']) === 1;
$adminOpen = $admin['status'] === 200 && !$hasLoginForm;
if (!th_check(
    'LaneCounter /admin ohne Anmeldung nicht offen',
    !$adminOpen,
    'HTTP ' . $admin['status'] . ($hasLoginForm ? ' (Login-Formular)' : ''),
    'hoch',
    'Adminbereich hinter Authentifizierung legen (kein offener Zugriff ohne Login).'
)) {
    $fails++;
}

// --- 3) /v1 (bzw. /action) antwortet ohne Serverfehler ----------------------
$v1 = th_http('GET', $lc . '/v1', ['follow' => false, 'timeout' => 12]);
if ($v1['status'] === 0) {
    $v1 = th_http('GET', $lc . '/action', ['follow' => false, 'timeout' => 12]);
    th_metric('lc_action_status', $v1['status'], 'HTTP');
    $v1Label = '/action';
} else {
    th_metric('lc_v1_status', $v1['status'], 'HTTP');
    $v1Label = '/v1';
}
if (!th_check(
    'LaneCounter ' . $v1Label . ' antwortet ohne 5xx',
    $v1['status'] > 0 && $v1['status'] < 500,
    'HTTP ' . $v1['status'],
    'mittel',
    'LaneCounter-API-Route (' . $v1Label . ') pruefen.'
)) {
    $fails++;
}

// --- 4) no-store-Cache-Header auf sensiblen Antworten -----------------------
$cc = strtolower((string)($login['headers']['cache-control'] ?? ''));
if (!th_check(
    'LaneCounter liefert Cache-Control: no-store',
    str_contains($cc, 'no-store'),
    $cc === '' ? 'kein Cache-Control-Header' : $cc,
    'niedrig',
    'Fuer sensible LaneCounter-Antworten Cache-Control: no-store setzen.'
)) {
    $fails++;
}

$score = match (true) {
    $fails === 0 => 4,
    $fails <= 1  => 3,
    $fails <= 2  => 2,
    default      => 0,
};
th_resilience($score, 'LaneCounter-Infrastruktur: ' . ($fails === 0 ? 'plausibel' : $fails . ' Fund(e)'));

th_finish();
exit(th_exit_code());
