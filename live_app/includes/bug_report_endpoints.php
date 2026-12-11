<?php
/**
 * @doc-file
 * @doc-id live_app.includes.bug_report_endpoints
 * @doc-kind helper-module
 * @doc-purpose Kapselt den serverseitigen Versand und die Ablage von Fehlermeldungen ("Bug melden"),
 *             inklusive globalem An/Aus-Schalter (app_settings.bug_report_enabled) und der persoenlichen
 *             E-Mail-Praeferenz des meldenden Benutzers.
 * @doc-entry Aufruf aus live_app/bug_report.php (Versand) und live_app/admin.php (globaler Schalter).
 * @doc-input PDO-Verbindung, angemeldeter Benutzer, POST-Parameter sowie CSRF-Token.
 * @doc-output JSON-Antworten fuer den Versand bzw. das Umschalten des globalen Schalters.
 * @doc-side-effects Versendet E-Mails ueber PHP mail(), schreibt bei deaktiviertem E-Mail-Versand in eine
 *             private Protokolldatei und aktualisiert app_settings/user_preferences.
 * @doc-note SEC-16: Der Meldeweg ist striktes Opt-in und nur fuer angemeldete Benutzer aktiv.
 */
declare(strict_types=1);

/**
 * Ermittelt die angeforderte Bugreport-Aktion (POST-Body hat Vorrang vor der URL).
 *
 * @doc-function live_app.includes.bug_report_endpoints.bug_report_current_ajax_action
 * @doc-purpose Bestimmt den Aktionsnamen unabhaengig vom Transportweg.
 * @doc-return string Getrimmter Aktionsname oder Leerstring.
 *
 * @return string Getrimmter Aktionsname oder Leerstring.
 */
function bug_report_current_ajax_action(): string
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
 * Zerlegt eine Data-URL (data:image/...;base64,...) in MIME-Typ und Rohbytes.
 *
 * @doc-function live_app.includes.bug_report_endpoints.bug_report_parse_screenshot
 * @doc-purpose Validiert einen vom Browser gelieferten Screenshot streng auf erlaubte Bildtypen und Groesse.
 * @doc-param string $dataUrl Data-URL des Bildes (kann leer sein).
 * @doc-param int $maxBytes Maximale Groesse der dekodierten Bilddaten in Bytes.
 * @doc-return array{mime:string,data:string,filename:string}|null Geparster Screenshot oder null bei Ungueltigem.
 *
 * @param string $dataUrl Data-URL des Bildes.
 * @param int $maxBytes Maximale Groesse der dekodierten Bilddaten.
 * @return array{mime:string,data:string,filename:string}|null
 */
function bug_report_parse_screenshot(string $dataUrl, int $maxBytes): ?array
{
    if ($dataUrl === '') {
        return null;
    }
    if (!preg_match('#^data:(image/(?:png|jpeg|webp));base64,([A-Za-z0-9+/=\r\n]+)$#', $dataUrl, $matches)) {
        return null;
    }
    $mime = $matches[1];
    $binary = base64_decode(str_replace(["\r", "\n"], '', $matches[2]), true);
    if ($binary === false || $binary === '') {
        return null;
    }
    if (strlen($binary) > $maxBytes) {
        return null;
    }
    $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime] ?? 'png';
    return ['mime' => $mime, 'data' => $binary, 'filename' => 'screenshot.' . $extension];
}

/**
 * Sammelt den technischen Kontext der gemeldeten Seite.
 *
 * @doc-function live_app.includes.bug_report_endpoints.bug_report_context
 * @doc-purpose Stellt datensparsame Zusatzangaben (Seite, Zeit, Browser) zusammen, ohne personenbezogene
 *           Klardaten zu uebermitteln.
 * @doc-param string $pageUrl Vom Client uebermittelter Seitenpfad (wird auf den Pfadanteil reduziert).
 * @doc-return array<string,string> Kontextangaben.
 *
 * @param string $pageUrl Seitenpfad.
 * @return array<string,string>
 */
function bug_report_context(string $pageUrl): array
{
    $path = (string)parse_url($pageUrl, PHP_URL_PATH);
    if ($path === '') {
        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    }
    if (strlen($path) > 500) {
        $path = substr($path, 0, 500);
    }
    $origin = webauthn_expected_origin();
    $host = $origin !== '' ? (string)(parse_url($origin, PHP_URL_HOST) ?: '') : '';
    return [
        'page' => $path,
        'host' => $host,
        'time' => date('d.m.Y H:i:s'),
        'user_agent' => (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
    ];
}

/**
 * Schreibt einen Bericht ohne E-Mail-Versand in eine private Protokolldatei.
 *
 * @doc-function live_app.includes.bug_report_endpoints.bug_report_store_local
 * @doc-purpose Bewahrt Berichte datensparsam im privaten storage-Verzeichnis auf, wenn der Benutzer den
 *           E-Mail-Versand abgewaehlt hat. Es wird nur Text gespeichert, kein Screenshot.
 * @doc-param array<string,string> $context Kontextangaben (Seite, Zeit, Browser).
 * @doc-param string $description Bereinigte Fehlerbeschreibung.
 * @doc-return bool True bei erfolgreicher Ablage.
 * @doc-side-effects Legt storage/ bei Bedarf an und haengt eine JSON-Zeile an storage/bug_reports.jsonl.
 *
 * @param array<string,string> $context Kontextangaben.
 * @param string $description Fehlerbeschreibung.
 * @return bool True bei Erfolg.
 */
function bug_report_store_local(array $context, string $description): bool
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        return false;
    }
    $line = json_encode([
        'time' => $context['time'] ?? date('d.m.Y H:i:s'),
        'page' => $context['page'] ?? '',
        'user_agent' => $context['user_agent'] ?? '',
        'description' => $description,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line === false) {
        return false;
    }
    return @file_put_contents($dir . DIRECTORY_SEPARATOR . 'bug_reports.jsonl', $line . "\n", FILE_APPEND | LOCK_EX) !== false;
}

/**
 * Versendet den Bug-Report als MIME-Multipart-E-Mail.
 *
 * @doc-function live_app.includes.bug_report_endpoints.bug_report_send_mail
 * @doc-purpose Stellt die E-Mail ohne Fremdbibliothek zusammen (Text + optionaler Screenshot als Anhang)
 *           und uebergibt sie an PHP mail().
 * @doc-param string $recipient Empfaengeradresse.
 * @doc-param array<string,string> $context Kontextangaben.
 * @doc-param string $description Fehlerbeschreibung.
 * @doc-param array{mime:string,data:string,filename:string}|null $screenshot Optionaler Screenshot.
 * @doc-return bool True, wenn mail() die Uebergabe akzeptiert hat.
 * @doc-side-effects Ruft die PHP-Funktion mail() auf.
 *
 * @param string $recipient Empfaengeradresse.
 * @param array<string,string> $context Kontextangaben.
 * @param string $description Fehlerbeschreibung.
 * @param array{mime:string,data:string,filename:string}|null $screenshot Screenshot oder null.
 * @return bool True bei akzeptierter Uebergabe.
 */
function bug_report_send_mail(string $recipient, array $context, string $description, ?array $screenshot): bool
{
    $host = (string)($context['host'] ?? '');
    $fromEmail = $host !== '' ? 'noreply@' . $host : 'noreply@localhost';
    $subject = 'Bug-Report ' . EVENT_NAME . ($host !== '' ? ' (' . $host . ')' : '');
    if (function_exists('mb_encode_mimeheader')) {
        $subject = mb_encode_mimeheader($subject, 'UTF-8', 'B');
    }

    $text = "Beschreibung des Fehlers:\n\n" . $description . "\n\n"
        . "---\nSeite: " . ($context['page'] ?? '')
        . "\nZeitpunkt: " . ($context['time'] ?? '')
        . "\nBrowser: " . ($context['user_agent'] ?? '');

    $boundary = 'cdk' . bin2hex(random_bytes(16));
    $headers = 'From: Check Deck <' . $fromEmail . '>' . "\r\n"
        . 'MIME-Version: 1.0' . "\r\n"
        . 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';

    $body = '--' . $boundary . "\r\n"
        . 'Content-Type: text/plain; charset=UTF-8' . "\r\n"
        . 'Content-Transfer-Encoding: 8bit' . "\r\n\r\n"
        . $text . "\r\n";

    if ($screenshot !== null) {
        $body .= '--' . $boundary . "\r\n"
            . 'Content-Type: ' . $screenshot['mime'] . '; name="' . $screenshot['filename'] . '"' . "\r\n"
            . 'Content-Transfer-Encoding: base64' . "\r\n"
            . 'Content-Disposition: attachment; filename="' . $screenshot['filename'] . '"' . "\r\n\r\n"
            . chunk_split(base64_encode($screenshot['data']), 76, "\r\n") . "\r\n";
    }
    $body .= '--' . $boundary . '--' . "\r\n";

    return @mail($recipient, $subject, $body, $headers);
}

/**
 * Behandelt die Bugreport-AJAX-Aktionen (Versand und globaler Schalter).
 *
 * @doc-function live_app.includes.bug_report_endpoints.bug_report_handle_ajax
 * @doc-purpose Verarbeitet `bug_report_send` (jeder angemeldete Benutzer) und `bug_report_toggle`
 *           (nur Administratoren) mit Methoden-, CSRF- und Groessenpruefung.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array<string,mixed> $currentUser Angemeldeter Benutzer (id, username, role).
 * @doc-return bool True, wenn eine Aktion behandelt wurde (Antwort gesendet), sonst false.
 * @doc-note Deny-by-Default: Ohne gueltige Benutzer-ID wird nichts gesendet. Die Cross-Site-POST-Pruefung
 *           (Sec-Fetch-Site) erfolgt zentral in security_bootstrap.php.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array<string,mixed> $currentUser Angemeldeter Benutzer.
 * @return bool True, wenn behandelt.
 */
function bug_report_handle_ajax(PDO $pdo, array $currentUser): bool
{
    $action = bug_report_current_ajax_action();
    if ($action !== 'bug_report_send' && $action !== 'bug_report_toggle') {
        return false;
    }

    app_require_post();
    header('Cache-Control: no-store');

    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
    }

    $userId = (int)($currentUser['id'] ?? 0);

    if ($action === 'bug_report_toggle') {
        // @doc-note Nur Administratoren duerfen den globalen Schalter aendern.
        if ($userId <= 0 || !auth_can($pdo, 'settings.manage')) {
            app_json_response(['success' => false, 'error' => 'Zugriff verweigert.'], 403);
        }
        $enabled = in_array(strtolower(trim((string)($_POST['enabled'] ?? ''))), ['1', 'true', 'yes', 'on'], true);
        app_setting_set($pdo, 'bug_report_enabled', $enabled ? '1' : '0');
        app_json_response(['success' => true, 'enabled' => $enabled]);
    }

    // @doc-note Ab hier: bug_report_send.
    if ($userId <= 0) {
        app_json_response(['success' => false, 'error' => 'Bitte zuerst anmelden.'], 403);
    }
    if (!bug_report_is_enabled($pdo)) {
        app_json_response(['success' => false, 'error' => 'Der Meldeweg ist derzeit deaktiviert.'], 403);
    }
    $recipient = bug_report_recipient();
    if ($recipient === '') {
        app_json_response(['success' => false, 'error' => 'Kein Empfänger konfiguriert.'], 500);
    }

    // @doc-note OOM-Schutz: Der Screenshot wird vor dem Dekodieren grob begrenzt.
    if (strlen((string)($_POST['screenshot'] ?? '')) > 6000000) {
        app_json_response(['success' => false, 'error' => 'Der Screenshot ist zu groß.'], 413);
    }

    $description = trim((string)($_POST['description'] ?? ''));
    if ($description === '') {
        app_json_response(['success' => false, 'error' => 'Bitte eine Beschreibung angeben.'], 400);
    }
    $description = function_exists('mb_substr') ? mb_substr($description, 0, 5000, 'UTF-8') : substr($description, 0, 5000);

    $screenshot = bug_report_parse_screenshot((string)($_POST['screenshot'] ?? ''), 3145728);
    $context = bug_report_context((string)($_POST['page'] ?? ''));
    $sendEmail = in_array(strtolower(trim((string)($_POST['send_email'] ?? ''))), ['1', 'true', 'yes', 'on'], true);

    // @doc-note Die persoenliche E-Mail-Vorliebe wird gespeichert, damit der Schalter beim naechsten Mal stimmt.
    user_prefs_update_key($pdo, $userId, 'bug_report_email', $sendEmail);

    if ($sendEmail) {
        $sent = bug_report_send_mail($recipient, $context, $description, $screenshot);
        if (!$sent) {
            bug_report_store_local($context, $description);
        }
        app_json_response([
            'success' => true,
            'sent' => $sent,
            'message' => $sent
                ? 'Danke! Dein Bericht wurde versendet.'
                : 'Der Bericht wurde intern gespeichert (E-Mail-Versand derzeit nicht möglich).',
        ]);
    }

    bug_report_store_local($context, $description);
    app_json_response([
        'success' => true,
        'sent' => false,
        'message' => 'Danke! Dein Bericht wurde intern gespeichert.',
    ]);
}
