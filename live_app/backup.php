<?php
/**
 * @doc-file
 * @doc-id live_app.backup
 * @doc-kind cli-script
 * @doc-purpose Erzeugt eine SQL-Sicherung der Anwendungsdatenbank und rotiert alte Sicherungsdateien.
 * @doc-entry CLI-Aufruf: php live_app/backup.php (HTTP wird mit 404 abgewiesen).
 * @doc-input Datenbankverbindung und Storage-Verzeichnis fuer Backups.
 * @doc-output Statusausgabe auf STDOUT/STDERR und Exit-Code.
 * @doc-side-effects Schreibt .sql-Sicherungen nach storage/backups und loescht abgelaufene Dateien.
 * @doc-note ARCH-18: Das geplante Backup delegiert an devops_backup_database() (Single Source of Truth),
 *           damit CLI-Planung und Kill-Switch exakt dieselbe Sicherungs- und Rotationslogik nutzen.
 * @doc-note Die Aufbewahrungsdauer steuert DEVOPS_BACKUP_KEEP_DAYS (Standard 14 Tage, siehe devops_backups_prune()).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo 'Not Found';
    exit;
}

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/devops_lib.php';

// @doc-note devops_backup_database() rotiert bereits alte Sicherungen (devops_backups_prune()).
$backup = devops_backup_database($pdo, 'scheduled');
if (!$backup['ok']) {
    fwrite(STDERR, "Fehler beim Erstellen des Backups: " . $backup['error'] . "\n");
    exit(1);
}

fwrite(STDOUT, "Backup-Datei geschrieben: " . $backup['file'] . " (" . $backup['bytes'] . " Bytes)\n");
