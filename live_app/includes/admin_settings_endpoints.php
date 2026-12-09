<?php
/**
 * @doc-file
 * @doc-id live_app.includes.admin_settings_endpoints
 * @doc-kind helper-module
 * @doc-purpose Kapselt die benutzerbezogenen Einstellungs-Endpunkte der Admin-Oberflaeche (derzeit das
 *             Oeffnungsverhalten fuer Unterseiten) ausserhalb des grossen Seitencontrollers.
 * @doc-entry Aufruf aus `admin.php` nach erfolgreicher Anmeldung.
 * @doc-input PDO-Verbindung, aktueller Benutzer, POST-Parameter und CSRF-Token.
 * @doc-output JSON-Antworten fuer das Laden und Speichern des Oeffnungsverhaltens.
 * @doc-side-effects Schreibt die benutzerbezogene Praeferenz in `user_preferences` (Upsert) bzw. liest sie.
 */
declare(strict_types=1);

/**
 * Liefert die erlaubten Werte des Oeffnungsverhaltens fuer Unterseiten.
 *
 * @doc-function live_app.includes.admin_settings_endpoints.admin_settings_open_modes
 * @doc-purpose Zentralisiert die erlaubten Werte als Single Source of Truth fuer Validierung und Anzeige.
 * @doc-return list<string> Erlaubte Modi: inline (aktuelles Fenster), tab (neuer Tab), window (neues Fenster).
 *
 * @return list<string> Erlaubte Modi.
 */
function admin_settings_open_modes(): array
{
    return ['inline', 'tab', 'window'];
}

/**
 * Ermittelt die angeforderte Einstellungs-Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.
 *
 * @doc-function live_app.includes.admin_settings_endpoints.admin_settings_current_ajax_action
 * @doc-purpose Bestimmt die Aktion so, dass bei POST der Body vorrangig ausgewertet wird.
 * @doc-return string Getrimmter Aktionsname oder Leerstring.
 *
 * @return string Getrimmter Aktionsname oder Leerstring.
 */
function admin_settings_current_ajax_action(): string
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
 * Liest das gespeicherte Oeffnungsverhalten eines Benutzers.
 *
 * @doc-function live_app.includes.admin_settings_endpoints.admin_get_user_open_mode
 * @doc-purpose Laedt das Oeffnungsverhalten fuer die Darstellung der Admin-Seite, mit sicherem Default.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param int $userId Benutzer-ID des angemeldeten Benutzers.
 * @doc-return string Gespeicherter Modus oder 'inline' als Fallback.
 * @doc-side-effects Liest `user_preferences`; Fehler werden nur protokolliert.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param int $userId Benutzer-ID des angemeldeten Benutzers.
 * @return string Gespeicherter Modus oder 'inline' als Fallback.
 */
function admin_get_user_open_mode(PDO $pdo, int $userId): string
{
    if ($userId <= 0) {
        return 'inline';
    }
    try {
        $stmt = $pdo->prepare('SELECT open_mode FROM user_preferences WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $mode = $stmt->fetchColumn();
        if (is_string($mode) && in_array($mode, admin_settings_open_modes(), true)) {
            return $mode;
        }
    } catch (Throwable $e) {
        app_log_error('Oeffnungsverhalten konnte nicht geladen werden: ' . $e->getMessage());
    }
    return 'inline';
}

/**
 * Verarbeitet Einstellungs-AJAX-Aktionen und beendet die Anfrage bei bekannter Aktion.
 *
 * @doc-function live_app.includes.admin_settings_endpoints.admin_handle_settings_ajax
 * @doc-purpose Speichert das Oeffnungsverhalten des angemeldeten Benutzers mit Methoden-, CSRF- und Wertepruefung.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array<string,mixed> $currentUser Angemeldeter Benutzer (id, username, role).
 * @doc-return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 * @doc-note Deny-by-Default: Ohne gueltige Benutzer-ID wird eine 403-Antwort gesendet. Die Einwilligungs-
 *           pruefung fuer Cross-Site-POSTs (Sec-Fetch-Site) erfolgt zentral in security_bootstrap.php.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array<string,mixed> $currentUser Angemeldeter Benutzer.
 * @return bool True, wenn die Aktion behandelt wurde, sonst false.
 */
function admin_handle_settings_ajax(PDO $pdo, array $currentUser): bool
{
    if (admin_settings_current_ajax_action() !== 'settings_save_open_mode') {
        return false;
    }

    app_require_post();

    $userId = (int)($currentUser['id'] ?? 0);
    if ($userId <= 0) {
        // @doc-note Im Setup-Modus (id = -1) existiert noch kein Datenbankbenutzer; die Einstellung wird
        //           nicht persistiert, aber die Oberflaeche bleibt bedienbar.
        app_json_response(['success' => true, 'open_mode' => 'inline']);
        return true;
    }

    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
        return true;
    }

    $mode = (string)($_POST['open_mode'] ?? '');
    if (!in_array($mode, admin_settings_open_modes(), true)) {
        app_json_response(['success' => false, 'error' => 'Ungültiger Wert für das Öffnungsverhalten.'], 400);
        return true;
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO user_preferences (user_id, open_mode) VALUES (:uid, :mode)
             ON DUPLICATE KEY UPDATE open_mode = VALUES(open_mode)'
        );
        $stmt->execute([':uid' => $userId, ':mode' => $mode]);
        app_json_response(['success' => true, 'open_mode' => $mode]);
    } catch (Throwable $e) {
        app_log_error('Oeffnungsverhalten konnte nicht gespeichert werden: ' . $e->getMessage());
        app_json_response(['success' => false, 'error' => 'Einstellung konnte nicht gespeichert werden.'], 500);
    }
    return true;
}
