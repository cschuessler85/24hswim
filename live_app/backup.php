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
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo 'Not Found';
    exit;
}

require_once __DIR__ . '/includes/db_connect.php';

$dbName = getenv('DB_NAME');
if ($dbName === false || $dbName === '') {
    $dbName = isset($_ENV['DB_NAME']) ? (string)$_ENV['DB_NAME'] : 'db';
}
// @doc-note SEC-14: Datenbanknamen nur mit unkritischen Zeichen fuer die Dateibenennung akzeptieren.
if (!preg_match('/^[A-Za-z0-9_]+$/', (string)$dbName)) {
    $dbName = 'db';
}

$keepDays = 7;
$dir = APP_ROOT . '/storage/backups';
$date = date('Y-m-d_His');
$file = sprintf('%s/%s_%s.sql', $dir, preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)$dbName), $date);

if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
    fwrite(STDERR, "Backup-Ordner konnte nicht angelegt werden.\n");
    exit(1);
}

try {
    $tables = [];
    $stmt = $pdo->query('SHOW TABLES');
    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
        $tables[] = $row[0];
    }

    $fh = fopen($file, 'wb');
    if ($fh === false) {
        throw new RuntimeException('Backup-Datei konnte nicht angelegt werden.');
    }

    foreach ($tables as $table) {
        // @doc-note SEC-14: Tabellennamen stammen aus SHOW TABLES; dennoch hart validieren und Backticks
        //           maskieren, damit kein praeparierter Name die Statements aufbrechen kann.
        if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            fwrite(STDERR, "Ueberspringe Tabelle mit unerwartetem Namen.\n");
            continue;
        }
        $tableSql = '`' . str_replace('`', '``', $table) . '`';

        $stmt = $pdo->query("SHOW CREATE TABLE $tableSql");
        $tableStructure = $stmt->fetch(PDO::FETCH_ASSOC);
        fwrite($fh, "\n\n" . (string)($tableStructure['Create Table'] ?? '') . ";\n\n");

        $stmt = $pdo->query("SELECT * FROM $tableSql");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $keys = array_map(static function ($key): string {
                return '`' . str_replace('`', '``', (string)$key) . '`';
            }, array_keys($row));
            $values = array_map(static function ($value) use ($pdo): string {
                return $value === null ? 'NULL' : $pdo->quote((string)$value);
            }, array_values($row));
            fwrite($fh, "INSERT INTO $tableSql (" . implode(', ', $keys) . ') VALUES (' . implode(', ', $values) . ");\n");
        }
    }
    fclose($fh);
    chmod($file, 0640);

    $files = glob($dir . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)$dbName) . '_*.sql') ?: [];
    $now = time();
    foreach ($files as $existingFile) {
        if (is_file($existingFile) && ($now - filemtime($existingFile) > $keepDays * 86400)) {
            unlink($existingFile);
        }
    }

    fwrite(STDOUT, "Backup-Datei geschrieben: {$file}\n");
} catch (Throwable $e) {
    fwrite(STDERR, "Fehler beim Erstellen des Backups: " . $e->getMessage() . "\n");
    exit(1);
}
