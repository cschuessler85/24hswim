<?php
/**
 * @doc-file
 * @doc-id live_app.includes.admin_team_endpoints
 * @doc-kind helper-module
 * @doc-purpose Kapselt die Team-JSON-Endpunkte der Admin-Oberflaeche (Mitglieder, unzugeordnete Teilnehmer,
 *             Zuordnung, Umbenennen und Loeschen) ausserhalb des grossen Seitencontrollers.
 * @doc-entry Aufruf aus `admin.php` nach erfolgreicher Anmeldung.
 * @doc-input PDO-Verbindung, aktueller Benutzer, GET/POST-Parameter und CSRF-Token.
 * @doc-output JSON-Antworten fuer Teamuebersicht und Teamaktionen.
 * @doc-side-effects Liest und aendert Teambestand, Mitgliederzuordnungen und teamgebundene Startnummern.
 * @doc-note ARCH-01: Ausgelagert aus admin.php. Antworten laufen ausschliesslich ueber den zentralen
 *           Helper app_json_response(); es gibt bewusst keinen lokalen json_response-Wrapper.
 */
declare(strict_types=1);

/**
 * @doc-function live_app.includes.admin_team_endpoints.admin_team_current_ajax_action
 * @doc-purpose Ermittelt die angeforderte Team-Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.
 * @doc-return string Getrimmter Aktionsname oder Leerstring.
 * @doc-note Bei POST wird $_POST['ajax_action'] vorrangig ausgewertet; $_GET dient nur als Fallback bzw. fuer GET-Requests.
 *
 * @return string Getrimmter Aktionsname oder Leerstring.
 */
function admin_team_current_ajax_action(): string
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['ajax_action']) && is_string($_POST['ajax_action'])) {
        return trim($_POST['ajax_action']);
    }
    if (isset($_GET['ajax_action']) && is_string($_GET['ajax_action'])) {
        return trim($_GET['ajax_action']);
    }
    return '';
}

/**
 * @doc-function live_app.includes.admin_team_endpoints.admin_handle_team_ajax
 * @doc-purpose Bedient Teamuebersicht, Mitgliederzuordnung, Umbenennen und Loeschen inklusive Berechtigungs- und CSRF-Pruefung.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array $currentUser Angemeldeter Benutzer (Rolle).
 * @doc-return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 * @doc-note Unbekannte Aktionen liefern false, damit der Aufrufer normal weiterarbeiten kann.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array $currentUser Angemeldeter Benutzer (Rolle).
 * @return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 */
function admin_handle_team_ajax(PDO $pdo, array $currentUser): bool
{
    $ajaxAction = admin_team_current_ajax_action();
    $knownActions = ['team_members', 'unassigned_participants', 'team_set_member', 'team_rename', 'team_delete'];
    if (!in_array($ajaxAction, $knownActions, true)) {
        return false;
    }

    if ($ajaxAction === 'team_members') {
        auth_require_permission_or_403_json($pdo, 'teams.manage');
        $team = trim((string)($_GET['team'] ?? ''));
        if ($team === '') {
            app_json_response(['success' => false, 'error' => 'Team fehlt.'], 400);
            return true;
        }
        try {
            $teamId = null;
            if (ctype_digit($team)) {
                $teamId = (int)$team;
            } else {
                $teamName = team_name_normalize($team);
                if ($teamName !== null) {
                    $findTeam = $pdo->prepare('SELECT id FROM teams WHERE name = ? LIMIT 1');
                    $findTeam->execute([$teamName]);
                    $teamId = (int)$findTeam->fetchColumn();
                }
            }
            if (!$teamId) {
                app_json_response(['success' => false, 'error' => 'Team nicht gefunden.'], 404);
                return true;
            }
            $stmt = $pdo->prepare('
                SELECT t.id, t.code, t.vorname, t.nachname, te.name AS teamname
                FROM teilnehmer t
                LEFT JOIN teams te ON te.id = t.team_id
                WHERE t.team_id = ?
                ORDER BY t.nachname ASC, t.vorname ASC, t.id ASC
            ');
            $stmt->execute([$teamId]);
            $members = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            app_json_response(['success' => true, 'data' => $members]);
        } catch (Throwable $e) {
            app_log_error('Teammitglieder konnten nicht geladen werden: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Teammitglieder konnten nicht geladen werden.'], 500);
        }
        return true;
    }

    if ($ajaxAction === 'unassigned_participants') {
        auth_require_permission_or_403_json($pdo, 'teams.manage');
        try {
            $stmt = $pdo->query("
                SELECT id, code, vorname, nachname
                FROM teilnehmer
                WHERE team_id IS NULL OR team_id = 0
                ORDER BY nachname ASC, vorname ASC, registriert_am DESC, id ASC
                LIMIT 2000
            ");
            $hits = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            app_json_response(['success' => true, 'data' => $hits]);
        } catch (Throwable $e) {
            app_log_error('Teilnehmer ohne Team konnten nicht geladen werden: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Teilnehmer ohne Team konnten nicht geladen werden.'], 500);
        }
        return true;
    }

    if ($ajaxAction === 'team_set_member') {
        app_require_post();
        auth_require_permission_or_403_json($pdo, 'teams.manage');
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
            return true;
        }
        $participantId = (int)($_POST['participant_id'] ?? 0);
        $teamname_in = trim((string)($_POST['teamname'] ?? ''));
        $teamname = $teamname_in !== '' ? team_name_normalize($teamname_in) : null;
        if ($participantId <= 0) {
            app_json_response(['success' => false, 'error' => 'Ungültige Teilnehmer-ID.'], 400);
            return true;
        }
        // @doc-note ARCH-15: Team erst nach erfolgreicher Validierung anlegen, damit keine verwaisten Teams entstehen.
        $team_id = $teamname !== null ? team_get_or_create_id($pdo, $teamname) : null;
        try {
            $upd = $pdo->prepare('UPDATE teilnehmer SET team_id = ?, teamname = ? WHERE id = ?');
            $upd->execute([$team_id, $teamname, $participantId]);
            app_json_response(['success' => true]);
        } catch (Throwable $e) {
            app_log_error('Team-Zuordnung fehlgeschlagen: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Änderung konnte nicht gespeichert werden.'], 500);
        }
        return true;
    }

    if ($ajaxAction === 'team_rename') {
        app_require_post();
        auth_require_permission_or_403_json($pdo, 'teams.manage');
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
            return true;
        }
        $old_in = trim((string)($_POST['old_teamname'] ?? ''));
        $new_in = trim((string)($_POST['new_teamname'] ?? ''));
        if ($old_in === '' || $new_in === '') {
            app_json_response(['success' => false, 'error' => 'Teamname fehlt.'], 400);
            return true;
        }
        $old = team_name_normalize($old_in);
        $new = team_name_normalize($new_in);
        if ($old === null || $new === null) {
            app_json_response(['success' => false, 'error' => 'Teamname ungültig.'], 400);
            return true;
        }
        if ($old === $new) {
            app_json_response(['success' => true, 'updated_members' => 0]);
            return true;
        }
        try {
            $pdo->beginTransaction();
            $findTeam = $pdo->prepare('SELECT id FROM teams WHERE name = ? LIMIT 1');
            $findTeam->execute([$old]);
            $teamId = (int)$findTeam->fetchColumn();
            if (!$teamId) {
                $pdo->rollBack();
                app_json_response(['success' => false, 'error' => 'Team nicht gefunden.'], 404);
                return true;
            }

            $updTeam = $pdo->prepare('UPDATE teams SET name = ? WHERE id = ?');
            $updTeam->execute([$new, $teamId]);

            $updMembers = $pdo->prepare('UPDATE teilnehmer SET teamname = ? WHERE team_id = ?');
            $updMembers->execute([$new, $teamId]);
            $moved = (int)$updMembers->rowCount();

            $updNums = $pdo->prepare("UPDATE startnummern SET reserviert_fuer = ? WHERE team_id = ?");
            $updNums->execute([$new, $teamId]);
            $pdo->commit();

            app_json_response(['success' => true, 'updated_members' => $moved]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            app_log_error('Team umbenennen fehlgeschlagen: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Team konnte nicht umbenannt werden.'], 500);
        }
        return true;
    }

    // @doc-note Verbleibende Aktion: team_delete (POST).
    app_require_post();
    auth_require_permission_or_403_json($pdo, 'teams.manage');
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
        return true;
    }
    $team_in = trim((string)($_POST['teamname'] ?? ''));
    if ($team_in === '') {
        app_json_response(['success' => false, 'error' => 'Teamname fehlt.'], 400);
        return true;
    }
    $team = team_name_normalize($team_in);
    if ($team === null) {
        app_json_response(['success' => false, 'error' => 'Teamname ungültig.'], 400);
        return true;
    }
    try {
        $pdo->beginTransaction();
        $findTeam = $pdo->prepare('SELECT id FROM teams WHERE name = ? LIMIT 1');
        $findTeam->execute([$team]);
        $teamId = (int)$findTeam->fetchColumn();
        if (!$teamId) {
            $pdo->rollBack();
            app_json_response(['success' => false, 'error' => 'Team nicht gefunden.'], 404);
            return true;
        }

        $upd = $pdo->prepare('UPDATE teilnehmer SET team_id = NULL, teamname = NULL WHERE team_id = ?');
        $upd->execute([$teamId]);
        $removedMembers = (int)$upd->rowCount();

        $updS = $pdo->prepare("UPDATE startnummern SET status = 'frei', reserviert_fuer = NULL, team_id = NULL WHERE team_id = ? AND status = 'reserviert'");
        $updS->execute([$teamId]);

        $del = $pdo->prepare('DELETE FROM teams WHERE id = ?');
        $del->execute([$teamId]);
        $pdo->commit();
        app_json_response(['success' => true, 'removed_members' => $removedMembers]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log_error('Team löschen fehlgeschlagen: ' . $e->getMessage());
        app_json_response(['success' => false, 'error' => 'Team konnte nicht gelöscht werden.'], 500);
    }
    return true;
}
