<?php
/**
 * @doc-file
 * @doc-id tests.functional.03_numbers_reserve_free
 * @doc-kind test-suite
 * @doc-purpose Funktionale Pruefung der Startnummern-Verwaltung ueber numbers.php: Bereich reservieren,
 *             einzelne Nummer freigeben, Ablehnung ungueltiger Reservierungen und Rechtepruefung.
 * @doc-entry CLI: php tests/functional/03_numbers_reserve_free.php
 * @doc-input TH_BASE_URL, Testkonten (TH_USER_ADMIN/TH_PASS_ADMIN, TH_USER_VIEWER/TH_PASS_VIEWER), Test-DB.
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings.
 * @doc-side-effects Reserviert und gibt Startnummern in einem Testbereich der (guarded) Test-DB frei.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('functional/03_numbers_reserve_free', 'Startnummern: reservieren/freigeben inkl. Validierung und Rechte');

$base = th_base_url();
th_require_target($base, 'Check Deck');
$pdo = th_db_required();

/**
 * Setzt einen Startnummernbereich auf den Status 'frei' zurueck (deterministische Testausgangslage).
 *
 * @doc-function tests.functional.03.th03_reset_range
 * @doc-purpose Stellt einen Testbereich konsistent frei, damit Reservierungen reproduzierbar laufen.
 * @doc-param PDO $pdo Datenbankverbindung.
 * @doc-param int $start Erste Nummer des Bereichs.
 * @doc-param int $end Letzte Nummer des Bereichs.
 * @return void
 * @doc-note Direkter Testdaten-Reset nur gegen die gegardete Test-DB.
 */
function th03_reset_range(PDO $pdo, int $start, int $end): void
{
    try {
        $pdo->prepare('UPDATE teilnehmer SET startnummer = NULL WHERE startnummer BETWEEN ? AND ?')->execute([$start, $end]);
        $pdo->prepare("UPDATE startnummern SET status = 'frei', reserviert_fuer = NULL, team_id = NULL, teilnehmer_id = NULL WHERE nummer BETWEEN ? AND ?")->execute([$start, $end]);
    } catch (Throwable $e) {
        // Reset best effort.
    }
}

$start = 980;
$end = 985;
$teamLabel = 'ReservierungsTeam' . random_int(10000, 99999);

try {
    // --- Login als admin (Rechte numbers.reserve, -unassign, -assign) -------
    $admin = th_login((string)th_cfg('TH_USER_ADMIN', 'admin_root'), (string)th_cfg('TH_PASS_ADMIN', ''), $base);
    th_check('Login admin: gueltige Zugangsdaten erzeugen Session', $admin['ok'], 'HTTP ' . $admin['status'], 'hoch', 'Admin-Testkonto/Passwort pruefen.');

    $csrf = th_fetch_csrf($base . '/admin.php', $admin['cookies']);
    th_check(
        'CSRF-Token der Admin-Session ermittelbar',
        is_string($csrf) && $csrf !== '',
        is_string($csrf) ? 'Token vorhanden' : 'Kein csrf_token-Feld gefunden',
        'hoch',
        'csrf_token im eingeloggten Admin-Formular pruefen.'
    );

    // --- Ausgangslage herstellen und Bereich reservieren --------------------
    th03_reset_range($pdo, $start, $end);
    $reserve = th_http('POST', $base . '/numbers.php', [
        'cookies' => $admin['cookies'],
        'post'    => [
            'csrf_token'     => (string)$csrf,
            'action'         => 'reserve',
            'start'          => (string)$start,
            'end'            => (string)$end,
            'reserviert_fuer' => $teamLabel,
        ],
        'follow' => true,
    ]);
    $reservedCount = (int)th_db_scalar($pdo, "SELECT COUNT(*) FROM startnummern WHERE nummer BETWEEN ? AND ? AND status = 'reserviert'", [$start, $end]);
    th_check(
        'numbers.php reserve reserviert den Bereich (DB-verifiziert)',
        $reservedCount === ($end - $start + 1) && str_contains($reserve['body'], 'erfolgreich'),
        'HTTP ' . $reserve['status'] . ' reserviert=' . $reservedCount,
        'mittel',
        'Reservierungslogik pruefen.'
    );

    // --- Eine Nummer freigeben ----------------------------------------------
    $free = th_http('POST', $base . '/numbers.php', [
        'cookies' => $admin['cookies'],
        'post'    => ['csrf_token' => (string)$csrf, 'action' => 'free', 'nummer' => (string)$start],
        'follow'  => true,
    ]);
    $freeStatus = th_db_scalar($pdo, 'SELECT status FROM startnummern WHERE nummer = ?', [$start]);
    th_check(
        'numbers.php free gibt eine Nummer wieder frei (DB-verifiziert)',
        $freeStatus === 'frei',
        'HTTP ' . $free['status'] . ' status=' . (string)$freeStatus,
        'mittel',
        'Freigabe-Logik pruefen.'
    );

    // --- Negativtest: ungueltige Reservierung (start>end bzw. >999) ---------
    $invLabel = 'Ungueltig' . random_int(10000, 99999);
    $inv1 = th_http('POST', $base . '/numbers.php', [
        'cookies' => $admin['cookies'],
        'post'    => ['csrf_token' => (string)$csrf, 'action' => 'reserve', 'start' => '500', 'end' => '400', 'reserviert_fuer' => $invLabel],
        'follow'  => true,
    ]);
    $inv2 = th_http('POST', $base . '/numbers.php', [
        'cookies' => $admin['cookies'],
        'post'    => ['csrf_token' => (string)$csrf, 'action' => 'reserve', 'start' => '100', 'end' => '1000', 'reserviert_fuer' => $invLabel],
        'follow'  => true,
    ]);
    $invReserved = (int)th_db_scalar($pdo, "SELECT COUNT(*) FROM startnummern WHERE reserviert_fuer = ? AND status = 'reserviert'", [$invLabel]);
    th_check(
        'numbers.php reserve lehnt ungueltige Bereiche ab (start>end bzw. >999)',
        str_contains($inv1['body'], 'Ungültige Eingabe') && str_contains($inv2['body'], 'Ungültige Eingabe') && $invReserved === 0,
        'HTTP ' . $inv1['status'] . '/' . $inv2['status'] . ' reserviert=' . $invReserved,
        'mittel',
        'Eingabevalidierung (start>=1, end<=999, start<=end) pruefen.'
    );

    // --- Rechtepruefung: viewer darf reserve nicht --------------------------
    $viewer = th_login((string)th_cfg('TH_USER_VIEWER', 'viewer_tim'), (string)th_cfg('TH_PASS_VIEWER', ''), $base);
    th_check('Login viewer: gueltige Zugangsdaten erzeugen Session', $viewer['ok'], 'HTTP ' . $viewer['status'], 'hoch', 'Viewer-Testkonto/Passwort pruefen.');
    $viewerCsrf = th_fetch_csrf($base . '/admin.php', $viewer['cookies']);
    $vRun = th_http('POST', $base . '/numbers.php', [
        'cookies' => $viewer['cookies'],
        'post'    => ['csrf_token' => (string)$viewerCsrf, 'action' => 'reserve', 'start' => '960', 'end' => '961', 'reserviert_fuer' => 'ViewerTest'],
        'follow'  => true,
    ]);
    $viewerBlocked = (int)$vRun['status'] === 403 || stripos($vRun['body'], 'Zugriff verweigert') !== false;
    $viewerReserved = (int)th_db_scalar($pdo, "SELECT COUNT(*) FROM startnummern WHERE nummer BETWEEN 960 AND 961 AND reserviert_fuer = 'ViewerTest' AND status = 'reserviert'", []);
    th_check(
        'viewer darf reserve nicht (verweigert, keine Reservierung)',
        $viewerBlocked && $viewerReserved === 0,
        'HTTP ' . $vRun['status'] . ' reserviert=' . $viewerReserved,
        'kritisch',
        'Rechtepruefung numbers.reserve (Deny by Default) pruefen.'
    );

    th_resilience(4, 'Startnummern-Verwaltung inkl. Validierung und Rechtepruefung');
} finally {
    // --- Teardown: Testbereich freigeben und Testteam entfernen -------------
    th03_reset_range($pdo, $start, $end);
    try {
        $pdo->prepare('DELETE FROM teams WHERE name = ?')->execute([$teamLabel]);
    } catch (Throwable $e) {
        // Teardown-Fehler bewusst nicht eskalieren.
    }
}

th_finish();
exit(th_exit_code());
