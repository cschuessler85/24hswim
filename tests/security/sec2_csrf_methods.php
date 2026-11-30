<?php
/**
 * @doc-file
 * @doc-id tests.security.sec2_csrf_methods
 * @doc-kind test-suite
 * @doc-purpose Prueft CSRF-Schutz und HTTP-Methodenbeschraenkung schreibender Endpunkte (update_participant,
 *             mark_paid, numbers.php, bridge.php) gegen fehlende bzw. falsche CSRF-Token und GET-Aufrufe.
 * @doc-entry CLI: php tests/security/sec2_csrf_methods.php
 * @doc-input TH_BASE_URL, Admin-Testkonto (TH_USER_ADMIN/TH_PASS_ADMIN).
 * @doc-output JSON-Ergebnis (tests/_results/security_sec2_csrf_methods.json) inkl. Findings.
 * @doc-side-effects Sendet absichtlich ungueltige Schreibversuche; erwartet werden Abwehrantworten ohne
 *                  Datenwirkung.
 * @doc-note Endpunkte liefern bei CSRF-Fehler bewusst 403 (JSON) bzw. eine Fehlermeldung im HTML.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('security/sec2_csrf_methods', 'CSRF-Schutz und HTTP-Methoden schreibender Endpunkte');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Erkennt den angemeldeten Zustand anhand der Admin-Seite.
 *
 * @doc-function tests.security.sec2.logged_in
 * @doc-purpose Unterscheidet Login-Formular von authentifizierter Ansicht.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @return bool true, wenn angemeldet.
 */
function sec2_logged_in(string $cookies, string $base): bool
{
    $r = th_http('GET', $base . '/admin.php', ['cookies' => $cookies, 'follow' => true]);
    if ($r['status'] === 0) {
        return false;
    }
    if (str_contains($r['body'], 'name="login_username"')) {
        return false;
    }
    return str_contains($r['body'], 'logout') || str_contains($r['body'], 'Abmelden');
}

/**
 * Bewertet, ob ein Schreibversuch nachweislich NICHT ausgefuehrt wurde.
 *
 * @doc-function tests.security.sec2.blocked
 * @doc-purpose Blockiert = Abwehrstatus ODER Erfolgsmarker fehlt im Body.
 * @param array<string,mixed> $r Antwortarray aus th_http.
 * @param string $successNeedle Textbaustein einer erfolgreichen Ausfuehrung.
 * @return bool true, wenn nichts ausgefuehrt wurde.
 */
function sec2_blocked(array $r, string $successNeedle): bool
{
    if ((int)$r['status'] === 0) {
        return false;
    }
    if (in_array((int)$r['status'], [400, 401, 403, 405, 413], true)) {
        return true;
    }
    return !str_contains((string)$r['body'], $successNeedle);
}

$admin = th_login((string)th_cfg('TH_USER_ADMIN', 'admin_root'), (string)th_cfg('TH_PASS_ADMIN', ''), $base);
if (!$admin['ok'] || !sec2_logged_in($admin['cookies'], $base)) {
    th_skip('CSRF/Methoden-Pruefungen', 'Admin-Login nicht moeglich (TH_USER_ADMIN/TH_PASS_ADMIN pruefen).');
    th_resilience(0, 'CSRF/Methoden - kein Ziel-Login');
    th_finish();
    exit(th_exit_code());
}

$jar = $admin['cookies'];
$csrf = (string)(th_fetch_csrf($base . '/admin.php', $jar) ?? '');

// --- 1) Fehlender CSRF-Token: JSON-Endpunkte -> 403 --------------------------
$upNoCsrf = th_http('POST', $base . '/admin.php', [
    'cookies' => $jar,
    'post'    => ['ajax_action' => 'update_participant', 'id' => '0', 'vorname' => 'T', 'nachname' => 'X', 'volljaehrig' => '1', 'geschlecht' => 'Divers'],
    'follow'  => true,
]);
th_check(
    'update_participant ohne CSRF -> 403',
    (int)$upNoCsrf['status'] === 403,
    'HTTP ' . $upNoCsrf['status'],
    'hoch',
    'csrf_token_verify vor jeder Datenwirkung erzwingen.'
);

$paidNoCsrf = th_http('POST', $base . '/admin.php', [
    'cookies' => $jar,
    'post'    => ['ajax_action' => 'mark_paid', 'code' => 'ZZZ-INVALID'],
    'follow'  => true,
]);
th_check(
    'mark_paid ohne CSRF -> 403',
    (int)$paidNoCsrf['status'] === 403,
    'HTTP ' . $paidNoCsrf['status'],
    'hoch',
    'csrf_token_verify vor jeder Datenwirkung erzwingen.'
);

// --- 2) Falscher CSRF-Token: JSON-Endpunkte -> 403 ---------------------------
$fake = 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef';
$upBadCsrf = th_http('POST', $base . '/admin.php', [
    'cookies' => $jar,
    'post'    => ['ajax_action' => 'update_participant', 'csrf_token' => $fake, 'id' => '0', 'vorname' => 'T', 'nachname' => 'X', 'volljaehrig' => '1', 'geschlecht' => 'Divers'],
    'follow'  => true,
]);
th_check(
    'update_participant mit falschem CSRF -> 403',
    (int)$upBadCsrf['status'] === 403,
    'HTTP ' . $upBadCsrf['status'],
    'hoch',
    'csrf_token_verify muss falsche Token zeitkonstant ablehnen.'
);

$paidBadCsrf = th_http('POST', $base . '/admin.php', [
    'cookies' => $jar,
    'post'    => ['ajax_action' => 'mark_paid', 'csrf_token' => $fake, 'code' => 'ZZZ-INVALID'],
    'follow'  => true,
]);
th_check(
    'mark_paid mit falschem CSRF -> 403',
    (int)$paidBadCsrf['status'] === 403,
    'HTTP ' . $paidBadCsrf['status'],
    'hoch',
    'csrf_token_verify muss falsche Token zeitkonstant ablehnen.'
);

// --- 3) HTML-Endpunkte: numbers.php / bridge.php ohne CSRF -------------------
$numNoCsrf = th_http('POST', $base . '/numbers.php', [
    'cookies' => $jar,
    'post'    => ['action' => 'free', 'nummer' => '1'],
    'follow'  => true,
]);
th_check(
    'numbers.php action=free ohne CSRF -> nicht ausgefuehrt',
    sec2_blocked($numNoCsrf, 'freigegeben'),
    'HTTP ' . $numNoCsrf['status'],
    'hoch',
    'CSRF-Pruefung im numbers.php-Schreibpfad erzwingen.'
);

$numBadCsrf = th_http('POST', $base . '/numbers.php', [
    'cookies' => $jar,
    'post'    => ['action' => 'free', 'nummer' => '1', 'csrf_token' => $fake],
    'follow'  => true,
]);
th_check(
    'numbers.php action=free mit falschem CSRF -> nicht ausgefuehrt',
    sec2_blocked($numBadCsrf, 'freigegeben'),
    'HTTP ' . $numBadCsrf['status'],
    'hoch',
    'CSRF-Pruefung im numbers.php-Schreibpfad erzwingen.'
);

$bridgeNoCsrf = th_http('POST', $base . '/bridge.php', [
    'cookies' => $jar,
    'post'    => ['action' => 'run'],
    'follow'  => true,
]);
th_check(
    'bridge.php action=run ohne CSRF -> nicht ausgefuehrt',
    sec2_blocked($bridgeNoCsrf, 'Brücke ausgeführt'),
    'HTTP ' . $bridgeNoCsrf['status'],
    'hoch',
    'CSRF-Pruefung im bridge.php-Schreibpfad erzwingen.'
);

// --- 4) GET auf schreibende AJAX-Endpunkte -> 405 ----------------------------
$upGet = th_http('GET', $base . '/admin.php?ajax_action=update_participant&id=0', ['cookies' => $jar, 'follow' => true]);
th_check(
    'GET auf update_participant -> 405 (app_require_post)',
    (int)$upGet['status'] === 405,
    'HTTP ' . $upGet['status'],
    'hoch',
    'app_require_post() vor Schreiblogik aufrufen.'
);

$paidGet = th_http('GET', $base . '/admin.php?ajax_action=mark_paid&code=ZZZ', ['cookies' => $jar, 'follow' => true]);
th_check(
    'GET auf mark_paid -> 405 (app_require_post)',
    (int)$paidGet['status'] === 405,
    'HTTP ' . $paidGet['status'],
    'hoch',
    'app_require_post() vor Schreiblogik aufrufen.'
);

th_resilience(4, 'CSRF/Methoden');
th_finish();
exit(th_exit_code());
