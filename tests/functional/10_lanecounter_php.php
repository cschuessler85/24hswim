<?php
/**
 * @doc-file
 * @doc-id tests.functional.10_lanecounter_php
 * @doc-kind test-suite
 * @doc-purpose Funktionale Pruefung der LaneCounter-PHP-Variante rein lesend: erreichbare Login-Seite
 *             mit Passwortfeld, plausible Antwort der Aktions-/API-Route (/action bzw. /v1) und
 *             optionaler Smoke-Test der Python-Legacy-Variante.
 * @doc-entry CLI: php tests/functional/10_lanecounter_php.php
 * @doc-input TH_LC_URL (LaneCounter-PHP-Testinstanz) sowie optional TH_LC_PY_URL (Python-Legacy).
 * @doc-output PM3-Ergebnis (tests/_results/...json) inkl. Findings und Resilience-Ampel.
 * @doc-side-effects Ausschliesslich lesende HTTP-GET-Anfragen; keine schreibenden Zugriffe.
 * @doc-note Die Python-Legacy-Variante wird nur bei gesetzter TH_LC_PY_URL geprueft, sonst uebersprungen.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('functional/10_lanecounter_php', 'LaneCounter PHP-Variante (lesend)');

$lc = rtrim((string)th_cfg('TH_LC_URL', ''), '/');
th_require_target($lc, 'LaneCounter');

$score = 1;

// 1) Login-Seite erreichbar und mit Passwortfeld ----------------------------
$login = th_http('GET', $lc . '/login', ['follow' => true, 'timeout' => (int)th_cfg('TH_HTTP_TIMEOUT', 15)]);
$hasLoginForm = preg_match('/type=["\']password["\']/i', $login['body']) === 1;
$loginOk = $login['status'] > 0 && $login['status'] < 500 && $hasLoginForm;
th_metric('lc_login_status', $login['status'], 'HTTP');
th_check(
    'LaneCounter: /login liefert eine Login-Seite',
    $loginOk,
    'HTTP ' . $login['status'] . ($hasLoginForm ? ' (Passwortfeld vorhanden)' : ' (kein Passwortfeld)'),
    'hoch',
    'Login-Route der LaneCounter-PHP-Variante pruefen.'
);

// 2) Aktions-/API-Route ohne Serverfehler -----------------------------------
$action = th_http('GET', $lc . '/action', ['follow' => false, 'timeout' => 12]);
$routeLabel = '/action';
if ($action['status'] === 0) {
    $action = th_http('GET', $lc . '/v1', ['follow' => false, 'timeout' => 12]);
    $routeLabel = '/v1';
}
$actionOk = $action['status'] > 0 && $action['status'] < 500;
th_metric('lc_action_status', $action['status'], 'HTTP');
th_check(
    'LaneCounter: ' . $routeLabel . ' antwortet ohne Serverfehler',
    $actionOk,
    'HTTP ' . $action['status'],
    'mittel',
    'Aktions-/API-Route (' . $routeLabel . ') der LaneCounter-PHP-Variante pruefen.'
);

// 3) Python-Legacy-Variante (optional) --------------------------------------
$py = rtrim((string)th_cfg('TH_LC_PY_URL', ''), '/');
if ($py === '') {
    th_skip('LaneCounter: Python-Legacy-Smoke', 'TH_LC_PY_URL nicht konfiguriert.');
} else {
    $pyR = th_http('GET', $py, ['follow' => true, 'timeout' => 12]);
    $pyOk = $pyR['status'] > 0 && $pyR['status'] < 500;
    th_metric('lc_py_status', $pyR['status'], 'HTTP');
    th_check(
        'LaneCounter: Python-Legacy-Variante antwortet plausibel',
        $pyOk,
        'HTTP ' . $pyR['status'],
        'niedrig',
        'Python-/Flask-Legacy-Instanz pruefen.'
    );
}

if ($loginOk && $actionOk) {
    $score = 3;
}
th_resilience($score, 'LaneCounter PHP-Variante');
th_finish();
exit(th_exit_code());
