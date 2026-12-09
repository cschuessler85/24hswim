<?php
/**
 * @doc-file
 * @doc-id live_app.includes.admin_devops_endpoints
 * @doc-kind helper-module
 * @doc-purpose Kapselt die Dev-Ops-JSON-Endpunkte (Kill-Switch) der Admin-Oberflaeche ausserhalb des grossen
 *             Seitencontrollers: Status/Bericht, Backup, Leeren, Benutzer-Reset, Seed und Simulation.
 * @doc-entry Aufruf aus `devops.php` nach erfolgreicher Admin-Anmeldung.
 * @doc-input PDO-Verbindung, aktueller Benutzer, POST-Parameter und CSRF-Token.
 * @doc-output JSON-Antworten fuer die Dev-Ops-Seite.
 * @doc-side-effects Sichert und leert bei Bedarf die Datenbank, setzt Benutzer zurueck, startet Hintergrundjobs
 *                  und schreibt Journal-Eintraege (nur im Entwicklungsmodus, Fail-Closed).
 */
declare(strict_types=1);

require_once __DIR__ . '/devops_lib.php';

/**
 * Sendet eine JSON-Antwort und beendet die Anfrage.
 *
 * @doc-function live_app.includes.admin_devops_endpoints.admin_devops_json_response
 * @doc-purpose Einheitliche JSON-Antwort ueber den zentralen Helper app_json_response().
 * @doc-param array<string,mixed> $payload Antwortdaten.
 * @doc-param int $status HTTP-Statuscode, Standard 200.
 * @doc-return never Die Funktion beendet den Request.
 * @doc-note ARCH-22: Bewusste, minimale Duplikation zu admin_audit_json_response() (identischer Ein-Zeilen-
 *           Wrapper). Die Endpunkt-Module bleiben damit unabhaengig voneinander ladbar; beide delegieren an
 *           dieselbe Single Source of Truth app_json_response().
 *
 * @param array<string,mixed> $payload Antwortdaten.
 * @param int $status HTTP-Statuscode, Standard 200.
 * @return never
 */
function admin_devops_json_response(array $payload, int $status = 200): never
{
    app_json_response($payload, $status);
}

/**
 * Ermittelt die angeforderte Dev-Ops-Aktion (POST hat Vorrang vor URL).
 *
 * @doc-function live_app.includes.admin_devops_endpoints.admin_devops_current_ajax_action
 * @doc-purpose Bestimmt die Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.
 * @doc-return string Getrimmter Aktionsname oder Leerstring.
 *
 * @return string Getrimmter Aktionsname oder Leerstring.
 */
function admin_devops_current_ajax_action(): string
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
 * Validiert und lokalisiert einen Hintergrundjob-Logpfad.
 *
 * @doc-function live_app.includes.admin_devops_endpoints.admin_devops_job_log_path
 * @doc-purpose Stellt sicher, dass nur Logdateien innerhalb des privaten Log-Verzeichnisses gelesen werden.
 * @doc-param string $name Uebergebener Logname (wird auf den Basisnamen reduziert).
 * @doc-return string|null Absoluter Pfad innerhalb von storage/logs oder null.
 * @doc-note SEC: Nur Dateien mit dem Praefix devops_job_ und der Endung .log werden akzeptiert (Path-Traversal-Schutz).
 *
 * @param string $name Uebergebener Logname.
 * @return string|null Absoluter Pfad oder null.
 */
function admin_devops_job_log_path(string $name): ?string
{
    $base = basename(str_replace('\\', '/', $name));
    if (!str_starts_with($base, 'devops_job_') || !str_ends_with($base, '.log')) {
        return null;
    }
    if (preg_match('/^devops_job_[A-Za-z0-9_\-]+\.log$/', $base) !== 1) {
        return null;
    }
    $path = devops_logs_dir() . DIRECTORY_SEPARATOR . $base;
    return is_file($path) ? $path : null;
}

/**
 * Verarbeitet Dev-Ops-AJAX-Aktionen und beendet die Anfrage bei bekannter Aktion.
 *
 * @doc-function live_app.includes.admin_devops_endpoints.admin_handle_devops_ajax
 * @doc-purpose Bedient den Web-Kill-Switch zentral mit Rollen-, Dev-Modus-, Methoden- und CSRF-Pruefung.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array<string,mixed> $currentUser Angemeldeter Benutzer mit Rolle.
 * @doc-return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 * @doc-note Fail-Closed: Alle zustandsaendernden Aktionen verlangen admin-Rolle, POST, CSRF-Token und
 *           APP_ENV=development/dev/local. In Produktion bleiben sie gesperrt.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array<string,mixed> $currentUser Angemeldeter Benutzer mit Rolle.
 * @return bool True, wenn die Aktion behandelt wurde, sonst false.
 */
function admin_handle_devops_ajax(PDO $pdo, array $currentUser): bool
{
    $ajaxAction = admin_devops_current_ajax_action();
    $knownActions = [
        'devops_status',
        'devops_report',
        'devops_backup',
        'devops_wipe',
        'devops_reset_users',
        'devops_seed',
        'devops_simulate',
        'devops_job_tail',
    ];
    if (!in_array($ajaxAction, $knownActions, true)) {
        return false;
    }

    if (($currentUser['role'] ?? '') !== 'admin') {
        admin_devops_json_response(['success' => false, 'error' => 'Zugriff verweigert.'], 403);
        return true;
    }

    // @doc-note Lesende Aktionen sind auch per GET erlaubt; alles andere ausschliesslich per POST (SEC-09).
    // @doc-note SEC-04: devops_job_tail liest Job-Logs und wird daher wie eine schreibende Aktion nur per
    //           POST mit CSRF-Token bedient, damit der Logabruf nicht ueber GET (CSRF-frei) ausloesbar ist.
    $readOnly = in_array($ajaxAction, ['devops_status', 'devops_report'], true);
    if (!$readOnly) {
        app_require_post();
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            admin_devops_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
            return true;
        }
        if (!devops_is_enabled()) {
            admin_devops_json_response(['success' => false, 'error' => 'Dev-Ops ist nur im Entwicklungsmodus erlaubt (APP_ENV=development).'], 403);
            return true;
        }
    }

    if ($ajaxAction === 'devops_status') {
        $report = devops_report($pdo);
        admin_devops_json_response([
            'success'     => true,
            'enabled'     => devops_is_enabled(),
            'cli'         => devops_cli_available(),
            'stats'       => $report['stats'],
            'consistency' => $report['consistency'],
            'critical'    => $report['critical'],
            'server_time' => date('c'),
        ]);
        return true;
    }

    if ($ajaxAction === 'devops_report') {
        $since = trim((string)($_REQUEST['since'] ?? ''));
        $report = devops_report($pdo, $since);
        admin_devops_json_response(['success' => true, 'report' => $report]);
        return true;
    }

    if ($ajaxAction === 'devops_job_tail') {
        $path = admin_devops_job_log_path((string)($_POST['log'] ?? ''));
        if ($path === null) {
            admin_devops_json_response(['success' => false, 'error' => 'Logdatei nicht gefunden.'], 404);
            return true;
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES) ?: [];
        if (count($lines) > 300) {
            $lines = array_slice($lines, -300);
        }
        admin_devops_json_response(['success' => true, 'log' => basename($path), 'lines' => $lines]);
        return true;
    }

    if ($ajaxAction === 'devops_backup') {
        // @doc-note PERF-18: Backup bevorzugt als Hintergrundjob (kein Request-Timeout bei großen Tabellen).
        $job = devops_run_cli_background(['backup', '--tag=manual'], 'backup');
        if ($job['ok']) {
            devops_journal('backup', ['ok' => true, 'phase' => 'start', 'via' => 'web', 'log' => basename($job['log']), 'pid' => $job['pid']]);
            admin_devops_json_response(['success' => true, 'job' => 'backup', 'pid' => $job['pid'], 'log' => basename($job['log'])]);
            return true;
        }
        // @doc-note Fallback (proc_open gesperrt): synchron sichern.
        $backup = devops_backup_database($pdo, 'manual');
        devops_journal('backup', ['ok' => $backup['ok'], 'via' => 'web-sync', 'file' => basename($backup['file']), 'bytes' => $backup['bytes'], 'error' => $backup['error']]);
        if (!$backup['ok']) {
            admin_devops_json_response(['success' => false, 'error' => 'Backup fehlgeschlagen: ' . $backup['error']], 500);
            return true;
        }
        admin_devops_json_response(['success' => true, 'file' => basename($backup['file']), 'bytes' => $backup['bytes'], 'sync' => true]);
        return true;
    }

    if ($ajaxAction === 'devops_wipe') {
        $withUsers = ((string)($_POST['with_users'] ?? '0')) === '1';
        $thenReset = ((string)($_POST['then_reset_users'] ?? '0')) === '1';

        // @doc-note PERF-18: Kill-Switch (Backup + Leeren + optional Reset) als Hintergrundjob starten.
        //           Die Fail-Closed-Reihenfolge (Backup vor Wipe) ist im CLI-Modus implementiert.
        $job = devops_run_cli_background([
            'wipe',
            '--backup=1',
            '--with-users=' . ($withUsers ? '1' : '0'),
            '--then-reset-users=' . ($thenReset ? '1' : '0'),
        ], 'wipe');
        if ($job['ok']) {
            devops_journal('wipe', ['ok' => true, 'phase' => 'start', 'via' => 'web', 'with_users' => $withUsers, 'then_reset_users' => $thenReset, 'log' => basename($job['log']), 'pid' => $job['pid']]);
            admin_devops_json_response(['success' => true, 'job' => 'wipe', 'pid' => $job['pid'], 'log' => basename($job['log'])]);
            return true;
        }

        // @doc-note Fallback (proc_open gesperrt): synchron, Fail-Closed: erst sichern, dann leeren.
        $backup = devops_backup_database($pdo, 'killswitch');
        devops_journal('wipe', ['ok' => $backup['ok'], 'phase' => 'backup', 'via' => 'web', 'file' => basename($backup['file']), 'bytes' => $backup['bytes'], 'error' => $backup['error']]);
        if (!$backup['ok']) {
            admin_devops_json_response(['success' => false, 'error' => 'Backup fehlgeschlagen - Leeren abgebrochen (Fail-Closed): ' . $backup['error']], 500);
            return true;
        }

        $tables = devops_tables($pdo);
        $wipeList = array_merge($tables['core'], $tables['lc']);
        if ($withUsers) {
            $wipeList = array_merge($wipeList, $tables['users']);
        }
        $wipe = devops_wipe_tables($pdo, $wipeList, $withUsers);
        devops_journal('wipe', ['ok' => $wipe['ok'], 'phase' => 'wipe', 'via' => 'web', 'cleared' => $wipe['cleared'], 'with_users' => $withUsers, 'error' => $wipe['error']]);
        if (!$wipe['ok']) {
            admin_devops_json_response(['success' => false, 'error' => $wipe['error']], 500);
            return true;
        }

        $payload = [
            'success'      => true,
            'backup_file' => basename($backup['file']),
            'backup_bytes' => $backup['bytes'],
            'cleared'      => $wipe['cleared'],
        ];

        if ($thenReset) {
            $reset = devops_reset_users($pdo);
            devops_journal('reset-users', ['ok' => $reset['ok'], 'via' => 'wipe', 'user_ref' => devops_pseudonym(DEVOPS_DEFAULT_ADMIN_USER), 'role' => DEVOPS_DEFAULT_ADMIN_ROLE, 'error' => $reset['error']]);
            $payload['reset_user'] = $reset['ok'] ? DEVOPS_DEFAULT_ADMIN_USER : '';
            $payload['reset_ok'] = $reset['ok'];
            if (!$reset['ok']) {
                $payload['error'] = $reset['error'];
            }
        }

        admin_devops_json_response($payload);
        return true;
    }

    if ($ajaxAction === 'devops_reset_users') {
        $user = trim((string)($_POST['username'] ?? DEVOPS_DEFAULT_ADMIN_USER));
        $pass = (string)($_POST['password'] ?? '');
        $role = trim((string)($_POST['role'] ?? DEVOPS_DEFAULT_ADMIN_ROLE));
        // @doc-note SEC-02: Kein Klartext-Default im Code; leeres Feld faellt auf DEVOPS_DEFAULT_ADMIN_PASS (.env) zurueck.
        if ($pass === '') {
            $pass = devops_default_admin_pass();
        }
        if ($pass === '') {
            admin_devops_json_response(['success' => false, 'error' => 'Bitte ein Passwort mit mindestens 12 Zeichen angeben (oder DEVOPS_DEFAULT_ADMIN_PASS in der .env setzen).'], 400);
            return true;
        }
        $result = devops_reset_users($pdo, $user, $pass, $role);
        devops_journal('reset-users', ['ok' => $result['ok'], 'via' => 'web', 'user_ref' => devops_pseudonym($user), 'role' => $role, 'error' => $result['error']]);
        if (!$result['ok']) {
            admin_devops_json_response(['success' => false, 'error' => $result['error']], 400);
            return true;
        }
        // @doc-note SEC: Es wird kein Klartextpasswort zurueckgegeben oder protokolliert.
        admin_devops_json_response(['success' => true, 'user' => $user, 'role' => $role]);
        return true;
    }

    if ($ajaxAction === 'devops_seed') {
        $participants = max(1, (int)($_POST['participants'] ?? 300));
        $teams = max(1, (int)($_POST['teams'] ?? 20));
        $paidRatio = max(0.0, min(1.0, (float)($_POST['paid_ratio'] ?? 0.8)));
        $truncate = ((string)($_POST['truncate'] ?? '1')) === '1';

        $args = ['seed', '--participants=' . $participants, '--teams=' . $teams, '--paid-ratio=' . $paidRatio];
        if ($truncate) {
            $args[] = '--truncate';
        }
        $job = devops_run_cli_background($args, 'seed');
        devops_journal('seed', ['ok' => $job['ok'], 'phase' => 'start', 'via' => 'web', 'participants' => $participants, 'teams' => $teams, 'paid_ratio' => $paidRatio, 'truncate' => $truncate, 'log' => $job['log'] !== '' ? basename($job['log']) : '', 'pid' => $job['pid'], 'error' => $job['error']]);
        if (!$job['ok']) {
            admin_devops_json_response(['success' => false, 'error' => $job['error'], 'cli_hint' => 'php scripts/devops.php seed --participants=' . $participants . ' --teams=' . $teams], 500);
            return true;
        }
        admin_devops_json_response(['success' => true, 'job' => 'seed', 'pid' => $job['pid'], 'log' => basename($job['log'])]);
        return true;
    }

    // devops_simulate
    $lanes = max(1, (int)($_POST['lanes'] ?? (int)devops_env('LANE_COUNT', '16')));
    $clicksPerMin = max(0.01, (float)($_POST['clicks_per_min'] ?? 1));
    $durationH = max(0.01, (float)($_POST['duration_h'] ?? 24));
    $speed = max(1.0, (float)($_POST['speed'] ?? 1));
    $participants = max(0, (int)($_POST['participants'] ?? 0));

    $args = ['simulate', '--lanes=' . $lanes, '--clicks-per-min=' . $clicksPerMin, '--duration-h=' . $durationH, '--speed=' . $speed];
    if ($participants > 0) {
        $args[] = '--participants=' . $participants;
    }
    $job = devops_run_cli_background($args, 'simulate');
    devops_journal('simulate', ['ok' => $job['ok'], 'phase' => 'start', 'via' => 'web', 'lanes' => $lanes, 'clicks_per_min' => $clicksPerMin, 'duration_h' => $durationH, 'speed' => $speed, 'participants' => $participants, 'log' => $job['log'] !== '' ? basename($job['log']) : '', 'pid' => $job['pid'], 'error' => $job['error']]);
    if (!$job['ok']) {
        admin_devops_json_response(['success' => false, 'error' => $job['error'], 'cli_hint' => 'php scripts/devops.php simulate --lanes=' . $lanes . ' --clicks-per-min=' . $clicksPerMin . ' --duration-h=' . $durationH . ' --speed=' . $speed], 500);
        return true;
    }
    admin_devops_json_response(['success' => true, 'job' => 'simulate', 'pid' => $job['pid'], 'log' => basename($job['log'])]);
    return true;
}
