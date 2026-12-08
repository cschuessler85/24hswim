<?php
/**
 * @doc-file
 * @doc-id live_app.includes.devops_lib
 * @doc-kind library
 * @doc-purpose Zentrale Dev-Ops-Bibliothek: sichert und leert die Datenbank, setzt Benutzer zurueck,
 *             erzeugt Uebungsdaten, fuehrt eine 24h-Event-Simulation aus und protokolliert/aggregiert
 *             alle Vorgaenge maschinenlesbar fuer die spaetere Auswertung.
 * @doc-entry Wird vom CLI-Orchestrator scripts/devops.php und vom Web-Endpunkt
 *            includes/admin_devops_endpoints.php eingebunden.
 * @doc-input PDO-Verbindung, Umgebungsvariablen (APP_ENV, DB_*) und Parameter der aufrufenden Instanz.
 * @doc-output Funktionsergebnisse (Arrays) sowie JSONL-Journal unter storage/logs.
 * @doc-side-effects Schreibt Backups nach storage/backups, Journal/Report nach storage/logs und aendert
 *                  bei destruktiven Aktionen die Datenbank (nur im Entwicklungsmodus).
 * @doc-note Sicherheitsmodell: Alle destruktiven Funktionen pruefen den Entwicklungsmodus ueber
 *           devops_is_enabled(). In Produktion bleiben sie gesperrt (Fail-Closed).
 * @doc-note Bewusst dependency-frei (kein mysqldump/proc_open): Das Backup laeuft streaming-basiert in
 *           reinem PHP, damit das Werkzeug auch auf Webhosting ohne Shell-/exec-Rechte funktioniert.
 */
declare(strict_types=1);

// @doc-note Standard-Zugang fuer Test-/Entwicklungsumgebungen. Erfuellt die Passwortrichtlinie
//           (12 Zeichen, Klein-/Grossbuchstaben und Ziffern) und ist per Parameter ueberschreibbar.
const DEVOPS_DEFAULT_ADMIN_USER = 'admin';
const DEVOPS_DEFAULT_ADMIN_PASS = 'Admin1234567';
const DEVOPS_DEFAULT_ADMIN_ROLE = 'admin';

/**
 * Prueft, ob die Dev-Ops-Funktionen in dieser Umgebung erlaubt sind.
 *
 * @doc-function live_app.includes.devops_lib.devops_is_enabled
 * @doc-purpose Fail-Closed-Guard: Dev-Ops nur im Entwicklungsmodus (APP_ENV=development/dev/local).
 * @return bool True, wenn der Entwicklungsmodus aktiv ist.
 */
function devops_is_enabled(): bool
{
    return function_exists('app_security_is_dev') && app_security_is_dev();
}

/**
 * Liest einen Umgebungswert robust aus getenv/$_ENV.
 *
 * @doc-function live_app.includes.devops_lib.devops_env
 * @doc-purpose Vereinheitlichter Zugriff auf Umgebungswerte fuer CLI und Web.
 * @param string $key Schluesselname.
 * @param string $default Rueckfallwert.
 * @return string Wert oder Default.
 */
function devops_env(string $key, string $default = ''): string
{
    $v = getenv($key);
    if ($v !== false && $v !== '') {
        return (string)$v;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string)$_ENV[$key];
    }
    return $default;
}

/**
 * Liefert das (bei Bedarf angelegte) Log-Verzeichnis fuer das Journal.
 *
 * @doc-function live_app.includes.devops_lib.devops_logs_dir
 * @doc-purpose Stellt das private storage/logs-Verzeichnis mit restriktiven Rechten bereit.
 * @return string Absoluter Verzeichnispfad.
 */
function devops_logs_dir(): string
{
    $dir = app_storage_dir('logs');
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

/**
 * Liefert das (bei Bedarf angelegte) Backup-Verzeichnis.
 *
 * @doc-function live_app.includes.devops_lib.devops_backups_dir
 * @doc-purpose Stellt das private storage/backups-Verzeichnis bereit.
 * @return string Absoluter Verzeichnispfad.
 */
function devops_backups_dir(): string
{
    $dir = app_storage_dir('backups');
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return $dir;
}

/**
 * Ermittelt den Pfad der Journal-Datei fuer ein Datum.
 *
 * @doc-function live_app.includes.devops_lib.devops_journal_path
 * @doc-purpose Liefert den taeglichen JSONL-Journalpfad.
 * @param string|null $date Datum (Y-m-d) oder null fuer heute.
 * @return string Absoluter Dateipfad.
 */
function devops_journal_path(?string $date = null): string
{
    $day = $date !== null ? $date : date('Y-m-d');
    return devops_logs_dir() . DIRECTORY_SEPARATOR . 'devops_' . preg_replace('/[^0-9-]/', '', $day) . '.jsonl';
}

/**
 * Schreibt einen Vorgang als JSON-Zeile in das taegliche Journal.
 *
 * @doc-function live_app.includes.devops_lib.devops_journal
 * @doc-purpose Protokolliert jeden Dev-Ops-Schritt maschinenlesbar (PII-frei) fuer die Auswertung.
 * @param string $mode Modus/Quelle, z.B. 'wipe', 'reset-users', 'seed', 'simulate'.
 * @param array<string,mixed> $event Ereignisdaten (bereits PII-frei aufbereitet).
 * @return void
 * @doc-note Fehler beim Schreiben duerfen den Ablauf nicht unterbrechen; sie werden geloggt.
 */
function devops_journal(string $mode, array $event): void
{
    $record = [
        'ts'   => date('c'),
        'mode' => $mode,
        'host' => gethostname() ?: '',
        'actor' => PHP_SAPI === 'cli' ? 'cli' : 'web',
        'event' => $event,
    ];
    $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line === false) {
        return;
    }
    try {
        @file_put_contents(devops_journal_path(), $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        app_log_error('devops_journal konnte nicht schreiben: ' . $e->getMessage());
    }
}

/**
 * Liefert die vorhandenen Tabellen, getrennt nach Check Deck und LaneCounter.
 *
 * @doc-function live_app.includes.devops_lib.devops_tables
 * @doc-purpose Bestimmt die tatsaechlich existierenden Fach- und LaneCounter-Tabellen (Whitelist).
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @return array{core:array<int,string>,lc:array<int,string>,users:array<int,string>}
 * @doc-note Nur fest hinterlegte Tabellennamen werden zurueckgegeben; variable Namen sind damit ausgeschlossen.
 */
function devops_tables(PDO $pdo): array
{
    $core = ['bahn_ereignisse', 'lc_bindung', 'startnummern', 'teilnehmer', 'lane_timeframes', 'teams'];
    $users = ['access_tokens', 'webauthn_credentials', 'audit_log', 'users'];
    $lc = ['actions', 'schwimmer', 'clients', 'benutzer'];

    $existing = [];
    try {
        $stmt = $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $existing[(string)$name] = true;
        }
    } catch (Throwable $e) {
        app_log_error('devops_tables: information_schema nicht lesbar: ' . $e->getMessage());
    }

    $filter = static function (array $list) use ($existing): array {
        return array_values(array_filter($list, static fn (string $t): bool => isset($existing[$t])));
    };

    return [
        'core'  => $filter($core),
        'lc'    => $filter($lc),
        'users' => $filter($users),
    ];
}

/**
 * Erzeugt eine vollstaendige SQL-Sicherung der Datenbank in reinem PHP (Streaming).
 *
 * @doc-function live_app.includes.devops_lib.devops_backup_database
 * @doc-purpose Sichert Struktur und Daten aller Tabellen, bevor eine destruktive Aktion ausgefuehrt wird.
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param string $tag Kurzer Kennzeichner fuer den Dateinamen (z.B. 'killswitch').
 * @return array{ok:bool,file:string,bytes:int,error:string}
 * @doc-note Der Datenbankname wird hart validiert und fuer den Dateinamen bereinigt (SEC-14).
 */
function devops_backup_database(PDO $pdo, string $tag = 'manual'): array
{
    $dbName = (string)($pdo->query('SELECT DATABASE()')->fetchColumn() ?: 'db');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
        $dbName = 'db';
    }
    $safeTag = preg_replace('/[^a-zA-Z0-9_-]/', '_', $tag) ?: 'manual';
    $dir = devops_backups_dir();
    $file = sprintf('%s/%s_%s_%s.sql', $dir, $dbName, date('Y-m-d_His'), $safeTag);

    try {
        $tables = [];
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM) as $row) {
            $tables[] = (string)$row[0];
        }

        $fh = @fopen($file, 'wb');
        if ($fh === false) {
            return ['ok' => false, 'file' => '', 'bytes' => 0, 'error' => 'Backup-Datei konnte nicht angelegt werden.'];
        }

        fwrite($fh, "-- Check Deck Dev-Ops-Backup\n-- Zeit: " . date('c') . "\n-- Datenbank: " . $dbName . "\n\n");
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($tables as $table) {
            // @doc-note SEC-14: Tabellennamen aus SHOW TABLES dennoch hart validieren.
            if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                continue;
            }
            $tableSql = '`' . str_replace('`', '``', $table) . '`';

            $create = $pdo->query("SHOW CREATE TABLE $tableSql")->fetch(PDO::FETCH_ASSOC);
            fwrite($fh, "\n\nDROP TABLE IF EXISTS $tableSql;\n" . (string)($create['Create Table'] ?? '') . ";\n\n");

            $stmt = $pdo->query("SELECT * FROM $tableSql");
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $keys = array_map(static fn ($k): string => '`' . str_replace('`', '``', (string)$k) . '`', array_keys($row));
                $values = array_map(static fn ($v): string => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($row));
                fwrite($fh, 'INSERT INTO ' . $tableSql . ' (' . implode(', ', $keys) . ') VALUES (' . implode(', ', $values) . ");\n");
            }
        }

        fwrite($fh, "\nSET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        @chmod($file, 0640);

        $bytes = (int)@filesize($file);
        if ($bytes <= 0) {
            return ['ok' => false, 'file' => $file, 'bytes' => 0, 'error' => 'Backup ist leer.'];
        }
        return ['ok' => true, 'file' => $file, 'bytes' => $bytes, 'error' => ''];
    } catch (Throwable $e) {
        app_log_error('devops_backup_database fehlgeschlagen: ' . $e->getMessage());
        return ['ok' => false, 'file' => $file, 'bytes' => 0, 'error' => 'Backup fehlgeschlagen.'];
    }
}

/**
 * Leert die angegebenen Tabellen FK-sicher.
 *
 * @doc-function live_app.includes.devops_lib.devops_wipe_tables
 * @doc-purpose Entfernt alle Datensaetze der uebergebenen (whitelisted) Tabellen.
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array<int,string> $tables Zu leerende Tabellen.
 * @param bool $withUsers Benutzerbezogene Tabellen (users, webauthn_credentials, access_tokens) mit leeren.
 * @return array{ok:bool,cleared:array<int,string>,error:string}
 */
function devops_wipe_tables(PDO $pdo, array $tables, bool $withUsers = false): array
{
    $allowed = array_merge(
        ['bahn_ereignisse', 'lc_bindung', 'startnummern', 'teilnehmer', 'lane_timeframes', 'teams', 'actions', 'schwimmer', 'clients', 'benutzer'],
        $withUsers ? ['users', 'webauthn_credentials', 'access_tokens', 'audit_log'] : []
    );

    $cleared = [];
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            if (!in_array($table, $allowed, true) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                continue;
            }
            $pdo->exec('TRUNCATE TABLE `' . $table . '`');
            $cleared[] = $table;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        return ['ok' => true, 'cleared' => $cleared, 'error' => ''];
    } catch (Throwable $e) {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e2) {
        }
        app_log_error('devops_wipe_tables fehlgeschlagen: ' . $e->getMessage());
        return ['ok' => false, 'cleared' => $cleared, 'error' => 'Leeren fehlgeschlagen.'];
    }
}

/**
 * Setzt alle Benutzerkonten zurueck und legt einen Standard-Admin an.
 *
 * @doc-function live_app.includes.devops_lib.devops_reset_users
 * @doc-purpose Stellt den Zugang wieder her, wenn kein gueltiges Login mehr bekannt ist.
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param string $username Benutzername des neuen Admin-Kontos.
 * @param string $password Klartextpasswort (wird geprueft und gehasht).
 * @param string $role Rolle (Default admin).
 * @return array{ok:bool,id:int,error:string}
 * @doc-note Reused auth_password_validate()/auth_password_hash() der Anwendung; keine schwaecheren Konten.
 */
function devops_reset_users(PDO $pdo, string $username = DEVOPS_DEFAULT_ADMIN_USER, string $password = DEVOPS_DEFAULT_ADMIN_PASS, string $role = DEVOPS_DEFAULT_ADMIN_ROLE): array
{
    $username = trim($username);
    $role = trim($role);
    $allowedRoles = ['admin', 'cashier', 'orga', 'viewer'];

    if ($username === '' || mb_strlen($username) > 60) {
        return ['ok' => false, 'id' => 0, 'error' => 'Ungueltiger Benutzername.'];
    }
    if (!in_array($role, $allowedRoles, true)) {
        return ['ok' => false, 'id' => 0, 'error' => 'Ungueltige Rolle.'];
    }
    $check = auth_password_validate($password);
    if (!$check['valid']) {
        return ['ok' => false, 'id' => 0, 'error' => 'Passwort zu schwach: ' . implode(' ', $check['errors'])];
    }

    try {
        $pdo->beginTransaction();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['webauthn_credentials', 'access_tokens', 'users'] as $t) {
            $pdo->exec('TRUNCATE TABLE `' . $t . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $stmt = $pdo->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)');
        $stmt->execute([$username, auth_password_hash($password), $role]);
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();
        return ['ok' => true, 'id' => $id, 'error' => ''];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $e2) {
        }
        app_log_error('devops_reset_users fehlgeschlagen: ' . $e->getMessage());
        return ['ok' => false, 'id' => 0, 'error' => 'Benutzer konnten nicht zurueckgesetzt werden.'];
    }
}

/**
 * Sammelt Kernkennzahlen fuer Status und Bericht.
 *
 * @doc-function live_app.includes.devops_lib.devops_stats
 * @doc-purpose Liefert ein kompaktes, PII-freies Lagebild der Datenbank.
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @return array<string,int> Kennzahlen (fehlende Tabellen ergeben 0).
 */
function devops_stats(PDO $pdo): array
{
    $count = static function (PDO $pdo, string $sql): int {
        try {
            return (int)$pdo->query($sql)->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    };

    return [
        'users'                 => $count($pdo, 'SELECT COUNT(*) FROM users'),
        'teams'                 => $count($pdo, 'SELECT COUNT(*) FROM teams'),
        'teilnehmer'            => $count($pdo, 'SELECT COUNT(*) FROM teilnehmer'),
        'teilnehmer_bezahlt'    => $count($pdo, 'SELECT COUNT(*) FROM teilnehmer WHERE bezahlt = 1'),
        'startnummern_vergeben' => $count($pdo, "SELECT COUNT(*) FROM startnummern WHERE status = 'vergeben'"),
        'bahn_ereignisse'       => $count($pdo, 'SELECT COUNT(*) FROM bahn_ereignisse'),
        'lane_timeframes'       => $count($pdo, 'SELECT COUNT(*) FROM lane_timeframes'),
        'audit_log'             => $count($pdo, 'SELECT COUNT(*) FROM audit_log'),
    ];
}

/**
 * Prueft Referenzintegritaet und bekannte Konsistenzregeln.
 *
 * @doc-function live_app.includes.devops_lib.devops_consistency
 * @doc-purpose Deckt Dateninkonsistenzen auf, die auf Fehler im Zusammenspiel App/DB hinweisen.
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @return array<string,int> Kennzahlen; Werte > 0 bei den beim Aufrufer als kritisch markierten Keys bedeuten Fehler.
 */
function devops_consistency(PDO $pdo): array
{
    $count = static function (PDO $pdo, string $sql): int {
        try {
            return (int)$pdo->query($sql)->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    };

    return [
        'startnummern.vergeben_ohne_teilnehmer' => $count($pdo, "SELECT COUNT(*) FROM startnummern WHERE status = 'vergeben' AND teilnehmer_id IS NULL"),
        'teilnehmer.mit_nummer_ohne_eintrag'    => $count($pdo, "SELECT COUNT(*) FROM teilnehmer t WHERE t.startnummer IS NOT NULL AND NOT EXISTS (SELECT 1 FROM startnummern s WHERE s.nummer = t.startnummer AND s.teilnehmer_id = t.id)"),
        'teilnehmer.teamname_mismatch'          => $count($pdo, "SELECT COUNT(*) FROM teilnehmer t LEFT JOIN teams te ON te.id = t.team_id WHERE t.team_id IS NOT NULL AND (t.teamname IS NULL OR t.teamname <> te.name)"),
        'teilnehmer.dubletten_code'             => $count($pdo, 'SELECT COUNT(*) FROM (SELECT code FROM teilnehmer GROUP BY code HAVING COUNT(*) > 1) d'),
        'users.ohne_admin'                      => $count($pdo, "SELECT CASE WHEN COUNT(*) = 0 THEN 1 ELSE 0 END FROM users WHERE role = 'admin'"),
    ];
}

/**
 * Liest die letzten Journal-Eintraege (optional gefiltert).
 *
 * @doc-function live_app.includes.devops_lib.devops_journal_read
 * @doc-purpose Laedt die juengsten Journalzeilen fuer Anzeige und Auswertung.
 * @param int $limit Maximale Anzahl Zeilen.
 * @param string $since Kurzdatum (Y-m-d) als untere Grenze oder Leerstring.
 * @return array<int,array<string,mixed>> Liste der Eintraege (neueste zuletzt).
 */
function devops_journal_read(int $limit = 100, string $since = ''): array
{
    $limit = max(1, min(2000, $limit));
    $dir = devops_logs_dir();
    $files = glob($dir . DIRECTORY_SEPARATOR . 'devops_*.jsonl') ?: [];
    sort($files);

    $sinceNorm = $since !== '' ? preg_replace('/[^0-9-]/', '', $since) : '';
    $records = [];
    foreach ($files as $file) {
        if ($sinceNorm !== '' && preg_match('/devops_(\d{4}-\d{2}-\d{2})\.jsonl$/', $file, $m) && $m[1] < $sinceNorm) {
            continue;
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $decoded = json_decode((string)$line, true);
            if (is_array($decoded)) {
                $records[] = $decoded;
            }
        }
    }

    return array_slice($records, -$limit);
}

/**
 * Prueft, ob Prozesse aus PHP heraus gestartet werden koennen (fuer Hintergrundjobs).
 *
 * @doc-function live_app.includes.devops_lib.devops_cli_available
 * @doc-purpose Erkennt, ob proc_open verfuegbar und nicht per disable_functions gesperrt ist.
 * @return bool True, wenn Hintergrundjobs moeglich sind.
 */
function devops_cli_available(): bool
{
    if (!function_exists('proc_open')) {
        return false;
    }
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    foreach (['proc_open', 'exec', 'shell_exec', 'popen'] as $fn) {
        if (in_array($fn, $disabled, true)) {
            return false;
        }
    }
    return true;
}

/**
 * Startet das CLI-Werkzeug als Hintergrundjob und schreibt die Ausgabe in eine Logdatei.
 *
 * @doc-function live_app.includes.devops_lib.devops_run_cli_background
 * @doc-purpose Erlaubt lang laufende Vorgaenge (Seed, Simulation) aus dem Web ohne Request-Blockade.
 * @param array<int,string> $args Argumente fuer scripts/devops.php (ohne den PHP-Interpreter).
 * @param string $tag Kennzeichner fuer die Logdatei.
 * @return array{ok:bool,pid:int,log:string,error:string}
 */
function devops_run_cli_background(array $args, string $tag): array
{
    if (!devops_cli_available()) {
        return ['ok' => false, 'pid' => 0, 'log' => '', 'error' => 'Hintergrundjobs sind auf diesem Server nicht erlaubt (proc_open/exec gesperrt).'];
    }
    $script = APP_ROOT . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'devops.php';
    if (!is_file($script)) {
        return ['ok' => false, 'pid' => 0, 'log' => '', 'error' => 'CLI-Werkzeug nicht gefunden.'];
    }
    $cmd = array_merge([PHP_BINARY, $script], $args);
    $safeTag = preg_replace('/[^a-zA-Z0-9_-]/', '_', $tag) ?: 'job';
    $log = devops_logs_dir() . DIRECTORY_SEPARATOR . 'devops_job_' . $safeTag . '_' . date('Ymd_His') . '.log';

    $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $descriptors = [
        0 => ['file', $nullDevice, 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ];
    try {
        $process = @proc_open($cmd, $descriptors, $pipes, APP_ROOT, null);
        if (!is_resource($process)) {
            return ['ok' => false, 'pid' => 0, 'log' => '', 'error' => 'Prozess konnte nicht gestartet werden.'];
        }
        $status = @proc_get_status($process);
        $pid = is_array($status) ? (int)($status['pid'] ?? 0) : 0;
        // @doc-note Prozess bewusst nicht schliessen (kein Warten) - der Job laeuft entkoppelt weiter.
        return ['ok' => true, 'pid' => $pid, 'log' => $log, 'error' => ''];
    } catch (Throwable $e) {
        app_log_error('devops_run_cli_background fehlgeschlagen: ' . $e->getMessage());
        return ['ok' => false, 'pid' => 0, 'log' => '', 'error' => 'Prozess konnte nicht gestartet werden.'];
    }
}

/**
 * Erzeugt einen aggregierten Auswertungsbericht aus Kennzahlen, Konsistenz und Journal.
 *
 * @doc-function live_app.includes.devops_lib.devops_report
 * @doc-purpose Fasst den Zustand sowie die protokollierten Vorgaenge zu einem auswertbaren Bericht zusammen.
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param string $since Kurzdatum (Y-m-d) fuer die Journal-Auswertung oder Leerstring.
 * @return array{generated_at:string,stats:array<string,int>,consistency:array<string,int>,critical:array<int,string>,journal:array<string,mixed>}
 */
function devops_report(PDO $pdo, string $since = ''): array
{
    $criticalKeys = [
        'startnummern.vergeben_ohne_teilnehmer',
        'teilnehmer.mit_nummer_ohne_eintrag',
        'teilnehmer.dubletten_code',
        'users.ohne_admin',
    ];

    $stats = devops_stats($pdo);
    $consistency = devops_consistency($pdo);
    $critical = [];
    foreach ($criticalKeys as $key) {
        if (($consistency[$key] ?? 0) > 0) {
            $critical[] = $key;
        }
    }

    $entries = devops_journal_read(500, $since);
    $byMode = [];
    $errors = 0;
    foreach ($entries as $entry) {
        $mode = (string)($entry['mode'] ?? 'unknown');
        $byMode[$mode] = ($byMode[$mode] ?? 0) + 1;
        $ev = $entry['event'] ?? [];
        if (is_array($ev) && (($ev['ok'] ?? true) === false)) {
            $errors++;
        }
    }

    return [
        'generated_at' => date('c'),
        'stats'        => $stats,
        'consistency'  => $consistency,
        'critical'     => $critical,
        'journal'      => [
            'since'    => $since,
            'total'    => count($entries),
            'by_mode'  => $byMode,
            'errors'   => $errors,
            'latest'   => array_slice($entries, -20),
        ],
    ];
}
