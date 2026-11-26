<?php
/**
 * @doc-file
 * @doc-id live_app.includes.admin_cashier_endpoints
 * @doc-kind helper-module
 * @doc-purpose Kapselt die Kassen-JSON-Endpunkte der Admin-Oberflaeche (Codesuche, Bezahltmarkierung,
 *             Startnummernwechsel) ausserhalb des grossen Seitencontrollers.
 * @doc-entry Aufruf aus `admin.php` nach erfolgreicher Anmeldung.
 * @doc-input PDO-Verbindung, aktueller Benutzer, GET/POST-Parameter und CSRF-Token.
 * @doc-output JSON-Antworten fuer Kassensuche sowie Zahlungs- und Nummernaktionen.
 * @doc-side-effects Liest Teilnehmerdaten und vergibt bzw. aendert Startnummern in Transaktionen.
 * @doc-note ARCH-01: Ausgelagert aus admin.php. Antworten laufen ausschliesslich ueber den zentralen
 *           Helper app_json_response(); es gibt bewusst keinen lokalen json_response-Wrapper.
 */
declare(strict_types=1);

/**
 * @doc-function live_app.includes.admin_cashier_endpoints.admin_cashier_current_ajax_action
 * @doc-purpose Ermittelt die angeforderte Kassen-Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.
 * @doc-return string Getrimmter Aktionsname oder Leerstring.
 * @doc-note Bei POST wird $_POST['ajax_action'] vorrangig ausgewertet; $_GET dient nur als Fallback bzw. fuer GET-Requests.
 *
 * @return string Getrimmter Aktionsname oder Leerstring.
 */
function admin_cashier_current_ajax_action(): string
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
 * @doc-function live_app.includes.admin_cashier_endpoints.admin_handle_cashier_ajax
 * @doc-purpose Bedient Kassensuche, Bezahltmarkierung und Startnummernwechsel inklusive Berechtigungs- und CSRF-Pruefung.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array $currentUser Angemeldeter Benutzer (Rolle).
 * @doc-return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 * @doc-note Unbekannte Aktionen liefern false, damit der Aufrufer normal weiterarbeiten kann.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array $currentUser Angemeldeter Benutzer (Rolle).
 * @return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 */
function admin_handle_cashier_ajax(PDO $pdo, array $currentUser): bool
{
    $ajaxAction = admin_cashier_current_ajax_action();
    $knownActions = ['search', 'mark_paid', 'change_startnummer'];
    if (!in_array($ajaxAction, $knownActions, true)) {
        return false;
    }

    if ($ajaxAction === 'search') {
        auth_require_permission_or_403_json($pdo, 'participants.read');
        $code_in = registration_code_normalize((string)($_GET['code'] ?? ''));
        if ($code_in === '') {
            app_json_response(['success' => false, 'error' => 'Bitte Code eingeben.'], 400);
            return true;
        }

        // @doc-note Live-Suche nutzt LIKE auf dem Code-Praefix ab dem ersten eingegebenen Zeichen.
        // @doc-note Bei unvollstaendigen Codes wird die Pruefziffer ignoriert; die Antwort bleibt auf zehn Treffer begrenzt.
        $find = $pdo->prepare('
            SELECT
                t.id,
                t.code,
                t.nachname,
                t.vorname,
                t.volljaehrig,
                t.geschlecht,
                t.team_id,
                te.name AS teamname,
                t.registriert_am,
                t.bezahlt,
                t.bezahlt_am,
                t.startnummer
            FROM teilnehmer t
            LEFT JOIN teams te ON te.id = t.team_id
            WHERE t.code LIKE :code
            ORDER BY t.registriert_am DESC
            LIMIT 10
        ');
        $find->execute([':code' => db_escape_like($code_in) . '%']);
        $rows_data = $find->fetchAll(PDO::FETCH_ASSOC);

        // @doc-note ARCH-06: N+1 vermeiden. Die freie Standardnummer wird einmal geladen und die
        //           teamreservierten Nummern in einer Sammelabfrage (MIN(nummer) je Team) geholt,
        //           statt je Treffer get_next_startnummer_suggestion() (bis zu 2 Einzelabfragen) aufzurufen.
        $freeNumber = $pdo->query("SELECT nummer FROM startnummern WHERE status = 'frei' ORDER BY nummer ASC LIMIT 1")->fetchColumn();
        $freeNumber = ($freeNumber !== false && $freeNumber !== null) ? (int)$freeNumber : null;

        $teamIds = [];
        foreach ($rows_data as $row_d) {
            $tid = isset($row_d['team_id']) ? (int)$row_d['team_id'] : 0;
            if ($tid > 0) {
                $teamIds[$tid] = true;
            }
        }
        $teamReserved = [];
        if ($teamIds !== []) {
            $ids = array_keys($teamIds);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmtTeam = $pdo->prepare("SELECT team_id, MIN(nummer) AS nummer FROM startnummern WHERE status = 'reserviert' AND team_id IN ($placeholders) GROUP BY team_id");
            $stmtTeam->execute($ids);
            foreach ($stmtTeam->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                $teamReserved[(int)$tr['team_id']] = (int)$tr['nummer'];
            }
        }
        foreach ($rows_data as &$row_d) {
            $tid = isset($row_d['team_id']) ? (int)$row_d['team_id'] : 0;
            $row_d['suggested_startnummer'] = ($tid > 0 && isset($teamReserved[$tid])) ? $teamReserved[$tid] : $freeNumber;
        }
        unset($row_d);

        if (count($rows_data) > 0) {
            app_json_response(['success' => true, 'data' => $rows_data]);
        } else {
            app_json_response(['success' => false, 'error' => 'Kein passender Code gefunden.'], 404);
        }
        return true;
    }

    if ($ajaxAction === 'mark_paid') {
        app_require_post();
        auth_require_permission_or_403_json($pdo, 'payments.mark');
        auth_require_permission_or_403_json($pdo, 'numbers.assign');
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
            return true;
        }
        $code_in = registration_code_normalize((string)($_POST['code'] ?? ''));
        $wunschnummer = isset($_POST['wunschnummer']) ? (int)$_POST['wunschnummer'] : 0;

        if ($code_in === '' || !registration_code_is_valid($code_in)) {
            app_json_response(['success' => false, 'error' => 'Ungültiger Code.'], 400);
            return true;
        }

        $find = $pdo->prepare('SELECT id, team_id, bezahlt, startnummer FROM teilnehmer WHERE code = :code LIMIT 1');
        $find->execute([':code' => $code_in]);
        $teilnehmer = $find->fetch(PDO::FETCH_ASSOC);

        if (!$teilnehmer) {
            app_json_response(['success' => false, 'error' => 'Konnte nicht als bezahlt markieren (Code nicht gefunden).'], 404);
            return true;
        }
        if ((int)$teilnehmer['bezahlt'] === 1) {
            app_json_response(['success' => false, 'error' => 'Bereits bezahlt.'], 400);
            return true;
        }

        $t_id = (int)$teilnehmer['id'];
        $team_id = isset($teilnehmer['team_id']) ? (int)$teilnehmer['team_id'] : null;

        // @doc-note Ermittlung der Nummer und Zahlungsmarkierung erfolgen atomar in einer geschuetzten Transaktion.
        try {
            $nummer_to_assign = assign_startnummer($pdo, $t_id, $team_id && $team_id > 0 ? $team_id : null, $wunschnummer, true);
        } catch (RuntimeException $e) {
            // @doc-note Fail-Closed (ARCH-10): fachliche Vergabefehler nur generisch ausgeben, Details nur ins Log.
            app_log_error('Startnummernvergabe (mark_paid) fehlgeschlagen: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Startnummer konnte nicht vergeben werden.'], 400);
            return true;
        } catch (Throwable $e) {
            app_log_error('Buchung (mark_paid) fehlgeschlagen: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Buchung fehlgeschlagen.'], 500);
            return true;
        }

        $find = $pdo->prepare('SELECT bezahlt_am FROM teilnehmer WHERE id = ? LIMIT 1');
        $find->execute([$t_id]);
        $row = $find->fetch(PDO::FETCH_ASSOC);

        $sn_text = $nummer_to_assign ? str_pad((string)$nummer_to_assign, 3, '0', STR_PAD_LEFT) : 'Keine freie Nummer';
        app_json_response(['success' => true, 'message' => 'Als bezahlt markiert. Startnummer: ' . $sn_text, 'bezahlt_am' => $row['bezahlt_am'], 'startnummer' => $nummer_to_assign]);
        return true;
    }

    // @doc-note Verbleibende Aktion: change_startnummer (ausschliesslich POST).
    app_require_post();
    auth_require_permission_or_403_json($pdo, 'numbers.assign');
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
        return true;
    }
    $code_in = registration_code_normalize((string)($_POST['code'] ?? ''));
    $neue_nummer = (int)($_POST['neue_nummer'] ?? 0);

    if ($code_in === '' || !registration_code_is_valid($code_in) || $neue_nummer < 1 || $neue_nummer > 999) {
        app_json_response(['success' => false, 'error' => 'Ungültiger Code oder Nummer (muss 1-999 sein).'], 400);
        return true;
    }

    $find = $pdo->prepare('SELECT id, startnummer FROM teilnehmer WHERE code = :code LIMIT 1');
    $find->execute([':code' => $code_in]);
    $row = $find->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        app_json_response(['success' => false, 'error' => 'Teilnehmer nicht gefunden.'], 404);
        return true;
    }

    $t_id = (int)$row['id'];
    $alte_nummer = $row['startnummer'] ? (int)$row['startnummer'] : null;

    if ($alte_nummer === $neue_nummer) {
        app_json_response(['success' => true, 'message' => 'Nummer ist bereits ' . $neue_nummer, 'startnummer' => $neue_nummer]);
        return true;
    }

    // @doc-note Teilnehmer und Zielnummer werden in einer Transaktion gesperrt; alte Nummer wird mit freigegeben.
    try {
        assign_startnummer($pdo, $t_id, null, $neue_nummer, false);
    } catch (RuntimeException $e) {
        // @doc-note Fail-Closed (ARCH-10): fachlicher Vergabefehler nur generisch ausgeben, Details nur ins Log.
        app_log_error('Startnummernwechsel fehlgeschlagen: ' . $e->getMessage());
        app_json_response(['success' => false, 'error' => 'Startnummer konnte nicht geändert werden.'], 400);
        return true;
    } catch (Throwable $e) {
        app_log_error('Umhaengen fehlgeschlagen: ' . $e->getMessage());
        app_json_response(['success' => false, 'error' => 'Umhaengen fehlgeschlagen.'], 500);
        return true;
    }

    app_json_response(['success' => true, 'message' => 'Startnummer erfolgreich auf ' . str_pad((string)$neue_nummer, 3, '0', STR_PAD_LEFT) . ' geändert.', 'startnummer' => $neue_nummer]);
    return true;
}
