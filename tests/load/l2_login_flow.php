<?php
/**
 * @doc-file
 * @doc-id tests.load.l2_login_flow
 * @doc-kind test-suite
 * @doc-purpose Lasttest fuer wiederholte Login-/Logout-Zyklen mit einem gueltigen Testkonto; misst die
 *             Login-Dauer (p50/p95), prueft die Erfolgsquote und ein korrektes Session-Ende.
 * @doc-entry CLI: php tests/load/l2_login_flow.php
 * @doc-input TH_BASE_URL, TH_USER_VIEWER/TH_PASS_VIEWER, TH_LOAD_LOGIN_CYCLES, TH_LOAD_LOGIN_P95_MS.
 * @doc-output PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Erzeugt und beendet HTTP-Sessions (Cookie-Jars) gegen das Zielsystem.
 * @doc-note Es werden ausschliesslich erfolgreiche Logins ausgefuehrt (keine Fehlversuche in Serie),
 *           um das Login-Throttling des Zielsystems nicht auszuloesen.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('load/l2_login_flow', 'Login-/Logout-Zyklus unter Wiederholung');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$user = (string)th_cfg('TH_USER_VIEWER', 'viewer_tim');
$pass = (string)th_cfg('TH_PASS_VIEWER', '');
if ($pass === '') {
    th_skip('Login-Testkonto konfiguriert (TH_USER_VIEWER/TH_PASS_VIEWER)', 'Kein Passwort gesetzt.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$cycles   = max(1, (int)th_cfg('TH_LOAD_LOGIN_CYCLES', 20));
$p95Limit = (float)th_cfg('TH_LOAD_LOGIN_P95_MS', 2000);

$loginTimes   = [];
$loginOk      = 0;
$logoutOk     = 0;
$sessionEnded = null;

for ($i = 1; $i <= $cycles; $i++) {
    $t0    = microtime(true);
    $login = th_login($user, $pass, $base);
    $loginTimes[] = round((microtime(true) - $t0) * 1000.0, 3);

    if (!$login['ok']) {
        continue;
    }
    $loginOk++;

    $csrf = th_fetch_csrf($base . '/admin.php', $login['cookies']);
    $r = th_http('POST', $base . '/admin.php', [
        'cookies' => $login['cookies'],
        'post'    => ['action' => 'logout', 'csrf_token' => (string)$csrf],
        'follow'  => true,
    ]);
    if ((int)$r['status'] === 200) {
        $logoutOk++;
    }

    if ($sessionEnded === null) {
        $after = th_http('GET', $base . '/admin.php', ['cookies' => $login['cookies'], 'follow' => true]);
        $sessionEnded = str_contains($after['body'], 'login_username');
    }
}

$pct = th_percentiles($loginTimes);

th_metric('login.cycles', $cycles, 'Zyklen');
th_metric('login.success', $loginOk, 'Logins');
th_metric('login.logout_ok', $logoutOk, 'Logouts');
th_metric('login.p50_ms', (float)$pct['p50'], 'ms');
th_metric('login.p95_ms', (float)$pct['p95'], 'ms');
th_metric('login.max_ms', (float)$pct['max'], 'ms');

$okLogins = th_check(
    'Login-Zyklus: alle Logins erfolgreich',
    $loginOk === $cycles,
    $loginOk . '/' . $cycles . ' erfolgreich',
    'hoch',
    'Login-Flow und Testkonto pruefen.'
);
$okP95 = th_check(
    'Login-Zyklus: p95 unter ' . $p95Limit . ' ms',
    (float)$pct['p95'] < $p95Limit,
    'p50=' . $pct['p50'] . 'ms p95=' . $pct['p95'] . 'ms',
    'mittel',
    'Passwort-Hashing (Argon2id) und Session-Handling pruefen.'
);
$okLogout = th_check(
    'Login-Zyklus: Logout beendet die Session',
    $sessionEnded === true,
    $sessionEnded === true ? 'Login-Formular nach Logout sichtbar' : 'Session weiterhin aktiv oder nicht pruefbar',
    'hoch',
    'auth_clear_session() im Logout-Pfad pruefen.'
);

$passes = (int)$okLogins + (int)$okP95 + (int)$okLogout;
th_resilience($passes === 3 ? 4 : ($passes === 2 ? 3 : ($passes === 1 ? 2 : 1)), 'Login-Zyklus');

th_finish();
exit(th_exit_code());
