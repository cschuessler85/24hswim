<?php
/**
 * @doc-file
 * @doc-id live_app.bug_report
 * @doc-kind page-controller
 * @doc-purpose Nimmt Fehlermeldungen ("Bug melden") von jeder angemeldeten Seite entgegen und delegiert die
 *             Verarbeitung an das Endpunkt-Modul include/bug_report_endpoints.php.
 * @doc-entry HTTP-POST auf /bug_report.php mit ajax_action=bug_report_send.
 * @doc-input Session, CSRF-Token, Beschreibung, optionaler Screenshot (Data-URL) und Seitenpfad.
 * @doc-output JSON-Antwort mit Versandergebnis.
 * @doc-side-effects Versendet E-Mails bzw. legt Berichte privat ab; aktualisiert die Benutzer-Praeferenz.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/bug_report_endpoints.php';

$current_user = auth_current_user($pdo);
if ($current_user === null) {
    app_json_response(['success' => false, 'error' => 'Bitte zuerst anmelden.'], 401);
}

if (bug_report_handle_ajax($pdo, $current_user)) {
    exit;
}

app_json_response(['success' => false, 'error' => 'Unbekannte Aktion.'], 400);
