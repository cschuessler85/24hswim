<?php
/**
 * @doc-file
 * @doc-id tests.functional.02_participant_team
 * @doc-kind test-suite
 * @doc-purpose Funktionale Pruefung der Teilnehmer- und Teamverwaltung ueber die Admin-AJAX-Endpunkte:
 *             Teilnehmersuche, Bearbeiten (inkl. Teamzuordnung) sowie Berechtigungs- und CSRF-Schutz.
 * @doc-entry CLI: php tests/functional/02_participant_team.php
 * @doc-input TH_BASE_URL, Testkonten (TH_USER_ORGA/TH_PASS_ORGA, TH_USER_VIEWER/TH_PASS_VIEWER), Test-DB.
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings.
 * @doc-side-effects Legt einen Testteilnehmer und ein Testteam in der (geguardeten) Test-DB an und entfernt sie wieder.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('functional/02_participant_team', 'Teilnehmer-/Teamverwaltung: Suche, Bearbeiten, Rechte, CSRF');

$base = th_base_url();
th_require_target($base, 'Check Deck');
$pdo = th_db_required();

/**
 * Dekodiert einen JSON-Antwortbody robust zu einem assoziativen Array.
 *
 * @doc-function tests.functional.02.th02_json
 * @doc-purpose Wandelt den Body einer JSON-Antwort in ein Array um (leer bei ungueltigem JSON).
 * @doc-param string $body Antwortbody der AJAX-Antwort.
 * @doc-return array Assoziatives Array oder leeres Array.
 */
function th02_json(string $body): array
{
    $data = json_decode($body, true);
    return is_array($data) ? $data : [];
}

/**
 * Sendet eine lesende Admin-AJAX-Anfrage (GET mit ajax_action).
 *
 * @doc-function tests.functional.02.th02_ajax_get
 * @doc-purpose Ruft einen lesenden Admin-AJAX-Endpunkt auf und liefert HTTP- und JSON-Ergebnis.
 * @doc-param string $base Basis-URL.
 * @doc-param string $cookies Cookie-Jar der Session.
 * @doc-param string $action Wert fuer ajax_action.
 * @doc-param array<string,mixed> $params Zusaetzliche Query-Parameter.
 * @doc-return array{http:array,json:array} HTTP-Ergebnis und dekodierter JSON-Body.
 */
function th02_ajax_get(string $base, string $cookies, string $action, array $params = []): array
{
    $query = http_build_query(array_merge(['ajax_action' => $action], $params));
    $http = th_http('GET', $base . '/admin.php?' . $query, ['cookies' => $cookies, 'follow' => true]);
    return ['http' => $http, 'json' => th02_json($http['body'])];
}

/**
 * Sendet eine schreibende Admin-AJAX-Anfrage (POST mit ajax_action).
 *
 * @doc-function tests.functional.02.th02_ajax_post
 * @doc-purpose Ruft einen schreibenden Admin-AJAX-Endpunkt auf und liefert HTTP- und JSON-Ergebnis.
 * @doc-param string $base Basis-URL.
 * @doc-param string $cookies Cookie-Jar der Session.
 * @doc-param string $action Wert fuer ajax_action.
 * @doc-param array<string,mixed> $fields Zusaetzliche Formularfelder.
 * @doc-param string|null $csrf CSRF-Token; null laesst das Feld bewusst weg (Negativtest).
 * @return array{http:array,json:array} HTTP-Ergebnis und dekodierter JSON-Body.
 */
function th02_ajax_post(string $base, string $cookies, string $action, array $fields, ?string $csrf): array
{
    $post = array_merge(['ajax_action' => $action], $fields);
    if ($csrf !== null) {
        $post['csrf_token'] = $csrf;
    }
    $http = th_http('POST', $base . '/admin.php', ['cookies' => $cookies, 'post' => $post, 'follow' => true]);
    return ['http' => $http, 'json' => th02_json($http['body'])];
}

$pid = 0;
$createdTeam = null;
try {
    // --- Login als orga (Rechte teams.manage + participants.edit) -----------
    $orga = th_login((string)th_cfg('TH_USER_ORGA', 'orga_lisa'), (string)th_cfg('TH_PASS_ORGA', ''), $base);
    th_check('Login orga: gueltige Zugangsdaten erzeugen Session', $orga['ok'], 'HTTP ' . $orga['status'], 'hoch', 'Orga-Testkonto/Passwort pruefen.');

    $csrf = th_fetch_csrf($base . '/admin.php', $orga['cookies']);
    th_check(
        'CSRF-Token der Orga-Session ermittelbar',
        is_string($csrf) && $csrf !== '',
        is_string($csrf) ? 'Token vorhanden' : 'Kein csrf_token-Feld gefunden',
        'hoch',
        'csrf_token im eingeloggten Admin-Formular pruefen.'
    );

    // --- Fixture: Teilnehmer mit eindeutigem Nachnamen ----------------------
    $fixtureNach = 'Suchname' . random_int(10000, 99999);
    $fixture = th_fixture_participant($pdo, ['vorname' => 'Pruef', 'nachname' => $fixtureNach, 'bezahlt' => 0]);
    $pid = $fixture['id'];

    // --- participant_search findet den Teilnehmer ---------------------------
    $search = th02_ajax_get($base, $orga['cookies'], 'participant_search', ['q' => $fixtureNach]);
    $hits = is_array($search['json']['data'] ?? null) ? $search['json']['data'] : [];
    $found = false;
    foreach ($hits as $row) {
        if ((int)($row['id'] ?? 0) === $pid) {
            $found = true;
            break;
        }
    }
    th_check(
        'participant_search findet den angelegten Teilnehmer',
        ($search['json']['success'] ?? false) === true && $found,
        'HTTP ' . $search['http']['status'] . ' Treffer=' . count($hits),
        'mittel',
        'Suche (Recht teams.manage) pruefen.'
    );

    // --- update_participant aendert Vor-/Nachname (DB-verifiziert) ----------
    $newVor = 'Geaendert' . random_int(100, 999);
    $newNach = 'Nachname' . random_int(10000, 99999);
    $upd = th02_ajax_post($base, $orga['cookies'], 'update_participant', [
        'id'           => $pid,
        'vorname'      => $newVor,
        'nachname'     => $newNach,
        'volljaehrig'  => '1',
        'geschlecht'   => 'Divers',
        'team_select'  => '',
    ], $csrf);
    $dbVor = th_db_scalar($pdo, 'SELECT vorname FROM teilnehmer WHERE id = ?', [$pid]);
    $dbNach = th_db_scalar($pdo, 'SELECT nachname FROM teilnehmer WHERE id = ?', [$pid]);
    th_check(
        'update_participant aendert Vor-/Nachname (DB-verifiziert)',
        ($upd['json']['success'] ?? false) === true && $dbVor === $newVor && $dbNach === $newNach,
        'HTTP ' . $upd['http']['status'] . ' db=' . (string)$dbVor . '/' . (string)$dbNach,
        'mittel',
        'Teilnehmer-Update pruefen.'
    );

    // --- update_participant ordnet neues Team zu (DB-verifiziert) -----------
    $createdTeam = 'Testteam' . random_int(10000, 99999);
    $updTeam = th02_ajax_post($base, $orga['cookies'], 'update_participant', [
        'id'           => $pid,
        'vorname'      => $newVor,
        'nachname'     => $newNach,
        'volljaehrig'  => '1',
        'geschlecht'   => 'Divers',
        'team_select'  => '__NEW__',
        'new_team'     => $createdTeam,
    ], $csrf);
    $dbTeam = th_db_scalar($pdo, 'SELECT teamname FROM teilnehmer WHERE id = ?', [$pid]);
    $dbTeamId = (int)th_db_scalar($pdo, 'SELECT team_id FROM teilnehmer WHERE id = ?', [$pid]);
    th_check(
        'update_participant legt neues Team an und ordnet es zu (DB-verifiziert)',
        ($updTeam['json']['success'] ?? false) === true && $dbTeam === $createdTeam && $dbTeamId > 0,
        'HTTP ' . $updTeam['http']['status'] . ' team=' . (string)$dbTeam . ' team_id=' . $dbTeamId,
        'mittel',
        'Teamzuordnung ueber team_select=__NEW__ pruefen.'
    );

    // --- Negativtest: fehlender CSRF-Token (orga) ---------------------------
    $noCsrf = th02_ajax_post($base, $orga['cookies'], 'update_participant', [
        'id'          => $pid,
        'vorname'     => $newVor,
        'nachname'    => $newNach,
        'volljaehrig' => '1',
        'geschlecht'  => 'Divers',
        'team_select' => '',
    ], null);
    th_check(
        'update_participant ohne CSRF-Token wird abgewiesen (403)',
        (int)$noCsrf['http']['status'] === 403,
        'HTTP ' . $noCsrf['http']['status'],
        'kritisch',
        'csrf_token_verify im Endpunkt erzwingen.'
    );

    // --- Rollenpruefung: viewer darf update_participant nicht --------------
    $viewer = th_login((string)th_cfg('TH_USER_VIEWER', 'viewer_tim'), (string)th_cfg('TH_PASS_VIEWER', ''), $base);
    th_check('Login viewer: gueltige Zugangsdaten erzeugen Session', $viewer['ok'], 'HTTP ' . $viewer['status'], 'hoch', 'Viewer-Testkonto/Passwort pruefen.');
    $viewerCsrf = th_fetch_csrf($base . '/admin.php', $viewer['cookies']);
    $viewerUpd = th02_ajax_post($base, $viewer['cookies'], 'update_participant', [
        'id'          => $pid,
        'vorname'     => $newVor,
        'nachname'    => $newNach,
        'volljaehrig' => '1',
        'geschlecht'  => 'Divers',
        'team_select' => '',
    ], $viewerCsrf);
    th_check(
        'viewer darf update_participant nicht (403)',
        (int)$viewerUpd['http']['status'] === 403,
        'HTTP ' . $viewerUpd['http']['status'],
        'kritisch',
        'Rechtepruefung participants.edit (Deny by Default) pruefen.'
    );

    th_resilience(4, 'Teilnehmer-/Teamverwaltung inkl. Rechte- und CSRF-Schutz');
} finally {
    // --- Teardown: Testteilnehmer und angelegtes Testteam entfernen ---------
    if ($pid > 0) {
        th_fixture_remove_participant($pdo, $pid);
    }
    if (is_string($createdTeam) && $createdTeam !== '') {
        try {
            $pdo->prepare('DELETE FROM teams WHERE name = ?')->execute([$createdTeam]);
        } catch (Throwable $e) {
            // Teardown-Fehler bewusst nicht eskalieren.
        }
    }
}

th_finish();
exit(th_exit_code());
