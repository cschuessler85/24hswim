<?php
/**
 * @doc-file
 * @doc-id tests.functional.04_cashier_mark_paid
 * @doc-kind test-suite
 * @doc-purpose Funktionale Pruefung des Kassenflusses ueber die Admin-AJAX-Endpunkte: Bezahltmarkierung mit
 *             Startnummernvergabe, Doppelbuchungsschutz und Wechsel auf eine andere freie Nummer.
 * @doc-entry CLI: php tests/functional/04_cashier_mark_paid.php
 * @doc-input TH_BASE_URL, Testkonto (TH_USER_CASHIER/TH_PASS_CASHIER), Test-DB.
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings.
 * @doc-side-effects Legt einen Testteilnehmer an, markiert ihn als bezahlt und entfernt ihn nebst Nummernbindung wieder.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('functional/04_cashier_mark_paid', 'Kassenfluss: mark_paid, Doppelbuchungsschutz und Nummernwechsel');

$base = th_base_url();
th_require_target($base, 'Check Deck');
$pdo = th_db_required();

/**
 * Dekodiert einen JSON-Antwortbody robust zu einem assoziativen Array.
 *
 * @doc-function tests.functional.04.th04_json
 * @doc-purpose Wandelt den Body einer JSON-Antwort in ein Array um (leer bei ungueltigem JSON).
 * @doc-param string $body Antwortbody der AJAX-Antwort.
 * @doc-return array Assoziatives Array oder leeres Array.
 */
function th04_json(string $body): array
{
    $data = json_decode($body, true);
    return is_array($data) ? $data : [];
}

/**
 * Sendet eine schreibende Kassen-AJAX-Anfrage (POST mit ajax_action).
 *
 * @doc-function tests.functional.04.th04_ajax_post
 * @doc-purpose Ruft einen schreibenden Kassen-AJAX-Endpunkt auf und liefert HTTP- und JSON-Ergebnis.
 * @doc-param string $base Basis-URL.
 * @doc-param string $cookies Cookie-Jar der Session.
 * @doc-param array<string,mixed> $fields Formularfelder inkl. ajax_action.
 * @doc-return array{http:array,json:array} HTTP-Ergebnis und dekodierter JSON-Body.
 */
function th04_ajax_post(string $base, string $cookies, array $fields): array
{
    $http = th_http('POST', $base . '/admin.php', ['cookies' => $cookies, 'post' => $fields, 'follow' => true]);
    return ['http' => $http, 'json' => th04_json($http['body'])];
}

$pid = 0;
try {
    // --- Login als cashier (payments.mark + numbers.assign) ----------------
    $cashier = th_login((string)th_cfg('TH_USER_CASHIER', 'kasse_max'), (string)th_cfg('TH_PASS_CASHIER', ''), $base);
    th_check('Login cashier: gueltige Zugangsdaten erzeugen Session', $cashier['ok'], 'HTTP ' . $cashier['status'], 'hoch', 'Kassen-Testkonto/Passwort pruefen.');

    $csrf = th_fetch_csrf($base . '/admin.php', $cashier['cookies']);
    th_check(
        'CSRF-Token der Kassen-Session ermittelbar',
        is_string($csrf) && $csrf !== '',
        is_string($csrf) ? 'Token vorhanden' : 'Kein csrf_token-Feld gefunden',
        'hoch',
        'csrf_token im eingeloggten Admin-Formular pruefen.'
    );

    // --- Zwei freie Startnummern ermitteln ----------------------------------
    $freeRows = th_db_rows($pdo, "SELECT nummer FROM startnummern WHERE status = 'frei' ORDER BY nummer ASC LIMIT 2");
    $numA = isset($freeRows[0]['nummer']) ? (int)$freeRows[0]['nummer'] : null;
    $numB = isset($freeRows[1]['nummer']) ? (int)$freeRows[1]['nummer'] : null;

    if ($numA === null || $numB === null || $numA === $numB) {
        th_skip('Kassenfluss-Tests', 'Weniger als zwei freie Startnummern in der Test-DB verfuegbar.');
    } else {
        // --- Fixture: unbzeahlter Teilnehmer ---------------------------------
        $fixture = th_fixture_participant($pdo, ['bezahlt' => 0]);
        $pid = $fixture['id'];
        $code = $fixture['code'];

        // --- mark_paid: bezahlt markieren + Startnummer vergeben -------------
        $r1 = th04_ajax_post($base, $cashier['cookies'], [
            'ajax_action' => 'mark_paid',
            'code'        => $code,
            'wunschnummer' => (string)$numA,
            'csrf_token'  => (string)$csrf,
        ]);
        $assigned = isset($r1['json']['startnummer']) ? (int)$r1['json']['startnummer'] : 0;
        $dbPaid = (int)th_db_scalar($pdo, 'SELECT bezahlt FROM teilnehmer WHERE id = ?', [$pid]);
        $dbNum = th_db_scalar($pdo, 'SELECT startnummer FROM teilnehmer WHERE id = ?', [$pid]);
        $numStatus = $dbNum !== null ? th_db_scalar($pdo, 'SELECT status FROM startnummern WHERE nummer = ?', [(int)$dbNum]) : null;
        th_check(
            'mark_paid markiert bezahlt und vergibt Startnummer (DB-verifiziert)',
            ($r1['json']['success'] ?? false) === true && $assigned > 0 && $dbPaid === 1 && $numStatus === 'vergeben',
            'HTTP ' . $r1['http']['status'] . ' nummer=' . $assigned . ' status=' . (string)$numStatus,
            'hoch',
            'Kassenfluss mark_paid pruefen.'
        );

        // --- Doppelbuchungsschutz: zweiter Aufruf wird abgelehnt -------------
        $r2 = th04_ajax_post($base, $cashier['cookies'], [
            'ajax_action' => 'mark_paid',
            'code'        => $code,
            'csrf_token'  => (string)$csrf,
        ]);
        $err2 = (string)($r2['json']['error'] ?? $r2['http']['body']);
        th_check(
            'Zweiter mark_paid-Aufruf wird als "bereits bezahlt" abgelehnt',
            ($r2['json']['success'] ?? true) === false && stripos($err2, 'bereits bezahlt') !== false,
            'HTTP ' . $r2['http']['status'] . ' error=' . $err2,
            'mittel',
            'Doppelbuchungsschutz in mark_paid pruefen.'
        );

        // --- change_startnummer: Wechsel auf andere freie Nummer -------------
        $r3 = th04_ajax_post($base, $cashier['cookies'], [
            'ajax_action' => 'change_startnummer',
            'code'        => $code,
            'neue_nummer' => (string)$numB,
            'csrf_token'  => (string)$csrf,
        ]);
        $dbNum2 = (int)th_db_scalar($pdo, 'SELECT startnummer FROM teilnehmer WHERE id = ?', [$pid]);
        $statusB = th_db_scalar($pdo, 'SELECT status FROM startnummern WHERE nummer = ?', [$numB]);
        th_check(
            'change_startnummer wechselt auf andere freie Nummer (DB-verifiziert)',
            ($r3['json']['success'] ?? false) === true && $dbNum2 === $numB && $statusB === 'vergeben',
            'HTTP ' . $r3['http']['status'] . ' neu=' . $dbNum2 . ' status=' . (string)$statusB,
            'mittel',
            'Nummernwechsel (assign_startnummer) pruefen.'
        );
    }

    th_resilience(4, 'Kassenfluss inkl. Doppelbuchungsschutz und Nummernwechsel');
} finally {
    // --- Teardown: Testteilnehmer und zugehoerige Nummernbindung entfernen --
    if ($pid > 0) {
        th_fixture_remove_participant($pdo, $pid);
    }
}

th_finish();
exit(th_exit_code());
