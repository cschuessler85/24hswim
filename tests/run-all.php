<?php
/**
 * @doc-file
 * @doc-id tests.run-all
 * @doc-kind test-runner
 * @doc-purpose Orchestriert alle Test-Suiten (functional, load, stress, security, infra), fuehrt sie
 *             sequenziell als eigene PHP-Prozesse aus, sammelt die JSON-Ergebnisse und erzeugt eine
 *             Gesamtauswertung mit eindeutigem Exit-Code.
 * @doc-entry CLI: php tests/run-all.php [--category=security] [--only=sec1] [--list] [--help] [--strict]
 * @doc-input tests/.env.test bzw. Umgebungsvariablen (siehe tests/.env.test.example).
 * @doc-output Konsolen-Zusammenfassung und tests/_results/aggregate.json.
 * @doc-side-effects Startet Kindprozesse (php), schreibt Ergebnisdateien.
 * @doc-note Exit-Codes: 0 = alle OK, 1 = mindestens ein FAIL, 2 = SETUP-Fehler, 3 = nur SKIPs.
 *           --strict wertet SKIP als Fehler (nuetzlich fuer CI auf einem vorbereiteten Staging).
 */
declare(strict_types=1);

require_once __DIR__ . '/lib/harness.php';

const TH_CATEGORIES = ['functional', 'security', 'load', 'stress', 'infra', 'lane_counter'];

/**
 * Ermittelt alle Suite-Dateien gruppiert nach Kategorie.
 *
 * @doc-function tests.run-all.th_discover_suites
 * @doc-purpose Findet alle ausfuehrbaren Suiten unter tests/<kategorie>/*.php.
 * @return array<string,array<int,string>> Kategorie => absolute Dateipfade.
 */
function th_discover_suites(): array
{
    $root = TH_TESTS_ROOT;
    $suites = [];
    foreach (TH_CATEGORIES as $cat) {
        $dir = $root . '/' . $cat;
        if (!is_dir($dir)) {
            continue;
        }
        $files = glob($dir . '/*.php') ?: [];
        sort($files);
        $suites[$cat] = $files;
    }
    return $suites;
}

/**
 * Fuehrt eine einzelne Suite in einem eigenen PHP-Prozess aus.
 *
 * @doc-function tests.run-all.th_run_suite
 * @doc-purpose Startet eine Suite, misst die Dauer und liefert Exit-Code samt Ergebnis-JSON.
 * @param string $file Absoluter Pfad zur Suite.
 * @param string $resultFile Ziel der Ergebnisdatei.
 * @return array{file:string,exit:int,duration_s:float,result:array<string,mixed>|null,output:string}
 */
function th_run_suite(string $file, string $resultFile): array
{
    @unlink($resultFile);
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $env['TH_RESULT_FILE'] = $resultFile;

    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file);
    $t0 = microtime(true);
    $proc = proc_open($cmd, $descriptors, $pipes, TH_TESTS_ROOT, $env);
    $output = '';
    if (is_resource($proc)) {
        $output .= (string)stream_get_contents($pipes[1]);
        $output .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
    } else {
        $exit = TH_EXIT_SETUP;
        $output = 'Suite konnte nicht gestartet werden.';
    }
    $duration = round(microtime(true) - $t0, 3);

    echo $output;

    $result = null;
    if (is_file($resultFile)) {
        $decoded = json_decode((string)file_get_contents($resultFile), true);
        if (is_array($decoded)) {
            $result = $decoded;
        }
    }

    return ['file' => $file, 'exit' => $exit, 'duration_s' => $duration, 'result' => $result, 'output' => $output];
}

/**
 * Gibt die Hilfe aus.
 *
 * @doc-function tests.run-all.th_print_help
 * @doc-purpose Beschreibt die Aufrufvarianten des Runners.
 * @return void
 */
function th_print_help(): void
{
    echo <<<TXT
Check Deck - Test-Suite Runner

Aufruf:
  php tests/run-all.php [Optionen]

Optionen:
  --category=<name>  Nur eine Kategorie: functional|security|load|stress|infra|lane_counter
  --only=<substr>    Nur Suiten, deren Dateiname den Teilstring enthaelt (z.B. sec1)
  --list             Suiten auflisten und beenden
  --strict           SKIP als Fehler werten
  --help             Diese Hilfe

Konfiguration: tests/.env.test (Vorlage: tests/.env.test.example).

Exit-Codes: 0=OK, 1=FAIL, 2=SETUP, 3=nur SKIP.
TXT;
    echo PHP_EOL;
}

/**
 * Parst die Kommandozeilenargumente.
 *
 * @doc-function tests.run-all.th_parse_args
 * @doc-purpose Wandelt --key=value-Argumente in ein Optionsarray.
 * @return array<string,mixed> Optionen.
 */
function th_parse_args(array $argv): array
{
    $opt = ['category' => null, 'only' => null, 'list' => false, 'strict' => false, 'help' => false];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--list') {
            $opt['list'] = true;
        } elseif ($arg === '--strict') {
            $opt['strict'] = true;
        } elseif ($arg === '--help' || $arg === '-h') {
            $opt['help'] = true;
        } elseif (str_starts_with($arg, '--category=')) {
            $opt['category'] = substr($arg, 11);
        } elseif (str_starts_with($arg, '--only=')) {
            $opt['only'] = substr($arg, 7);
        }
    }
    return $opt;
}

// ---------------------------------------------------------------------------
// Hauptablauf
// ---------------------------------------------------------------------------
$opt = th_parse_args($argv ?? []);

if ($opt['help']) {
    th_print_help();
    exit(TH_EXIT_OK);
}

$allSuites = th_discover_suites();

if ($opt['list']) {
    foreach ($allSuites as $cat => $files) {
        foreach ($files as $f) {
            echo $cat . '/' . basename($f) . PHP_EOL;
        }
    }
    exit(TH_EXIT_OK);
}

if ($opt['category'] !== null && !in_array($opt['category'], TH_CATEGORIES, true)) {
    fwrite(STDERR, 'Unbekannte Kategorie: ' . $opt['category'] . PHP_EOL);
    exit(TH_EXIT_SETUP);
}

$resultsDir = TH_TESTS_ROOT . '/_results';
if (!is_dir($resultsDir)) {
    @mkdir($resultsDir, 0775, true);
}

$selected = [];
foreach ($allSuites as $cat => $files) {
    if ($opt['category'] !== null && $cat !== $opt['category']) {
        continue;
    }
    foreach ($files as $f) {
        if ($opt['only'] !== null && !str_contains(basename($f), (string)$opt['only'])) {
            continue;
        }
        $selected[] = ['category' => $cat, 'file' => $f];
    }
}

if ($selected === []) {
    fwrite(STDERR, 'Keine Suiten ausgewaehlt (tests/ vorhanden?).' . PHP_EOL);
    exit(TH_EXIT_SETUP);
}

echo '========================================================================' . PHP_EOL;
echo ' Check Deck - Test-Suite' . PHP_EOL;
echo ' Ziel: ' . (th_cfg('TH_BASE_URL', '(nicht gesetzt)')) . PHP_EOL;
echo ' Suiten: ' . count($selected) . PHP_EOL;
echo '========================================================================' . PHP_EOL;

$aggregated = ['started' => date('c'), 'target' => (string)th_cfg('TH_BASE_URL', ''), 'suites' => [], 'findings' => [], 'metrics' => []];
$worstExit = TH_EXIT_OK;
$t0 = microtime(true);

foreach ($selected as $entry) {
    $slug = th_slug($entry['category'] . '_' . basename($entry['file'], '.php'));
    echo PHP_EOL . '>>> ' . $entry['category'] . '/' . basename($entry['file']) . PHP_EOL;
    $res = th_run_suite($entry['file'], $resultsDir . '/' . $slug . '.json');

    $summary = $res['result']['summary'] ?? ['PASS' => 0, 'FAIL' => 0, 'SKIP' => 0];
    $aggregated['suites'][] = [
        'category'   => $entry['category'],
        'name'       => basename($entry['file']),
        'exit'       => $res['exit'],
        'duration_s' => $res['duration_s'],
        'summary'    => $summary,
        'resilience' => $res['result']['resilience'] ?? null,
    ];
    foreach (($res['result']['findings'] ?? []) as $f) {
        $f['suite'] = $entry['category'] . '/' . basename($entry['file']);
        $aggregated['findings'][] = $f;
    }
    foreach (($res['result']['metrics'] ?? []) as $m) {
        $aggregated['metrics'][] = $m + ['suite' => $entry['category'] . '/' . basename($entry['file'])];
    }

    // Rangfolge: FAIL (3) > SETUP (2) > SKIP (1) > OK (0).
    $rank = static fn(int $exit): int => match ($exit) {
        TH_EXIT_FAIL  => 3,
        TH_EXIT_SETUP => 2,
        TH_EXIT_SKIP  => 1,
        default       => 0,
    };
    if ($rank($res['exit']) > $rank($worstExit)) {
        $worstExit = $res['exit'];
    }
}

$aggregated['duration_s'] = round(microtime(true) - $t0, 3);
$aggregated['worst_exit'] = $worstExit;
@file_put_contents($resultsDir . '/aggregate.json', json_encode($aggregated, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

// ---------------------------------------------------------------------------
// Zusammenfassung
// ---------------------------------------------------------------------------
echo PHP_EOL . '========================================================================' . PHP_EOL;
echo ' GESAMTAUSWERTUNG' . PHP_EOL;
echo '========================================================================' . PHP_EOL;
$totPass = $totFail = $totSkip = 0;
foreach ($aggregated['suites'] as $s) {
    $totPass += (int)($s['summary']['PASS'] ?? 0);
    $totFail += (int)($s['summary']['FAIL'] ?? 0);
    $totSkip += (int)($s['summary']['SKIP'] ?? 0);
    $label = ['0' => 'OK  ', '1' => 'FAIL', '2' => 'SETUP', '3' => 'SKIP'][(string)$s['exit']] ?? '?';
    printf("  [%-5s] %-42s P=%d F=%d S=%d  %.2fs\n", $label, $s['category'] . '/' . $s['name'], (int)($s['summary']['PASS'] ?? 0), (int)($s['summary']['FAIL'] ?? 0), (int)($s['summary']['SKIP'] ?? 0), (float)$s['duration_s']);
}
echo '------------------------------------------------------------------------' . PHP_EOL;
echo ' Summe: PASS=' . $totPass . ' FAIL=' . $totFail . ' SKIP=' . $totSkip . ' Dauer=' . $aggregated['duration_s'] . 's' . PHP_EOL;

$crit = array_values(array_filter($aggregated['findings'], static fn($f) => in_array($f['severity'] ?? '', ['kritisch', 'hoch'], true)));
if ($crit !== []) {
    echo PHP_EOL . ' Kritische/hohe Findings:' . PHP_EOL;
    foreach ($crit as $f) {
        echo '  - [' . strtoupper((string)$f['severity']) . '] ' . $f['id'] . ' ' . $f['title'] . ' (' . $f['suite'] . ')' . PHP_EOL;
    }
}
echo PHP_EOL . ' Ergebnis-JSON: ' . $resultsDir . '/aggregate.json' . PHP_EOL;

if ($opt['strict'] && $totSkip > 0 && $worstExit === TH_EXIT_SKIP) {
    $worstExit = TH_EXIT_FAIL;
}
exit($worstExit);
