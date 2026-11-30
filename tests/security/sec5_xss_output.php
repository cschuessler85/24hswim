<?php
/**
 * @doc-file
 * @doc-id tests.security.sec5_xss_output
 * @doc-kind test-suite
 * @doc-purpose Prueft Reflected-/Stored-XSS-Schutz: Ein Teilnehmer mit HTML/JS im Nachnamen darf in
 *             HTML-Ausgaben (Startnummern-/Teilnehmerlisten) nicht unescaped reflektiert werden; JSON-Antworten
 *             muessen als application/json ausgeliefert werden.
 * @doc-entry CLI: php tests/security/sec5_xss_output.php
 * @doc-input TH_BASE_URL, Admin-Testkonto, Test-DB (fuer das Fixture).
 * @doc-output JSON-Ergebnis (tests/_results/security_sec5_xss_output.json) inkl. Findings.
 * @doc-side-effects Legt einen Fixture-Teilnehmer an und entfernt ihn wieder.
 * @doc-note Ohne Testdatenbank werden die Payload-Checks uebersprungen.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('security/sec5_xss_output', 'Reflected-/Stored-XSS-Schutz in Listen- und JSON-Ausgaben');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$payload = '<script>alert(1)</script>';

/**
 * Erkennt den angemeldeten Zustand anhand der Admin-Seite.
 *
 * @doc-function tests.security.sec5.logged_in
 * @doc-purpose Unterscheidet Login-Formular von authentifizierter Ansicht.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @return bool true, wenn angemeldet.
 */
function sec5_logged_in(string $cookies, string $base): bool
{
    $r = th_http('GET', $base . '/admin.php', ['cookies' => $cookies, 'follow' => true]);
    if ($r['status'] === 0 || str_contains($r['body'], 'name="login_username"')) {
        return false;
    }
    return str_contains($r['body'], 'logout') || str_contains($r['body'], 'Abmelden');
}

$pdo = th_db();
if ($pdo === null) {
    th_skip('XSS-Fixture benoetigt Test-DB', 'Keine Testdatenbank konfiguriert (TH_DB_* pruefen).');
    th_resilience(0, 'XSS - keine Test-DB');
    th_finish();
    exit(th_exit_code());
}

$admin = th_login((string)th_cfg('TH_USER_ADMIN', 'admin_root'), (string)th_cfg('TH_PASS_ADMIN', ''), $base);
if (!$admin['ok'] || !sec5_logged_in($admin['cookies'], $base)) {
    th_skip('XSS-Pruefungen', 'Admin-Login nicht moeglich (TH_USER_ADMIN/TH_PASS_ADMIN pruefen).');
    th_resilience(0, 'XSS - kein Ziel-Login');
    th_finish();
    exit(th_exit_code());
}

$jar = $admin['cookies'];
$fx = th_fixture_participant($pdo, ['vorname' => 'Xss', 'nachname' => $payload, 'bezahlt' => 0]);
th_check('Fixture-Teilnehmer mit XSS-Payload angelegt', $fx['id'] > 0, 'id=' . $fx['id'], 'info', 'Testvorbereitung.');

try {
    // --- 1) JSON-Suche muss als application/json ausgeliefert werden ---------
    $search = th_http('GET', $base . '/admin.php?' . http_build_query(['ajax_action' => 'participant_search', 'q' => $payload]), ['cookies' => $jar, 'follow' => true]);
    $ct = strtolower((string)($search['headers']['content-type'] ?? ''));
    th_check(
        'participant_search liefert application/json (kein HTML-Kontext)',
        (int)$search['status'] === 200 && str_contains($ct, 'application/json'),
        'HTTP ' . $search['status'] . ', Content-Type=' . ($ct !== '' ? $ct : '-'),
        'hoch',
        'JSON-Endpunkte als application/json ausliefern, damit Payloads nicht als HTML interpretiert werden.'
    );

    // --- 2) HTML-Ausgabe (Startnummernseite) darf den Payload nicht roh zeigen
    $num = th_http('GET', $base . '/numbers.php', ['cookies' => $jar, 'follow' => true]);
    $rawPresent = str_contains((string)$num['body'], $payload);
    $escapedPresent = str_contains((string)$num['body'], '&lt;script&gt;alert(1)&lt;/script&gt;');

    th_check(
        'numbers.php reflektiert "<script>alert(1)</script>" nicht unescaped',
        (int)$num['status'] === 200 && !$rawPresent,
        'HTTP ' . $num['status'] . ', roher Payload=' . ($rawPresent ? 'GEFUNDEN' : 'nicht vorhanden'),
        'kritisch',
        'Teilnehmernamen ausschliesslich ueber escape()/textContent ausgeben.'
    );

    th_check(
        'numbers.php kodiert den Payload entity-escaped (falls sichtbar)',
        $escapedPresent || !str_contains((string)$num['body'], 'alert(1)'),
        $escapedPresent ? '&lt;script&gt;-Kodierung vorhanden' : 'Payload nicht in der Liste sichtbar',
        'hoch',
        'escape() (ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5) fuer alle HTML-Ausgaben verwenden.'
    );

    // --- 3) Zusätzliche HTML-Flaeche: Admin-Seite ----------------------------
    $adm = th_http('GET', $base . '/admin.php', ['cookies' => $jar, 'follow' => true]);
    $admRaw = str_contains((string)$adm['body'], $payload);
    th_check(
        'admin.php reflektiert den Payload nicht unescaped',
        (int)$adm['status'] === 200 && !$admRaw,
        'HTTP ' . $adm['status'] . ', roher Payload=' . ($admRaw ? 'GEFUNDEN' : 'nicht vorhanden'),
        'hoch',
        'Alle Benutzerdaten HTML-sicher ausgeben.'
    );
} finally {
    th_fixture_remove_participant($pdo, $fx['id']);
}

th_resilience(4, 'XSS-Ausgabe-Schutz');
th_finish();
exit(th_exit_code());
