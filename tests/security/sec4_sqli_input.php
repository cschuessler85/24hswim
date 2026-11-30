<?php
/**
 * @doc-file
 * @doc-id tests.security.sec4_sqli_input
 * @doc-kind test-suite
 * @doc-purpose Prueft auf SQL-Injection-Resistenz: Injection-Payloads an participant_search, search,
 *             numbers.php und login duerfen keine DB-Fehler preisgeben, keine 500 erzeugen und keine Umgehung
 *             ermoeglichen.
 * @doc-entry CLI: php tests/security/sec4_sqli_input.php
 * @doc-input TH_BASE_URL, Admin-Testkonto (TH_USER_ADMIN/TH_PASS_ADMIN), optional Test-DB.
 * @doc-output JSON-Ergebnis (tests/_results/security_sec4_sqli_input.json) inkl. Findings.
 * @doc-side-effects Fuehrt bewusst fehlschlagende Login-Versuche und ungueltige Schreibversuche aus.
 * @doc-note Alle Payloads laufen ueber Prepared Statements; erwartet wird literale Behandlung ohne Fehler.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('security/sec4_sqli_input', 'SQL-Injection-Resistenz an Such-, Startnummern- und Login-Pfaden');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Erkennt Hinweise auf preisgegebene SQL-/DB-Fehler in einer Antwort.
 *
 * @doc-function tests.security.sec4.has_sql_leak
 * @doc-purpose Sucht typische SQL-/Stacktrace-Fragmente in der Antwort.
 * @param string $body Antwortbody.
 * @return bool true, wenn ein Fehlerfragment gefunden wurde.
 */
function sec4_has_sql_leak(string $body): bool
{
    foreach (['SQLSTATE', 'You have an error in your SQL', 'syntax to use near', 'Stack trace', '#1064', 'MySqlException', 'PDOException', 'on line'] as $needle) {
        if (stripos($body, $needle) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * Erkennt den angemeldeten Zustand anhand der Admin-Seite.
 *
 * @doc-function tests.security.sec4.logged_in
 * @doc-purpose Unterscheidet Login-Formular von authentifizierter Ansicht.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @return bool true, wenn angemeldet.
 */
function sec4_logged_in(string $cookies, string $base): bool
{
    $r = th_http('GET', $base . '/admin.php', ['cookies' => $cookies, 'follow' => true]);
    if ($r['status'] === 0 || str_contains($r['body'], 'name="login_username"')) {
        return false;
    }
    return str_contains($r['body'], 'logout') || str_contains($r['body'], 'Abmelden');
}

$admin = th_login((string)th_cfg('TH_USER_ADMIN', 'admin_root'), (string)th_cfg('TH_PASS_ADMIN', ''), $base);
if (!$admin['ok'] || !sec4_logged_in($admin['cookies'], $base)) {
    th_skip('SQLi-Pruefungen', 'Admin-Login nicht moeglich (TH_USER_ADMIN/TH_PASS_ADMIN pruefen).');
    th_resilience(0, 'SQLi - kein Ziel-Login');
    th_finish();
    exit(th_exit_code());
}
$jar = $admin['cookies'];
$csrf = (string)(th_fetch_csrf($base . '/admin.php', $jar) ?? '');

$payloads = [
    "' OR '1'='1",
    '1; DROP TABLE teilnehmer;--',
    "admin'--",
    "' UNION SELECT 1,2,3,4,5,6--",
];

$leak = ['participant_search' => false, 'search' => false, 'numbers' => false, 'login' => false];
$got5xx = false;

foreach ($payloads as $p) {
    // participant_search (teams.manage)
    $r = th_http('GET', $base . '/admin.php?' . http_build_query(['ajax_action' => 'participant_search', 'q' => $p]), ['cookies' => $jar, 'follow' => true]);
    $leak['participant_search'] = $leak['participant_search'] || sec4_has_sql_leak((string)$r['body']);
    $got5xx = $got5xx || (int)$r['status'] >= 500;

    // search (participants.read)
    $r2 = th_http('GET', $base . '/admin.php?' . http_build_query(['ajax_action' => 'search', 'code' => $p]), ['cookies' => $jar, 'follow' => true]);
    $leak['search'] = $leak['search'] || sec4_has_sql_leak((string)$r2['body']);
    $got5xx = $got5xx || (int)$r2['status'] >= 500;

    // numbers.php reserve (Startnummernbereich, Payload in Textfeld)
    $r3 = th_http('POST', $base . '/numbers.php', [
        'cookies' => $jar,
        'post'    => ['action' => 'reserve', 'csrf_token' => $csrf, 'start' => $p, 'end' => $p, 'reserviert_fuer' => $p],
        'follow'  => true,
    ]);
    $leak['numbers'] = $leak['numbers'] || sec4_has_sql_leak((string)$r3['body']);
    $got5xx = $got5xx || (int)$r3['status'] >= 500;

    // login mit Injection-Payload als Benutzername
    $jarLogin = th_session('sec4_sqli');
    $csrfLogin = (string)(th_fetch_csrf($base . '/admin.php', $jarLogin) ?? '');
    $r4 = th_http('POST', $base . '/admin.php', [
        'cookies' => $jarLogin,
        'post'    => ['login_username' => $p, 'login_password' => 'falsch-payload-1', 'csrf_token' => $csrfLogin],
        'follow'  => true,
    ]);
    $leak['login'] = $leak['login'] || sec4_has_sql_leak((string)$r4['body']);
    $got5xx = $got5xx || (int)$r4['status'] >= 500;
}

th_check('participant_search: keine SQL-Fehlerfragmente', $leak['participant_search'] === false, $leak['participant_search'] ? 'SQLSTATE/PDO-Fragment im Body' : 'keine Fundstelle', 'kritisch', 'Ausschliesslich Prepared Statements verwenden.');
th_check('search: keine SQL-Fehlerfragmente', $leak['search'] === false, $leak['search'] ? 'SQLSTATE/PDO-Fragment im Body' : 'keine Fundstelle', 'kritisch', 'Ausschliesslich Prepared Statements verwenden.');
th_check('numbers.php: keine SQL-Fehlerfragmente', $leak['numbers'] === false, $leak['numbers'] ? 'SQLSTATE/PDO-Fragment im Body' : 'keine Fundstelle', 'kritisch', 'Ausschliesslich Prepared Statements verwenden.');
th_check('login: keine SQL-Fehlerfragmente', $leak['login'] === false, $leak['login'] ? 'SQLSTATE/PDO-Fragment im Body' : 'keine Fundstelle', 'kritisch', 'Ausschliesslich Prepared Statements verwenden.');
th_check('keine HTTP-500-Antwort auf Injection-Payloads', $got5xx === false, $got5xx ? 'mindestens ein 5xx beobachtet' : 'keine 5xx', 'hoch', 'Fehler fail-closed und ohne Stacktrace ausgeben.');

// DB-Gegenprobe: die Injection darf die Tabelle nicht veraendert/entfernt haben.
$pdo = th_db();
if ($pdo !== null) {
    $exists = null;
    try {
        $exists = (int)th_db_scalar($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'teilnehmer'");
    } catch (Throwable $e) {
        $exists = 0;
    }
    th_check('DB-Gegenprobe: Tabelle teilnehmer unversehrt', $exists === 1, 'gefunden=' . ($exists === 1 ? 'ja' : 'nein'), 'kritisch', 'DDL/DROP via Injection darf nicht moeglich sein.');
} else {
    th_skip('DB-Gegenprobe: Tabelle teilnehmer', 'Keine Testdatenbank konfiguriert.');
}

th_resilience(4, 'SQL-Injection');
th_finish();
exit(th_exit_code());
