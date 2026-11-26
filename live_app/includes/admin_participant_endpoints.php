<?php
/**
 * @doc-file
 * @doc-id live_app.includes.admin_participant_endpoints
 * @doc-kind helper-module
 * @doc-purpose Kapselt die Teilnehmer-JSON-Endpunkte der Admin-Oberflaeche (Suche, Bahn-Zeitfenster,
 *             Bearbeiten und Loeschen) ausserhalb des grossen Seitencontrollers.
 * @doc-entry Aufruf aus `admin.php` nach erfolgreicher Anmeldung.
 * @doc-input PDO-Verbindung, aktueller Benutzer, GET/POST-Parameter und CSRF-Token.
 * @doc-output JSON-Antworten fuer Teilnehmersuche, Bahnauswertung und Teilnehmeraktionen.
 * @doc-side-effects Liest Teilnehmerdaten und aendert bzw. loescht Teilnehmer samt Startnummernbindung.
 * @doc-note ARCH-01: Ausgelagert aus admin.php. Antworten laufen ausschliesslich ueber den zentralen
 *           Helper app_json_response(); es gibt bewusst keinen lokalen json_response-Wrapper.
 */
declare(strict_types=1);

/**
 * @doc-function live_app.includes.admin_participant_endpoints.admin_participant_current_ajax_action
 * @doc-purpose Ermittelt die angeforderte Teilnehmer-Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.
 * @doc-return string Getrimmter Aktionsname oder Leerstring.
 * @doc-note Bei POST wird $_POST['ajax_action'] vorrangig ausgewertet; $_GET dient nur als Fallback bzw. fuer GET-Requests.
 *
 * @return string Getrimmter Aktionsname oder Leerstring.
 */
function admin_participant_current_ajax_action(): string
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
 * @doc-function live_app.includes.admin_participant_endpoints.admin_handle_participant_ajax
 * @doc-purpose Bedient Teilnehmersuche, Bahn-Zeitfenster, Bearbeiten und Loeschen inklusive Berechtigungs- und CSRF-Pruefung.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array $currentUser Angemeldeter Benutzer (Rolle).
 * @doc-return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 * @doc-note Unbekannte Aktionen liefern false, damit der Aufrufer normal weiterarbeiten kann.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array $currentUser Angemeldeter Benutzer (Rolle).
 * @return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 */
function admin_handle_participant_ajax(PDO $pdo, array $currentUser): bool
{
    $ajaxAction = admin_participant_current_ajax_action();
    $knownActions = ['participant_search', 'participant_lane_windows', 'update_participant', 'delete_participant'];
    if (!in_array($ajaxAction, $knownActions, true)) {
        return false;
    }

    if ($ajaxAction === 'participant_search') {
        auth_require_permission_or_403_json($pdo, 'teams.manage');
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q === '') {
            app_json_response(['success' => true, 'data' => []]);
            return true;
        }
        $qLike = '%' . db_escape_like(safe_substr($q, 0, 80)) . '%';
        try {
            $stmt = $pdo->prepare("
                SELECT t.id, t.code, t.vorname, t.nachname, te.name AS teamname
                FROM teilnehmer t
                LEFT JOIN teams te ON te.id = t.team_id
                WHERE t.code LIKE :q OR t.vorname LIKE :q OR t.nachname LIKE :q OR CONCAT(t.vorname, ' ', t.nachname) LIKE :q OR CONCAT(t.nachname, ' ', t.vorname) LIKE :q
                ORDER BY t.nachname ASC, t.vorname ASC, t.registriert_am DESC
                LIMIT 25
            ");
            $stmt->execute([':q' => $qLike]);
            $hits = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            app_json_response(['success' => true, 'data' => $hits]);
        } catch (Throwable $e) {
            app_log_error('Teilnehmersuche fehlgeschlagen: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Suche fehlgeschlagen.'], 500);
        }
        return true;
    }

    if ($ajaxAction === 'participant_lane_windows') {
        // @doc-note Urkundengrundlage: bewusst nur lesende Berechtigung, damit alle Rollen (auch viewer) die
        //           Bahnen je Zeitfenster einsehen koennen. Schreibende Teilnehmeraktionen bleiben bei participants.edit.
        auth_require_permission_or_403_json($pdo, 'participants.read');
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            app_json_response(['success' => false, 'error' => 'Ungültige Teilnehmer-ID.'], 400);
            return true;
        }
        try {
            app_json_response(['success' => true, 'data' => participant_lane_windows($pdo, $id)]);
        } catch (Throwable $e) {
            app_log_error('Bahn-Zeitfenster konnten nicht geladen werden: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Bahn-Zeitfenster konnten nicht geladen werden.'], 500);
        }
        return true;
    }

    if ($ajaxAction === 'update_participant') {
        app_require_post();
        auth_require_permission_or_403_json($pdo, 'participants.edit');
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
            return true;
        }

        $id = (int)($_POST['id'] ?? 0);
        $vorname = registration_name_normalize((string)($_POST['vorname'] ?? ''), 100);
        $nachname = registration_name_normalize((string)($_POST['nachname'] ?? ''), 100);
        $volljaehrig_raw = (string)($_POST['volljaehrig'] ?? '');
        $geschlecht = (string)($_POST['geschlecht'] ?? '');
        $team_select = isset($_POST['team_select']) ? trim((string)$_POST['team_select']) : null;
        $new_team = isset($_POST['new_team']) ? trim((string)$_POST['new_team']) : null;
        $teamname_in = trim((string)($_POST['teamname'] ?? ''));

        $team_id = null;
        $teamname = null;
        $team_needs_create = false; // @doc-note ARCH-15: Team erst nach vollstaendiger Validierung anlegen.
        if ($team_select !== null) {
            if ($team_select === '' || $team_select === '0') {
                $team_id = null;
                $teamname = null;
            } elseif ($team_select === '__NEW__') {
                $teamname = team_name_normalize($new_team);
                $team_needs_create = $teamname !== null;
            } elseif (ctype_digit($team_select)) {
                $team_id = (int)$team_select;
                $teamname = team_get_name_by_id($pdo, $team_id);
                if ($teamname === null) {
                    app_json_response(['success' => false, 'error' => 'Team nicht gefunden.'], 404);
                    return true;
                }
            } else {
                app_json_response(['success' => false, 'error' => 'Ungültige Teamauswahl.'], 400);
                return true;
            }
        } elseif ($teamname_in !== '') {
            $teamname = team_name_normalize($teamname_in);
            $team_needs_create = $teamname !== null;
        }

        $volljaehrig = null;
        if ($volljaehrig_raw === '1' || $volljaehrig_raw === '0') {
            $volljaehrig = (int)$volljaehrig_raw;
        }

        if ($id <= 0) {
            app_json_response(['success' => false, 'error' => 'Ungültige ID.'], 400);
            return true;
        }
        if ($vorname === '' || $nachname === '') {
            app_json_response(['success' => false, 'error' => 'Vorname und Nachname sind Pflicht.'], 400);
            return true;
        }
        if ($volljaehrig === null) {
            app_json_response(['success' => false, 'error' => 'Bitte den Altersstatus auswählen.'], 400);
            return true;
        }
        if (!in_array($geschlecht, ['Männlich', 'Weiblich', 'Divers'], true)) {
            app_json_response(['success' => false, 'error' => 'Bitte ein gültiges Geschlecht auswählen.'], 400);
            return true;
        }
        if ($team_select === '__NEW__' && $teamname === null) {
            app_json_response(['success' => false, 'error' => 'Bitte einen neuen Teamnamen eingeben.'], 400);
            return true;
        }

        // @doc-note ARCH-15: Team erst nach vollstaendiger Validierung anlegen, damit keine verwaisten Teams entstehen.
        if ($team_needs_create && $teamname !== null) {
            $team_id = team_get_or_create_id($pdo, $teamname);
        }

        try {
            $stmt = $pdo->prepare('UPDATE teilnehmer SET vorname = ?, nachname = ?, volljaehrig = ?, geschlecht = ?, team_id = ?, teamname = ? WHERE id = ?');
            $stmt->execute([$vorname, $nachname, $volljaehrig, $geschlecht, $team_id, $teamname, $id]);
        } catch (Throwable $e) {
            app_log_error('Teilnehmer-Update fehlgeschlagen: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Änderung konnte nicht gespeichert werden.'], 500);
            return true;
        }

        app_json_response([
            'success' => true,
            'data' => [
                'id' => $id,
                'vorname' => $vorname,
                'nachname' => $nachname,
                'volljaehrig' => $volljaehrig,
                'geschlecht' => $geschlecht,
                'team_id' => $team_id,
                'teamname' => $teamname,
            ],
        ]);
        return true;
    }

    // @doc-note Verbleibende Aktion: delete_participant (nur Admin, ausschliesslich POST).
    app_require_post();
    if (($currentUser['role'] ?? '') !== 'admin') {
        app_json_response(['success' => false, 'error' => 'Zugriff verweigert.'], 403);
        return true;
    }
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
        return true;
    }

    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        app_json_response(['success' => false, 'error' => 'Ungültige ID.'], 400);
        return true;
    }

    try {
        $pdo->beginTransaction();

        $find = $pdo->prepare('SELECT startnummer FROM teilnehmer WHERE id = ? LIMIT 1');
        $find->execute([$id]);
        $startnummer = $find->fetchColumn();
        if ($startnummer === false) {
            $pdo->rollBack();
            app_json_response(['success' => false, 'error' => 'Teilnehmer nicht gefunden.'], 404);
            return true;
        }

        if ($startnummer) {
            $updS = $pdo->prepare("UPDATE startnummern SET status = 'frei', reserviert_fuer = NULL, team_id = NULL, teilnehmer_id = NULL WHERE nummer = ?");
            $updS->execute([(int)$startnummer]);
        } else {
            $updS = $pdo->prepare("UPDATE startnummern SET status = 'frei', reserviert_fuer = NULL, team_id = NULL, teilnehmer_id = NULL WHERE teilnehmer_id = ?");
            $updS->execute([$id]);
        }

        $del = $pdo->prepare('DELETE FROM teilnehmer WHERE id = ? LIMIT 1');
        $del->execute([$id]);

        if ((int)$del->rowCount() !== 1) {
            $pdo->rollBack();
            app_json_response(['success' => false, 'error' => 'Teilnehmer konnte nicht gelöscht werden.'], 500);
            return true;
        }

        $pdo->commit();
        // @doc-note Nach dem Loeschen die Bruecke sofort anstossen, damit die Zeile zeitnah aus der Zeitnahme verschwindet.
        if (function_exists('lc_bridge_run_now')) {
            lc_bridge_run_now($pdo);
        }
        app_json_response(['success' => true, 'deleted_id' => $id]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log_error('Teilnehmer löschen fehlgeschlagen: ' . $e->getMessage());
        app_json_response(['success' => false, 'error' => 'Teilnehmer konnte nicht gelöscht werden.'], 500);
    }
    return true;
}
