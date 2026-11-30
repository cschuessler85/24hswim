<?php
/**
 * @doc-file
 * @doc-id tests.functional.01_auth_login_throttle
 * @doc-kind test-suite
 * @doc-purpose Funktionale Pruefung von Login, CSRF-Schutz am Login und Login-Throttling (Brute-Force).
 * @doc-entry CLI: php tests/functional/01_auth_login_throttle.php
 * @doc-input TH_BASE_URL, Testkonten (TH_USER_ADMIN/TH_PASS_ADMIN).
 * @doc-output PM3-Ergebnis (tests/_results/...json) inkl. Findings.
 * @doc-side-effects Erzeugt fehlgeschlagene Login-Versuche fuer einen Wegwerf-Benutzer (Throttling-Zaehler).
 * @doc-note Nutzt bewusst einen nicht existierenden Benutzer, damit reale Testkonten nicht gesperrt werden.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('functional/01_auth_login_throttle', 'Login, CSRF und Brute-Force-Schutz');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Prueft, ob eine Session als angemeldet gilt (Logout-Menue sichtbar, kein Login-Formular).
 *
 * @doc-function tests.functional.01.th_is_logged_in
 * @doc-purpose Erkennt den angemeldeten Zustand anhand der Admin-Seite.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @return bool true, wenn angemeldet.
 */
function th_is_logged_in(string $cookies, string $base): bool
{
    $r = th_http('GET', $base . '/admin.php', ['cookies' => $cookies, 'follow' => true]);
    if ($r['status'] === 0) {
        return false;
    }
    if (str_contains($r['body'], 'name="login_username"')) {
        return false; // Login-Formular sichtbar => nicht angemeldet
    }
    return str_contains($r['body'], 'logout') || str_contains($r['body'], 'Abmelden');
}

// --- 1) Erfolgreicher Login --------------------------------------------------
$admin = th_login((string)th_cfg('TH_USER_ADMIN', 'admin_root'), (string)th_cfg('TH_PASS_ADMIN', ''), $base);
$loggedIn = $admin['ok'] && th_is_logged_in($admin['cookies'], $base);
th_check('Login: gueltige Zugangsdaten erzeugen Session', $loggedIn, 'HTTP ' . $admin['status'], 'kritisch', 'Login-Flow pruefen.');

// --- 2) Falsches Passwort ----------------------------------------------------
$badCookies = th_session('bad_pass');
$csrf = th_fetch_csrf($base . '/admin.php', $badCookies);
$bad = th_http('POST', $base . '/admin.php', [
    'cookies' => $badCookies,
    'post'    => ['login_username' => (string)th_cfg('TH_USER_ADMIN', 'admin_root'), 'login_password' => 'definitiv-falsch', 'csrf_token' => (string)$csrf],
    'follow'  => true,
]);
th_check('Login: falsches Passwort erzeugt keine Session', !th_is_logged_in($badCookies, $base), 'HTTP ' . $bad['status'], 'kritisch', 'Auth-Logik pruefen.');

// --- 3) CSRF-Schutz am Login -------------------------------------------------
$noCsrfCookies = th_session('no_csrf');
$noCsrf = th_http('POST', $base . '/admin.php', [
    'cookies' => $noCsrfCookies,
    'post'    => ['login_username' => (string)th_cfg('TH_USER_ADMIN', 'admin_root'), 'login_password' => (string)th_cfg('TH_PASS_ADMIN', '')],
    'follow'  => true,
]);
$csrfBlocked = $noCsrf['status'] === 403 || !th_is_logged_in($noCsrfCookies, $base);
th_check('Login: POST ohne CSRF-Token wird blockiert', $csrfBlocked, 'HTTP ' . $noCsrf['status'], 'kritisch', 'csrf_token_verify im Login-Pfad erzwingen.');

// --- 4) Brute-Force / Throttling --------------------------------------------
$throwUser = 'th_bruteforce_user';
$throttleCookies = th_session('throttle');
$csrfT = th_fetch_csrf($base . '/admin.php', $throttleCookies);
$times = [];
$blockedAfter = null;
for ($i = 1; $i <= 8; $i++) {
    $t0 = microtime(true);
    $r = th_http('POST', $base . '/admin.php', [
        'cookies' => $throttleCookies,
        'post'    => ['login_username' => $throwUser, 'login_password' => 'falsch' . $i, 'csrf_token' => (string)$csrfT],
        'follow'  => true,
        'timeout' => 20,
    ]);
    $times[] = round((microtime(true) - $t0) * 1000, 1);
    if ($blockedAfter === null && ($r['status'] === 429 || str_contains($r['body'], 'zu viele') || str_contains($r['body'], 'gesperrt'))) {
        $blockedAfter = $i;
    }
}
$last = end($times);
$first = $times[0];
th_metric('login_throttle_attempts', 8, 'Versuche');
th_metric('login_throttle_first_ms', $first, 'ms');
th_metric('login_throttle_last_ms', $last, 'ms');
th_check(
    'Throttling: Reaktion verlangsamt sich oder sperrt nach Mehrfachfehlern',
    $blockedAfter !== null || $last >= ($first * 1.5),
    'erste=' . $first . 'ms letzte=' . $last . 'ms blockiert_nach=' . ($blockedAfter ?? 'n/a'),
    'hoch',
    'Login-Throttling-Schwellen pruefen (5/IP+User, 25/IP, 900s Sperre).'
);

th_resilience($blockedAfter !== null || $last >= ($first * 1.5) ? 3 : 1, 'Login-Schutz');
th_finish();
exit(th_exit_code());
