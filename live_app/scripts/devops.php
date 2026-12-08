<?php
/**
 * @doc-file
 * @doc-id live_app.scripts.devops
 * @doc-kind script
 * @doc-purpose Dev-Ops-Orchestrator fuer Test-/Entwicklungsumgebungen: setzt Benutzer zurueck, sichert und
 *             leert die Datenbank (Kill-Switch), erzeugt Uebungsdaten, simuliert ein komplettes 24h-Event
 *             (Echtzeit oder zeitgerafft) und erstellt einen Auswertungsbericht. Alle Vorgaenge werden
 *             protokolliert (storage/logs/devops_*.jsonl).
 * @doc-entry CLI-Aufruf: php scripts/devops.php <modus> [--param=wert ...]
 * @doc-input Datenbankverbindung aus config/.env; Parameter ueber die Kommandozeile.
 * @doc-output Konsolenbericht (STDOUT/STDERR) und Journal; Exit 0=OK, 1=Fehler, 2=Guard/Setup.
 * @doc-side-effects Schreibt Backups, Journal, Report und aendert bei destruktiven Modi die Datenbank.
 * @doc-note Fail-Closed: Alle destruktiven Modi verlangen APP_ENV=development/dev/local (siehe devops_is_enabled()).
 * @doc-note Modi: reset-users, wipe, seed, simulate, backup, report. Details: php scripts/devops.php help
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo 'Not Found';
    exit;
}

// @doc-note Die Datenbank wird erst nach der Hilfeprüfung geladen, damit "help" auch ohne DB funktioniert.

const DEVOPS_EXIT_OK = 0;
const DEVOPS_EXIT_ERROR = 1;
const DEVOPS_EXIT_GUARD = 2;

/**
 * Gibt eine Zeile auf STDOUT aus.
 *
 * @doc-function live_app.scripts.devops.devops_out
 * @doc-purpose Einheitliche Konsolenausgabe des Dev-Ops-Werkzeugs.
 * @doc-param string $message Meldung.
 * @doc-return void
 *
 * @param string $message Meldung.
 * @return void
 */
function devops_out(string $message): void
{
    fwrite(STDOUT, $message . PHP_EOL);
}

/**
 * Gibt eine Fehlerzeile auf STDERR aus.
 *
 * @doc-function live_app.scripts.devops.devops_err
 * @doc-purpose Einheitliche Fehlerausgabe des Dev-Ops-Werkzeugs.
 * @doc-param string $message Meldung.
 * @doc-return void
 *
 * @param string $message Meldung.
 * @return void
 */
function devops_err(string $message): void
{
    fwrite(STDERR, '[FEHLER] ' . $message . PHP_EOL);
}

/**
 * Wandelt die Rohargumente in Modus und Optionsliste um.
 *
 * @doc-function live_app.scripts.devops.devops_parse_args
 * @doc-purpose Trennt den ersten Positionsparameter (Modus) von --key=value-Optionen.
 * @doc-param array<int,string> $argv Rohargumente.
 * @doc-return array{mode:string,opts:array<string,string>} Modus und Optionsliste.
 *
 * @param array<int,string> $argv Rohargumente.
 * @return array{mode:string,opts:array<string,string>}
 */
function devops_parse_args(array $argv): array
{
    $mode = '';
    $opts = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            $eq = strpos($arg, '=');
            if ($eq === false) {
                $opts[substr($arg, 2)] = '1';
            } else {
                $opts[substr($arg, 2, $eq - 2)] = substr($arg, $eq + 1);
            }
        } elseif ($mode === '') {
            $mode = $arg;
        }
    }
    return ['mode' => $mode, 'opts' => $opts];
}

/**
 * Startet ein PHP-Skript in einem eigenen Prozess (blockierend, Ausgabe wird durchgereicht).
 *
 * @doc-function live_app.scripts.devops.devops_run_php
 * @doc-purpose Fuehrt Seed bzw. Simulations-Harness aus, ohne die eigene Umgebung zu verunreinigen.
 * @doc-param string $scriptPath Absoluter Pfad zum PHP-Skript.
 * @doc-param array<int,string> $args Argumente (ohne Interpreter).
 * @doc-param array<string,string> $env Zusaetzliche Umgebungsvariablen.
 * @doc-return int Exit-Code des gestarteten Prozesses.
 * @doc-note SEC-05: Aufruf ohne Shell als Argument-Array (proc_open); kein escapeshellarg-String mehr.
 *
 * @param string $scriptPath Absoluter Pfad zum PHP-Skript.
 * @param array<int,string> $args Argumente (ohne Interpreter).
 * @param array<string,string> $env Zusaetzliche Umgebungsvariablen.
 * @return int Exit-Code des gestarteten Prozesses.
 */
function devops_run_php(string $scriptPath, array $args, array $env = []): int
{
    if (!is_file($scriptPath)) {
        devops_err('Skript nicht gefunden: ' . $scriptPath);
        return 1;
    }
    $cmd = array_merge([PHP_BINARY, $scriptPath], $args);

    $envVars = null;
    if ($env !== []) {
        $base = getenv();
        $envVars = is_array($base) ? $base : [];
        foreach ($env as $k => $v) {
            $envVars[$k] = $v;
        }
    }

    // @doc-note STDIN/STDOUT/STDERR werden durchgereicht, damit die Ausgabe direkt in der Konsole erscheint.
    $process = @proc_open($cmd, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $envVars);
    if (!is_resource($process)) {
        devops_err('Prozess konnte nicht gestartet werden: ' . $scriptPath);
        return 1;
    }
    return (int)proc_close($process);
}

$parsed = devops_parse_args($argv);
$mode = $parsed['mode'];
$opts = $parsed['opts'];

if ($mode === '' || $mode === 'help' || isset($opts['help'])) {
    devops_out('Check Deck Dev-Ops-Werkzeug');
    devops_out('');
    devops_out('Verwendung: php scripts/devops.php <modus> [--param=wert ...]');
    devops_out('');
    devops_out('Modi:');
    devops_out('  reset-users    Setzt alle Benutzer zurueck und legt einen Standard-Admin an.');
    devops_out('                 --user=admin --role=admin');
    devops_out('                 Passwort aus DEVOPS_DEFAULT_ADMIN_PASS (.env), sonst interaktiv per STDIN.');
    devops_out('                 (Bewusst kein --password-Argument: kein Geheimnis in der Shell-History.)');
    devops_out('  wipe           Sichert (optional) die DB und leert sie danach (Kill-Switch).');
    devops_out('                 --backup=1 --with-users=0 --then-reset-users=0');
    devops_out('  seed           Erzeugt Uebungsdaten (ueber live_app/seed_test_data.php).');
    devops_out('                 --participants=300 --teams=20 --paid-ratio=0.8 --truncate=1');
    devops_out('  simulate       Simuliert ein 24h-Event (Echtzeit oder zeitgerafft).');
    devops_out('                 --participants=0 --lanes=16 --clicks-per-min=1 --duration-h=24 --speed=1');
    devops_out('                 --swimmers-per-counter=4');
    devops_out('  backup         Sichert die Datenbank (ohne sie zu aendern).');
    devops_out('                 --tag=manual');
    devops_out('  report         Erstellt einen Auswertungsbericht.');
    devops_out('                 --since=YYYY-MM-DD');
    devops_out('');
    devops_out('Alle Modi ausser report verlangen APP_ENV=development/dev/local.');
    exit(DEVOPS_EXIT_OK);
}

require_once dirname(__DIR__) . '/includes/db_connect.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/devops_lib.php';

if (!devops_is_enabled() && $mode !== 'report') {
    devops_err('Dev-Ops ist nur im Entwicklungsmodus erlaubt (APP_ENV=development/dev/local).');
    devops_err('Aktueller Wert: APP_ENV=' . devops_env('APP_ENV', '(nicht gesetzt)'));
    exit(DEVOPS_EXIT_GUARD);
}

$rc = DEVOPS_EXIT_OK;

switch ($mode) {
    case 'reset-users':
        $user = $opts['user'] ?? DEVOPS_DEFAULT_ADMIN_USER;
        $role = $opts['role'] ?? DEVOPS_DEFAULT_ADMIN_ROLE;
        // @doc-note SEC-02: Kein Klartext-Default im Code. Aus Sicherheitsgruenden wird das Passwort
        //           NICHT als CLI-Argument entgegengenommen (Shell-History), sondern nur aus der .env
        //           (DEVOPS_DEFAULT_ADMIN_PASS) oder interaktiv per STDIN.
        $pass = devops_default_admin_pass();
        if ($pass === '') {
            fwrite(STDERR, 'Standard-Passwort fuer den Reset-Admin (min. 12 Zeichen): ');
            $pass = trim((string)@fgets(STDIN));
        }
        $result = devops_reset_users($pdo, $user, $pass, $role);
        devops_journal('reset-users', [
            'ok' => $result['ok'],
            'user' => $user,
            'role' => $role,
            'error' => $result['error'],
        ]);
        if ($result['ok']) {
            devops_out('[ OK ] Benutzer zurueckgesetzt. Neuer Admin: ' . $user . ' (Rolle: ' . $role . ')');
            // @doc-note SEC: Es wird niemals ein Klartextpasswort ausgegeben oder geloggt.
            devops_out('       Passwort: gesetzt (aus .env/STDIN) - wird nicht protokolliert.');
        } else {
            devops_err($result['error']);
            $rc = DEVOPS_EXIT_ERROR;
        }
        break;

    case 'wipe':
        $doBackup = !isset($opts['backup']) || $opts['backup'] !== '0';
        $withUsers = ($opts['with-users'] ?? '0') === '1';
        $thenReset = ($opts['then-reset-users'] ?? '0') === '1';

        if ($doBackup) {
            devops_out('Erstelle Backup der Datenbank ...');
            $backup = devops_backup_database($pdo, 'killswitch');
            devops_journal('wipe', ['ok' => $backup['ok'], 'phase' => 'backup', 'file' => $backup['file'], 'bytes' => $backup['bytes'], 'error' => $backup['error']]);
            if (!$backup['ok']) {
                devops_err('Backup fehlgeschlagen - Leeren wird abgebrochen (Fail-Closed): ' . $backup['error']);
                exit(DEVOPS_EXIT_ERROR);
            }
            devops_out('[ OK ] Backup: ' . $backup['file'] . ' (' . $backup['bytes'] . ' Bytes)');
        }

        $tables = devops_tables($pdo);
        $wipeList = array_merge($tables['core'], $tables['lc']);
        if ($withUsers) {
            $wipeList = array_merge($wipeList, $tables['users']);
        }
        $wipe = devops_wipe_tables($pdo, $wipeList, $withUsers);
        devops_journal('wipe', ['ok' => $wipe['ok'], 'phase' => 'wipe', 'cleared' => $wipe['cleared'], 'with_users' => $withUsers, 'error' => $wipe['error']]);
        if (!$wipe['ok']) {
            devops_err($wipe['error']);
            $rc = DEVOPS_EXIT_ERROR;
        } else {
            devops_out('[ OK ] Geleert: ' . implode(', ', $wipe['cleared']));
        }

        if ($thenReset) {
            $result = devops_reset_users($pdo);
            devops_journal('reset-users', ['ok' => $result['ok'], 'user' => DEVOPS_DEFAULT_ADMIN_USER, 'role' => DEVOPS_DEFAULT_ADMIN_ROLE, 'error' => $result['error'], 'via' => 'wipe']);
            if ($result['ok']) {
                devops_out('[ OK ] Standard-Admin angelegt: ' . DEVOPS_DEFAULT_ADMIN_USER);
            } else {
                devops_err($result['error']);
                $rc = DEVOPS_EXIT_ERROR;
            }
        }
        break;

    case 'seed':
        $participants = max(1, (int)($opts['participants'] ?? 300));
        $teams = max(1, (int)($opts['teams'] ?? 20));
        $paidRatio = (float)($opts['paid-ratio'] ?? 0.8);
        $truncate = ($opts['truncate'] ?? '1') === '1';

        $seedArgs = [
            '--participants=' . $participants,
            '--teams=' . $teams,
            '--paid-ratio=' . $paidRatio,
        ];
        if ($truncate) {
            $seedArgs[] = '--truncate';
        }
        devops_journal('seed', ['ok' => true, 'phase' => 'start', 'participants' => $participants, 'teams' => $teams, 'paid_ratio' => $paidRatio, 'truncate' => $truncate]);
        $code = devops_run_php(dirname(__DIR__) . '/seed_test_data.php', $seedArgs);
        devops_journal('seed', ['ok' => $code === 0, 'phase' => 'done', 'exit' => $code]);
        if ($code !== 0) {
            devops_err('Seed fehlgeschlagen (Exit ' . $code . ').');
            $rc = DEVOPS_EXIT_ERROR;
        } else {
            devops_out('[ OK ] Uebungsdaten erzeugt.');
        }
        break;

    case 'simulate':
        $lanes = max(1, (int)($opts['lanes'] ?? (int)devops_env('LANE_COUNT', '16')));
        $clicksPerMin = max(0.01, (float)($opts['clicks-per-min'] ?? 1));
        $durationH = max(0.01, (float)($opts['duration-h'] ?? 24));
        $speed = max(1.0, (float)($opts['speed'] ?? 1));
        $participants = max(0, (int)($opts['participants'] ?? 0));
        $swimmersPerCounter = max(1, (int)($opts['swimmers-per-counter'] ?? 4));

        if ($participants > 0) {
            devops_out('Lege zuerst Uebungsdaten an (' . $participants . ' Teilnehmer) ...');
            $code = devops_run_php(dirname(__DIR__) . '/seed_test_data.php', ['--participants=' . $participants, '--truncate']);
            if ($code !== 0) {
                devops_err('Seed vor der Simulation fehlgeschlagen (Exit ' . $code . ').');
                exit(DEVOPS_EXIT_ERROR);
            }
        }

        // @doc-note Zeitmodell: interval_ms bestimmt das Tempo je Klick. speed=1 => Echtzeit (24h).
        $intervalMs = max(50, (int)round(60000.0 / ($clicksPerMin * $speed)));
        $clicksPerCounter = max(1, (int)round($durationH * 60.0 * $clicksPerMin));

        $profile = [
            'profiles' => [[
                'name'                 => 'devops_24h',
                'swimmer_scope'        => 'per_counter',
                'clients'              => $lanes,
                'swimmers_per_counter' => $swimmersPerCounter,
                'interval_ms'          => $intervalMs,
                'jitter_ms'            => 250,
                'duration_s'           => 0,
                'clicks_per_counter'   => $clicksPerCounter,
                'repeats'              => 1,
            ]],
        ];
        $profileFile = devops_logs_dir() . DIRECTORY_SEPARATOR . 'sim_profile_' . date('Ymd_His') . '.json';
        $written = @file_put_contents($profileFile, json_encode($profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        // @doc-note STAB-22: Fehlgeschlagener Profil-Write wird abgebrochen, damit das Harness nicht mit leerem Profil laeuft.
        if ($written === false) {
            devops_err('Profil-Datei konnte nicht geschrieben werden: ' . $profileFile);
            exit(DEVOPS_EXIT_ERROR);
        }

        devops_out(sprintf(
            'Simulation: %d Bahnen, %.2f Klicks/Bahn/Minute, %.1fh Event%s.',
            $lanes, $clicksPerMin, $durationH, $speed > 1 ? (' (zeitgerafft x' . $speed . ')') : ' (Echtzeit)'
        ));
        devops_journal('simulate', [
            'ok' => true,
            'phase' => 'start',
            'lanes' => $lanes,
            'clicks_per_min' => $clicksPerMin,
            'duration_h' => $durationH,
            'speed' => $speed,
            'interval_ms' => $intervalMs,
            'clicks_per_counter' => $clicksPerCounter,
            'profile_file' => $profileFile,
        ]);

        $harness = dirname(__DIR__, 2) . '/tests/lane_counter/03_event_day_simulation.php';
        $code = devops_run_php($harness, [], ['TH_LC_SIM_PROFILES_FILE' => $profileFile]);

        $resultFile = dirname(__DIR__, 2) . '/tests/_results/lane_counter_03_event_day_simulation.json';
        $summary = [];
        if (is_file($resultFile)) {
            $decoded = json_decode((string)@file_get_contents($resultFile), true);
            if (is_array($decoded)) {
                $summary = [
                    'exit'      => $code,
                    'metrics'   => $decoded['metrics'] ?? [],
                    'checks_ok' => count(array_filter((array)($decoded['checks'] ?? []), static fn ($c): bool => (bool)($c['ok'] ?? false))),
                    'checks'    => count((array)($decoded['checks'] ?? [])),
                    'findings'  => count((array)($decoded['findings'] ?? [])),
                ];
            }
        }
        devops_journal('simulate', array_merge(['ok' => $code === 0, 'phase' => 'done'], $summary));
        if ($code !== 0) {
            devops_err('Simulation beendet mit Exit ' . $code . ' (siehe Bericht).');
            $rc = DEVOPS_EXIT_ERROR;
        } else {
            devops_out('[ OK ] Simulation abgeschlossen.');
        }
        break;

    case 'backup':
        $tag = (string)($opts['tag'] ?? 'manual');
        devops_out('Erstelle Backup der Datenbank ...');
        $backup = devops_backup_database($pdo, $tag);
        devops_journal('backup', [
            'ok' => $backup['ok'],
            'via' => 'cli',
            'file' => $backup['file'] !== '' ? basename($backup['file']) : '',
            'bytes' => $backup['bytes'],
            'error' => $backup['error'],
        ]);
        if (!$backup['ok']) {
            devops_err('Backup fehlgeschlagen: ' . $backup['error']);
            $rc = DEVOPS_EXIT_ERROR;
        } else {
            devops_out('[ OK ] Backup: ' . basename($backup['file']) . ' (' . $backup['bytes'] . ' Bytes)');
        }
        break;

    case 'report':
        $since = $opts['since'] ?? '';
        $report = devops_report($pdo, $since);
        devops_out('=== Check Deck Dev-Ops-Bericht (' . $report['generated_at'] . ') ===');
        devops_out('');
        devops_out('Kennzahlen:');
        foreach ($report['stats'] as $k => $v) {
            devops_out(sprintf('  %-24s %d', $k, $v));
        }
        devops_out('');
        devops_out('Konsistenz (Wert > 0 = pruefen):');
        foreach ($report['consistency'] as $k => $v) {
            $flag = in_array($k, $report['critical'], true) ? 'KRITISCH' : 'info';
            devops_out(sprintf('  [%-8s] %-45s %d', $flag, $k, $v));
        }
        devops_out('');
        $j = $report['journal'];
        devops_out('Journal: ' . $j['total'] . ' Eintraege, ' . $j['errors'] . ' Fehler' . ($since !== '' ? ' (seit ' . $since . ')' : ''));
        foreach ($j['by_mode'] as $m => $c) {
            devops_out(sprintf('  %-14s %d', $m, $c));
        }
        devops_out('');
        devops_out($report['critical'] === [] ? 'ERGEBNIS: OK' : ('ERGEBNIS: ' . count($report['critical']) . ' kritische Inkonsistenz(en)'));
        if ($report['critical'] !== []) {
            $rc = DEVOPS_EXIT_ERROR;
        }
        break;

    default:
        devops_err('Unbekannter Modus: ' . $mode . ' (siehe: php scripts/devops.php help)');
        $rc = DEVOPS_EXIT_GUARD;
}

exit($rc);
