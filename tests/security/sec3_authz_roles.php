<?php
/**
 * @doc-file
 * @doc-id tests.security.sec3_authz_roles
 * @doc-kind test-suite
 * @doc-purpose Prueft die rollenbasierte Autorisierung ("Deny by Default") fuer Admin-AJAX, Startnummern-,
 *             Export- und Live-Endpunkte inklusive Daten-Gegenprobe in der Testdatenbank.
 * @doc-entry CLI: php tests/security/sec3_authz_roles.php
 * @doc-input TH_BASE_URL, Testkonten TH_USER_VIEWER/CASHIER/ORGA (jeweils mit TH_PASS_*), optional Test-DB.
 * @doc-output JSON-Ergebnis (tests/_results/security_sec3_authz_roles.json) inkl. Findings.
 * @doc-side-effects Legt bei vorhandener Test-DB einen Fixture-Teilnehmer an und entfernt ihn wieder.
 * @doc-note Fehlende Rollen-Logins werden uebersprungen, nie als FAIL gewertet.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('security/sec3_authz_roles', 'Rollenbasierte Autorisierung (Deny by Default)');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Erkennt den angemeldeten Zustand anhand der Admin-Seite.
 *
 * @doc-function tests.security.sec3.logged_in
 * @doc-purpose Unterscheidet Login-Formular von authentifizierter Ansicht.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @return bool true, wenn angemeldet.
 */
function sec3_logged_in(string $cookies, string $base): bool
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
 * Meldet eine Rolle an und liefert Cookie-Jar oder Leerstring.
 *
 * @doc-function tests.security.sec3.login_role
 * @doc-purpose Robuster Rollen-Login fuer Autorisierungstests.
 * @param string $userKey Config-Key des Benutzers.
 * @param string $passKey Config-Key des Passworts.
 * @param string $base Basis-URL.
 * @return string Cookie-Jar oder Leerstring.
 */
function sec3_login_role(string $userKey, string $passKey, string $base): string
{
    $res = th_login((string)th_cfg($userKey, ''), (string)th_cfg($passKey, ''), $base);
    return ($res['ok'] && sec3_logged_in($res['cookies'], $base)) ? $res['cookies'] : '';
}

$viewer = sec3_login_role('TH_USER_VIEWER', 'TH_PASS_VIEWER', $base);
$cashier = sec3_login_role('TH_USER_CASHIER', 'TH_PASS_CASHIER', $base);
$orga = sec3_login_role('TH_USER_ORGA', 'TH_PASS_ORGA', $base);

// --- 1) Viewer: keinerlei Schreibrechte --------------------------------------
if ($viewer !== '') {
    $csrf = (string)(th_fetch_csrf($base . '/admin.php', $viewer) ?? '');

    $up = th_http('POST', $base . '/admin.php', [
        'cookies' => $viewer,
        'post'    => ['ajax_action' => 'update_participant', 'csrf_token' => $csrf, 'id' => '0', 'vorname' => 'T', 'nachname' => 'X', 'volljaehrig' => '1', 'geschlecht' => 'Divers'],
        'follow'  => true,
    ]);
    th_check(
        'viewer darf update_participant nicht (403)',
        (int)$up['status'] === 403,
        'HTTP ' . $up['status'],
        'kritisch',
        'participants.edit nur fuer berechtigte Rollen; Deny by Default.'
    );

    $paid = th_http('POST', $base . '/admin.php', [
        'cookies' => $viewer,
        'post'    => ['ajax_action' => 'mark_paid', 'csrf_token' => $csrf, 'code' => 'ZZZ-INVALID'],
        'follow'  => true,
    ]);
    th_check(
        'viewer darf mark_paid nicht (403)',
        (int)$paid['status'] === 403,
        'HTTP ' . $paid['status'],
        'kritisch',
        'payments.mark/numbers.assign nicht an viewer vergeben.'
    );

    // DB-Gegenprobe: viewer-Loeschversuch darf den Teilnehmer nicht entfernen.
    $pdo = th_db();
    if ($pdo !== null) {
        $fx = th_fixture_participant($pdo, ['nachname' => 'AuthzProbe']);
        try {
            $del = th_http('POST', $base . '/admin.php', [
                'cookies' => $viewer,
                'post'    => ['ajax_action' => 'delete_participant', 'csrf_token' => $csrf, 'id' => (string)$fx['id']],
                'follow'  => true,
            ]);
            $stillThere = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM teilnehmer WHERE id = ?', [$fx['id']]) === 1;
            th_check(
                'viewer darf delete_participant nicht und Teilnehmer bleibt erhalten',
                (int)$del['status'] === 403 && $stillThere,
                'HTTP ' . $del['status'] . ', vorhanden=' . ($stillThere ? 'ja' : 'NEIN'),
                'kritisch',
                'Teilnehmer-Loeschung ausschliesslich fuer Admin (Rolle + CSRF).'
            );
        } finally {
            th_fixture_remove_participant($pdo, $fx['id']);
        }
    } else {
        th_skip('viewer delete_participant (DB-Gegenprobe)', 'Keine Testdatenbank konfiguriert.');
    }
} else {
    th_skip('Viewer-Autorisierung', 'Viewer-Login nicht moeglich (TH_USER_VIEWER/TH_PASS_VIEWER pruefen).');
}

// --- 2) Cashier: mark_paid ja, update_participant/user_action nein -----------
if ($cashier !== '') {
    $csrf = (string)(th_fetch_csrf($base . '/admin.php', $cashier) ?? '');

    // mark_paid: Autorisierung greift; mit ungueltigem Code folgt 400 (nicht 403) => Berechtigung vorhanden.
    $paid = th_http('POST', $base . '/admin.php', [
        'cookies' => $cashier,
        'post'    => ['ajax_action' => 'mark_paid', 'csrf_token' => $csrf, 'code' => 'ZZZ-INVALID'],
        'follow'  => true,
    ]);
    th_check(
        'cashier darf mark_paid (Autorisierung passiert, kein 403)',
        (int)$paid['status'] !== 403 && (int)$paid['status'] !== 0,
        'HTTP ' . $paid['status'],
        'hoch',
        'cashier benoetigt payments.mark und numbers.assign.'
    );

    $up = th_http('POST', $base . '/admin.php', [
        'cookies' => $cashier,
        'post'    => ['ajax_action' => 'update_participant', 'csrf_token' => $csrf, 'id' => '0', 'vorname' => 'T', 'nachname' => 'X', 'volljaehrig' => '1', 'geschlecht' => 'Divers'],
        'follow'  => true,
    ]);
    th_check(
        'cashier darf update_participant nicht (403)',
        (int)$up['status'] === 403,
        'HTTP ' . $up['status'],
        'hoch',
        'participants.edit nicht an cashier vergeben.'
    );

    $pdo = th_db();
    $usersBefore = $pdo !== null ? (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM users') : null;
    $userAct = th_http('POST', $base . '/admin.php', [
        'cookies' => $cashier,
        'post'    => ['user_action' => 'create_user', 'csrf_token' => $csrf, 'new_username' => 'th_authz_probe', 'new_password' => 'Test@Authz1!', 'new_role' => 'viewer'],
        'follow'  => true,
    ]);
    $denied = (int)$userAct['status'] === 403 || str_contains((string)$userAct['body'], 'Zugriff verweigert');
    if ($usersBefore !== null) {
        $usersAfter = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM users');
        $denied = $denied && ($usersBefore === $usersAfter);
    }
    th_check(
        'cashier darf user_action nicht (Zugriff verweigert, kein Nutzer angelegt)',
        $denied,
        'HTTP ' . $userAct['status'],
        'kritisch',
        'users.manage ausschliesslich fuer Admin.'
    );
} else {
    th_skip('Cashier-Autorisierung', 'Cashier-Login nicht moeglich (TH_USER_CASHIER/TH_PASS_CASHIER pruefen).');
}

// --- 3) Orga: update_participant ja, user_action nein ------------------------
if ($orga !== '') {
    $csrf = (string)(th_fetch_csrf($base . '/admin.php', $orga) ?? '');

    // update_participant: Autorisierung greift; id=0 ergibt 400 (nicht 403) => Berechtigung vorhanden.
    $up = th_http('POST', $base . '/admin.php', [
        'cookies' => $orga,
        'post'    => ['ajax_action' => 'update_participant', 'csrf_token' => $csrf, 'id' => '0', 'vorname' => 'T', 'nachname' => 'X', 'volljaehrig' => '1', 'geschlecht' => 'Divers'],
        'follow'  => true,
    ]);
    th_check(
        'orga darf update_participant (Autorisierung passiert, kein 403)',
        (int)$up['status'] !== 403 && (int)$up['status'] !== 0,
        'HTTP ' . $up['status'],
        'hoch',
        'orga benoetigt participants.edit.'
    );

    $userAct = th_http('POST', $base . '/admin.php', [
        'cookies' => $orga,
        'post'    => ['user_action' => 'create_user', 'csrf_token' => $csrf, 'new_username' => 'th_authz_probe2', 'new_password' => 'Test@Authz2!', 'new_role' => 'viewer'],
        'follow'  => true,
    ]);
    $denied = (int)$userAct['status'] === 403 || str_contains((string)$userAct['body'], 'Zugriff verweigert');
    th_check(
        'orga darf user_action nicht (Zugriff verweigert)',
        $denied,
        'HTTP ' . $userAct['status'],
        'kritisch',
        'users.manage ausschliesslich fuer Admin.'
    );
} else {
    th_skip('Orga-Autorisierung', 'Orga-Login nicht moeglich (TH_USER_ORGA/TH_PASS_ORGA pruefen).');
}

// --- 4) Nicht angemeldet: geschuetzte Endpunkte sperren ----------------------
$anonJar = th_session('sec3_anon');

$anonNum = th_http('GET', $base . '/numbers.php', ['cookies' => $anonJar]);
$numLocation = strtolower((string)($anonNum['headers']['location'] ?? ''));
$anonNumBlocked = in_array((int)$anonNum['status'], [301, 302, 303, 307, 308], true) && str_contains($numLocation, 'admin.php');
th_check(
    'numbers.php ohne Login -> Redirect zum Login',
    $anonNumBlocked,
    'HTTP ' . $anonNum['status'] . ', Location=' . ($numLocation !== '' ? $numLocation : '-'),
    'hoch',
    'Nicht angemeldete Zugriffe auf geschuetzte Seiten auf den Login umleiten.'
);

$anonExp = th_http('GET', $base . '/export.php?action=export', ['cookies' => $anonJar]);
th_check(
    'export.php ohne Login -> 403',
    (int)$anonExp['status'] === 403,
    'HTTP ' . $anonExp['status'],
    'hoch',
    'Export nur mit exports.participants zulassen.'
);

$anonJson = th_http('GET', $base . '/dashboard/json_live.php?format=json', ['cookies' => $anonJar]);
th_check(
    'json_live.php ohne Login -> 403',
    (int)$anonJson['status'] === 403,
    'HTTP ' . $anonJson['status'],
    'hoch',
    'Live-Daten nur mit participants.read zulassen.'
);

th_resilience(4, 'AuthZ');
th_finish();
exit(th_exit_code());
