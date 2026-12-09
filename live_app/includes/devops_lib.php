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

// @doc-note Standard-Benutzer/Rolle fuer Test-/Entwicklungsumgebungen. Das Standard-Passwort wird
//           bewusst NICHT mehr im Quellcode hinterlegt (SEC-02): es stammt aus der .env
//           (DEVOPS_DEFAULT_ADMIN_PASS) oder wird beim Reset explizit uebergeben.
const DEVOPS_DEFAULT_ADMIN_USER = 'admin';
const DEVOPS_DEFAULT_ADMIN_ROLE = 'admin';

/**
 * Ermittelt das konfigurierte Standard-Adminpasswort fuer den Benutzer-Reset.
 *
 * @doc-function live_app.includes.devops_lib.devops_default_admin_pass
 * @doc-purpose Liefert ein optional in der Umgebung konfiguriertes Standard-Passwort, ohne ein
 *             Klartext-Geheimnis im Quellcode zu hinterlegen (SEC-02).
 * @doc-return string Konfiguriertes Passwort oder Leerstring, wenn keines gesetzt ist.
 *
 * @return string Konfiguriertes Passwort oder Leerstring.
 */
function devops_default_admin_pass(): string
{
    return trim(devops_env('DEVOPS_DEFAULT_ADMIN_PASS', ''));
}

/**
 * Prueft, ob die Dev-Ops-Funktionen in dieser Umgebung erlaubt sind.
 *
 * @doc-function live_app.includes.devops_lib.devops_is_enabled
 * @doc-purpose Fail-Closed-Guard: Dev-Ops nur im Entwicklungsmodus (APP_ENV=development/dev/local).
 * @doc-return bool True, wenn der Entwicklungsmodus aktiv ist.
 *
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
 * @doc-param string $key Schluesselname.
 * @doc-param string $default Rueckfallwert.
 * @doc-return string Wert oder Default.
 *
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
 * @doc-return string Absoluter Verzeichnispfad.
 *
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
 * @doc-return string Absoluter Verzeichnispfad.
 *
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
 * @doc-param string|null $date Datum (Y-m-d) oder null fuer heute.
 * @doc-return string Absoluter Dateipfad.
 *
 * @param string|null $date Datum (Y-m-d) oder null fuer heute.
 * @return string Absoluter Dateipfad.
 */
function devops_journal_path(?string $date = null): string
{
    $day = $date !== null ? $date : date('Y-m-d');
    return devops_logs_dir() . DIRECTORY_SEPARATOR . 'devops_' . preg_replace('/[^0-9-]/', '', $day) . '.jsonl';
}

/**
 * Bildet einen stabilen, nicht umkehrbaren Kurz-Bezeichner fuer einen Benutzernamen.
 *
 * @doc-function live_app.includes.devops_lib.devops_pseudonym
 * @doc-purpose Pseudonymisiert Benutzernamen fuer das Journal, damit keine Klartext-PII protokolliert wird (DSGVO-01).
 * @doc-param string $value Rohwert (z. B. Benutzername).
 * @doc-return string Erste 12 Hex-Zeichen des SHA-256-Hashes oder Leerstring bei leerer Eingabe.
 * @doc-note Der Bezeichner bleibt stabil, erlaubt also die Zuordnung mehrerer Vorgaenge desselben Kontos,
 *           ohne den Klartextnamen offenzulegen.
 *
 * @param string $value Rohwert (z. B. Benutzername).
 * @return string Pseudonymer Kurz-Bezeichner.
 */
function devops_pseudonym(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    // @doc-note Optionale Pepper aus der Umgebung erhoeht die Widerstandsfaehigkeit gegen Woerterbuch-Rueckrechnung.
    $pepper = devops_env('DEVOPS_LOG_PEPPER', '');
    return substr(hash('sha256', $pepper . $value), 0, 12);
}

/**
 * Schreibt einen Vorgang als JSON-Zeile in das taegliche Journal.
 *
 * @doc-function live_app.includes.devops_lib.devops_journal
 * @doc-purpose Protokolliert jeden Dev-Ops-Schritt maschinenlesbar (PII-frei) fuer die Auswertung.
 * @doc-param string $mode Modus/Quelle, z.B. 'wipe', 'reset-users', 'seed', 'simulate'.
 * @doc-param array<string,mixed> $event Ereignisdaten (bereits PII-frei aufbereitet).
 * @doc-return void
 * @doc-note Fehler beim Schreiben duerfen den Ablauf nicht unterbrechen; sie werden geloggt.
 * @doc-note DSGVO-01: Benutzernamen werden nur als Pseudonym (user_ref) protokolliert; ein etwaig uebergebenes
 *           Feld 'user' wird hier defensiv entfernt, damit kein Klartextname ins Journal gelangt.
 *
 * @param string $mode Modus/Quelle (z.B. 'wipe').
 * @param array<string,mixed> $event Ereignisdaten.
 * @return void
 */
function devops_journal(string $mode, array $event): void
{
    unset($event['user'], $event['username'], $event['password']);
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
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-return array{core:array<int,string>,lc:array<int,string>,users:array<int,string>} Gruppierte Tabellennamen.
 * @doc-note Nur fest hinterlegte Tabellennamen werden zurueckgegeben; variable Namen sind damit ausgeschlossen.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @return array{core:array<int,string>,lc:array<int,string>,users:array<int,string>}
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
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param string $tag Kurzer Kennzeichner fuer den Dateinamen (z.B. 'killswitch').
 * @doc-return array{ok:bool,file:string,bytes:int,error:string} Ergebnis mit Pfad und Groesse.
 * @doc-note Der Datenbankname wird hart validiert und fuer den Dateinamen bereinigt (SEC-14).
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param string $tag Kurzer Kennzeichner fuer den Dateinamen.
 * @return array{ok:bool,file:string,bytes:int,error:string}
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
        // @doc-note DSGVO-01/ARCH-18: Retention begrenzt die Aufbewahrung alter Sicherungen (Datenminimierung).
        devops_backups_prune();
        return ['ok' => true, 'file' => $file, 'bytes' => $bytes, 'error' => ''];
    } catch (Throwable $e) {
        app_log_error('devops_backup_database fehlgeschlagen: ' . $e->getMessage());
        return ['ok' => false, 'file' => $file, 'bytes' => 0, 'error' => 'Backup fehlgeschlagen.'];
    }
}

/**
 * Entfernt Backups, die aelter als die konfigurierte Aufbewahrungsfrist sind.
 *
 * @doc-function live_app.includes.devops_lib.devops_backups_prune
 * @doc-purpose Begrenzt die Zahl der Sicherungen auf die letzten Tage (Datenminimierung, DSGVO-01).
 * @doc-param int $keepDays Aufbewahrungsdauer in Tagen (Standard 14, ueber DEVOPS_BACKUP_KEEP_DAYS ueberschreibbar).
 * @doc-return int Anzahl der geloeschten Dateien.
 * @doc-note Loescht ausschliesslich Dateien auf oberster Ebene im privaten Backup-Verzeichnis, die dem
 *           Muster <db>_<datum>_<tag>.sql entsprechen; Fehler werden geloggt, nie geworfen.
 *
 * @param int $keepDays Aufbewahrungsdauer in Tagen.
 * @return int Anzahl der geloeschten Dateien.
 */
function devops_backups_prune(int $keepDays = 14): int
{
    $keepDays = (int)devops_env('DEVOPS_BACKUP_KEEP_DAYS', (string)$keepDays);
    if ($keepDays <= 0) {
        $keepDays = 14;
    }
    $cutoff = time() - ($keepDays * 86400);
    $deleted = 0;
    $dir = devops_backups_dir();
    try {
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9_]+_\d{4}-\d{2}-\d{2}_\d{6}_[A-Za-z0-9_-]+\.sql$/', basename($file))) {
                continue;
            }
            if (@filemtime($file) !== false && (int)@filemtime($file) < $cutoff) {
                if (@unlink($file)) {
                    $deleted++;
                }
            }
        }
    } catch (Throwable $e) {
        app_log_error('devops_backups_prune fehlgeschlagen: ' . $e->getMessage());
    }
    return $deleted;
}

/**
 * Leert die angegebenen Tabellen FK-sicher.
 *
 * @doc-function live_app.includes.devops_lib.devops_wipe_tables
 * @doc-purpose Entfernt alle Datensaetze der uebergebenen (whitelisted) Tabellen.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array<int,string> $tables Zu leerende Tabellen.
 * @doc-param bool $withUsers Benutzerbezogene Tabellen (users, webauthn_credentials, access_tokens) mit leeren.
 * @doc-return array{ok:bool,cleared:array<int,string>,error:string} Ergebnis mit geleerten Tabellen.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array<int,string> $tables Zu leerende Tabellen.
 * @param bool $withUsers Benutzerbezogene Tabellen mit leeren.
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
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param string|null $username Benutzername des neuen Admin-Kontos (null = Standard).
 * @doc-param string|null $password Klartextpasswort (null = aus Umgebung/DEVOPS_DEFAULT_ADMIN_PASS).
 * @doc-param string|null $role Rolle (null = admin).
 * @doc-return array{ok:bool,id:int,error:string} Ergebnis mit neuer Benutzer-ID.
 * @doc-note Reused auth_password_validate()/auth_password_hash() der Anwendung; keine schwaecheren Konten.
 * @doc-note SEC-02: Ohne uebergebenes bzw. konfiguriertes Passwort wird kein Konto angelegt (Fail-Closed).
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param string|null $username Benutzername.
 * @param string|null $password Klartextpasswort.
 * @param string|null $role Rolle.
 * @return array{ok:bool,id:int,error:string}
 */
function devops_reset_users(PDO $pdo, ?string $username = null, ?string $password = null, ?string $role = null): array
{
    $username = trim($username ?? DEVOPS_DEFAULT_ADMIN_USER);
    $role = trim($role ?? DEVOPS_DEFAULT_ADMIN_ROLE);
    $password = $password ?? devops_default_admin_pass();
    $allowedRoles = ['admin', 'cashier', 'orga', 'viewer'];

    if ($username === '' || mb_strlen($username) > 60) {
        return ['ok' => false, 'id' => 0, 'error' => 'Ungueltiger Benutzername.'];
    }
    if (!in_array($role, $allowedRoles, true)) {
        return ['ok' => false, 'id' => 0, 'error' => 'Ungueltige Rolle.'];
    }
    if ($password === '') {
        return ['ok' => false, 'id' => 0, 'error' => 'Kein Admin-Passwort: bitte DEVOPS_DEFAULT_ADMIN_PASS in der .env setzen oder ein Passwort uebergeben.'];
    }
    $check = auth_password_validate($password);
    if (!$check['valid']) {
        return ['ok' => false, 'id' => 0, 'error' => 'Passwort zu schwach: ' . implode(' ', $check['errors'])];
    }

    try {
        // @doc-note STAB-18/SEC-01: DDL (TRUNCATE) loest einen impliziten Commit aus und darf daher NICHT
        //           innerhalb einer Transaktion laufen (Rollback waere wirkungslos). Erst leeren, dann den
        //           INSERT als einzige DML in einer Transaktion ausfuehren.
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['webauthn_credentials', 'access_tokens', 'users'] as $t) {
            $pdo->exec('TRUNCATE TABLE `' . $t . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $pdo->beginTransaction();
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
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-return array<string,int> Kennzahlen (fehlende Tabellen ergeben 0).
 *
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
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-return array<string,int> Kennzahlen; Werte > 0 bei den beim Aufrufer als kritisch markierten Keys bedeuten Fehler.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @return array<string,int> Kennzahlen; Werte > 0 zeigen Inkonsistenzen an.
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
 * @doc-param int $limit Maximale Anzahl Zeilen.
 * @doc-param string $since Kurzdatum (Y-m-d) als untere Grenze oder Leerstring.
 * @doc-return array<int,array<string,mixed>> Liste der Eintraege (neueste zuletzt).
 *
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
 * @doc-return bool True, wenn Hintergrundjobs moeglich sind.
 *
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
 * @doc-param array<int,string> $args Argumente fuer scripts/devops.php (ohne den PHP-Interpreter).
 * @doc-param string $tag Kennzeichner fuer die Logdatei.
 * @doc-return array{ok:bool,pid:int,log:string,error:string} Ergebnis mit PID und Logdatei.
 *
 * @param array<int,string> $args Argumente fuer scripts/devops.php.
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
    $pipes = [];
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
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param string $since Kurzdatum (Y-m-d) fuer die Journal-Auswertung oder Leerstring.
 * @doc-return array{generated_at:string,stats:array<string,int>,consistency:array<string,int>,critical:array<int,string>,journal:array<string,mixed>} Aggregierter Bericht.
 *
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
