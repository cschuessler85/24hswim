<?php
/**
 * @doc-file
 * @doc-id tests.lib.harness
 * @doc-kind test-library
 * @doc-purpose Zentrale Testbibliothek der Test- und Pruefsuite: laedt die Testkonfiguration, setzt die
 *             Sicherheits-Guardrails (Schutz vor Produktivsystemen), sammelt Testergebnisse, Metriken,
 *             Findings und Resilienzbewertungen und schreibt am Ende ein maschinenlesbares JSON-Ergebnis.
 * @doc-entry Wird von jeder Suite ueber require_once lib/harness.php eingebunden; th_boot() aktiviert die Suite.
 * @doc-input Umgebungsvariablen bzw. tests/.env.test (Ziel-URLs, Testdatenbank, Testbenutzer, Deckelungen).
 * @doc-output JSON-Ergebnisdatei (TH_RESULT_FILE) sowie Konsolen-Zusammenfassung; Exit-Code 0=OK, 1=FAIL,
 *             2=SETUP/Guard-Fehler, 3=SKIP (kein Ziel/noch nicht ausgefuehrt).
 * @doc-side-effects Legt Ergebnisverzeichnisse an, schreibt Ergebnisdateien, oeffnet HTTP-/DB-Verbindungen.
 * @doc-note Keine Produktivdaten: Ohne TH_ALLOW_PRODUCTION=1 bricht das Harness ab, wenn die Zieldatenbank
 *           keinen Test-/Staging-Hinweis traegt.
 */
declare(strict_types=1);

if (defined('TH_HARNESS_LOADED')) {
    return;
}
define('TH_HARNESS_LOADED', true);

if (!defined('TH_TESTS_ROOT')) {
    define('TH_TESTS_ROOT', dirname(__DIR__));
}

require_once __DIR__ . '/http.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/metrics.php';

const TH_EXIT_OK    = 0;
const TH_EXIT_FAIL  = 1;
const TH_EXIT_SETUP = 2;
const TH_EXIT_SKIP  = 3;

/**
 * @var array<string,mixed> $GLOBALS['th_state'] Sammelzustand der aktuell laufenden Suite.
 */
$GLOBALS['th_state'] = [
    'meta'       => [],
    'checks'     => [],
    'metrics'    => [],
    'findings'   => [],
    'notes'      => [],
    'resilience' => null,
    'started_at' => microtime(true),
];

/**
 * Liest einen Konfigurationswert: Umgebung zuerst, dann tests/.env.test, dann Default.
 *
 * @doc-function tests.lib.harness.th_cfg
 * @doc-purpose Liefert einen Testkonfigurationswert mit klarer Prioritaet und sicheren Defaults.
 * @param string $key Schluesselname (z.B. TH_BASE_URL).
 * @param mixed $default Rueckfallwert.
 * @return mixed Konfigurationswert.
 */
function th_cfg(string $key, mixed $default = null): mixed
{
    static $fileVars = null;
    static $alias = [
        'TH_DB_NAME' => 'DB_NAME',
        'TH_DB_HOST' => 'DB_HOST',
        'TH_DB_USER' => 'DB_USER',
        'TH_DB_PASS' => 'DB_PASS',
    ];

    $env = getenv($key);
    if ($env !== false && $env !== '') {
        return $env;
    }

    if ($fileVars === null) {
        $fileVars = [];
        $path = TH_TESTS_ROOT . DIRECTORY_SEPARATOR . '.env.test';
        if (is_readable($path)) {
            foreach ((array)file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim((string)$line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $fileVars[trim($k)] = trim($v, " \t\"'");
            }
        }
    }

    if (array_key_exists($key, $fileVars)) {
        return $fileVars[$key];
    }
    // Fallback auf die Check-Deck-Variablennamen, damit tests/.env.test nur die DB einmal nennen muss.
    if (isset($alias[$key]) && isset($fileVars[$alias[$key]])) {
        return $fileVars[$alias[$key]];
    }

    return $default;
}

/**
 * Startet eine Suite: laedt Guardrails, setzt Metadaten und registriert den Abschluss-Handler.
 *
 * @doc-function tests.lib.harness.th_boot
 * @doc-purpose Initialisiert eine Suite inkl. Umgebungs-Guard und Ergebnisausgabe.
 * @param string $suite Id der Suite (z.B. functional/01_auth).
 * @param string $purpose Kurzbeschreibung.
 * @return void
 */
function th_boot(string $suite, string $purpose): void
{
    $GLOBALS['th_state']['meta'] = [
        'suite'    => $suite,
        'purpose'  => $purpose,
        'php'      => PHP_VERSION,
        'os'       => PHP_OS_FAMILY,
        'host'     => gethostname() ?: '',
        'started'  => date('c'),
    ];

    th_guard_environment();
}

/**
 * Erzwingt die Guardrails gegen versehentliche Produktivtests.
 *
 * @doc-function tests.lib.harness.th_guard_environment
 * @doc-purpose Bricht ab, wenn weder Ziel-URL noch Testdatenbank einen Test-/Staging-Hinweis tragen.
 * @return void
 * @doc-note Ausnahme nur mit TH_ALLOW_PRODUCTION=1. Ausgabe auf STDERR, Exit 2.
 */
function th_guard_environment(): void
{
    if (th_cfg('TH_ALLOW_PRODUCTION', '0') === '1') {
        th_note('WARNUNG: TH_ALLOW_PRODUCTION=1 aktiv - Produktivsystem nicht ausgeschlossen.');
        return;
    }

    $violations = [];

    $base = (string)th_cfg('TH_BASE_URL', '');
    if ($base !== '' && !th_host_looks_like_test($base)) {
        $violations[] = 'TH_BASE_URL zeigt nicht auf Test/Staging: ' . $base;
    }

    $dbName = (string)th_cfg('TH_DB_NAME', '');
    if ($dbName !== '' && !th_host_looks_like_test($dbName)) {
        $violations[] = 'TH_DB_NAME traegt keinen Test-/Staging-Hinweis: ' . $dbName;
    }

    if ($violations !== []) {
        fwrite(STDERR, "ABBRUCH (Guardrails):\n - " . implode("\n - ", $violations) . "\n"
            . "Setze TH_ALLOW_PRODUCTION=1 nur bewusst, um gegen Produktiv zu testen.\n");
        th_finish();
        exit(TH_EXIT_SETUP);
    }
}

/**
 * Prueft, ob ein String (Host oder DB-Name) auf Test/Staging/Dev hindeutet.
 *
 * @doc-function tests.lib.harness.th_host_looks_like_test
 * @doc-purpose Erkennt Test-/Staging-Hinweise in Host- oder Datenbanknamen.
 * @param string $value Zu pruefender Wert.
 * @return bool true bei Test-/Staging-/Dev-Hinweis oder lokalem Host.
 */
function th_host_looks_like_test(string $value): bool
{
    $v = strtolower($value);
    foreach (['test', 'staging', 'stage', 'dev', 'local', 'localhost', '127.0.0.1', 'sandbox', 'qa'] as $needle) {
        if (str_contains($v, $needle)) {
            return true;
        }
    }
    return false;
}

/**
 * Macht eine Zieltests-URL aus dem Konfigurationswert.
 *
 * @doc-function tests.lib.harness.th_base_url
 * @doc-purpose Normalisiert die Check-Deck-Basis-URL (ohne Slash am Ende).
 * @return string Basis-URL oder leerer String.
 */
function th_base_url(): string
{
    return rtrim((string)th_cfg('TH_BASE_URL', ''), '/');
}

/**
 * Prueft die Erreichbarkeit einer Basis-URL.
 *
 * @doc-function tests.lib.harness.th_preflight
 * @doc-purpose Stellt per HTTP-Abruf fest, ob ein Zielsystem erreichbar ist.
 * @param string $url Zu pruefende URL.
 * @return array{reachable:bool,status:int,error:string}
 */
function th_preflight(string $url): array
{
    if ($url === '') {
        return ['reachable' => false, 'status' => 0, 'error' => 'keine URL konfiguriert'];
    }
    $r = th_http('GET', $url, ['timeout' => 8, 'follow' => true]);
    return [
        'reachable' => $r['error'] === '' && $r['status'] > 0,
        'status'    => (int)$r['status'],
        'error'     => (string)$r['error'],
    ];
}

/**
 * Fordert ein erreichbares Ziel und beendet die Suite sonst sauber als SKIP.
 *
 * @doc-function tests.lib.harness.th_require_target
 * @doc-purpose Prueft Erreichbarkeit und beendet die Suite als SKIP, wenn das Ziel fehlt.
 * @param string $url Basis-/Ziel-URL.
 * @param string $label Anzeigename.
 * @return void
 */
function th_require_target(string $url, string $label): void
{
    if ($url === '') {
        th_skip('Ziel erreichbar (' . $label . ')', 'TH_BASE_URL/TH_LC_URL nicht konfiguriert.');
        th_finish();
        exit(TH_EXIT_SKIP);
    }
    $pf = th_preflight($url);
    if (!$pf['reachable']) {
        th_skip('Ziel erreichbar (' . $label . ')', 'Nicht erreichbar: ' . ($pf['error'] !== '' ? $pf['error'] : 'HTTP ' . $pf['status']));
        th_finish();
        exit(TH_EXIT_SKIP);
    }
}

/**
 * Erfasst ein Testergebnis (Bestanden/Durchgefallen).
 *
 * @doc-function tests.lib.harness.th_check
 * @doc-purpose Prueft eine Bedingung und protokolliert sie mit Name und Detail.
 * @param string $name Testname.
 * @param bool $pass Ergebnis.
 * @param string $detail Detailtext.
 * @param string $severity Schweregrad bei Fehlschlag (kritisch|hoch|mittel|niedrig|info).
 * @param string $recommendation Empfehlung bei Fehlschlag.
 * @return bool Das uebergebene Ergebnis (fuer Verkettung).
 */
function th_check(string $name, bool $pass, string $detail = '', string $severity = 'mittel', string $recommendation = ''): bool
{
    $GLOBALS['th_state']['checks'][] = [
        'name'   => $name,
        'status' => $pass ? 'PASS' : 'FAIL',
        'detail' => $detail,
    ];
    if (!$pass) {
        th_finding($severity, 'CHK', $name, $detail, $recommendation);
    }
    $icon = $pass ? 'PASS' : 'FAIL';
    echo '  [' . $icon . '] ' . $name . ($detail !== '' ? ' - ' . $detail : '') . PHP_EOL;
    return $pass;
}

/**
 * Protokolliert ein uebersprungenes Testelement.
 *
 * @doc-function tests.lib.harness.th_skip
 * @doc-purpose Haelt fest, dass ein Test mangels Voraussetzung nicht ausgefuehrt wurde.
 * @param string $name Testname.
 * @param string $reason Grund.
 * @return void
 */
function th_skip(string $name, string $reason): void
{
    $GLOBALS['th_state']['checks'][] = ['name' => $name, 'status' => 'SKIP', 'detail' => $reason];
    echo '  [SKIP] ' . $name . ' - ' . $reason . PHP_EOL;
}

/**
 * Erfasst eine Messgroesse.
 *
 * @doc-function tests.lib.harness.th_metric
 * @doc-purpose Sammelt eine quantitative Messgroesse fuer den Bericht.
 * @param string $name Bezeichner.
 * @param mixed $value Wert.
 * @param string $unit Einheit (ms|s|req/s|%|MB|...).
 * @return void
 */
function th_metric(string $name, mixed $value, string $unit = ''): void
{
    $GLOBALS['th_state']['metrics'][] = ['name' => $name, 'value' => $value, 'unit' => $unit];
}

/**
 * Erfasst ein Finding (Schwachstelle/Empfehlung).
 *
 * @doc-function tests.lib.harness.th_finding
 * @doc-purpose Dokumentiert eine Erkenntnis mit Schweregrad, ID und Empfehlung.
 * @param string $severity kritisch|hoch|mittel|niedrig|info.
 * @param string $prefix ID-Praefix (z.B. SEC, A, PERF).
 * @param string $title Kurztitel.
 * @param string $detail Detailtext.
 * @param string $recommendation Handlungsempfehlung.
 * @param string $owner Eigentuemer der Umsetzung (check_deck|lane_counter).
 * @return void
 */
function th_finding(string $severity, string $prefix, string $title, string $detail, string $recommendation = '', string $owner = 'check_deck'): void
{
    $findings = $GLOBALS['th_state']['findings'];
    $findings[] = [
        'id'             => strtoupper($prefix) . '-' . (count($findings) + 1),
        'severity'       => $severity,
        'title'          => $title,
        'detail'         => $detail,
        'recommendation' => $recommendation,
        'owner'          => $owner,
    ];
    $GLOBALS['th_state']['findings'] = $findings;
}

/**
 * Erfasst eine freie Notiz.
 *
 * @doc-function tests.lib.harness.th_note
 * @doc-purpose Haelt eine Beobachtung ohne Testcharakter fest.
 * @param string $message Text.
 * @return void
 */
function th_note(string $message): void
{
    $GLOBALS['th_state']['notes'][] = $message;
    echo '  [INFO] ' . $message . PHP_EOL;
}

/**
 * Setzt die Resilienzbewertung der Suite (Ampel).
 *
 * @doc-function tests.lib.harness.th_resilience
 * @doc-purpose Bewertet die Resilienz der Suite auf einer 0-4-Skala (rot/gelb/gruen).
 * @param int $score 0..4.
 * @param string $label Begruendung/Bezeichnung.
 * @return void
 */
function th_resilience(int $score, string $label = ''): void
{
    $score = max(0, min(4, $score));
    $ampel = ['rot', 'rot', 'gelb', 'gruen', 'gruen'][$score];
    $GLOBALS['th_state']['resilience'] = ['score' => $score, 'ampel' => $ampel, 'label' => $label];
}

/**
 * Vergibt ein Finding und bricht die Suite als SKIP ab (fehlende Voraussetzung).
 *
 * @doc-function tests.lib.harness.th_bail_setup
 * @doc-purpose Beendet die Suite mit SETUP-Exit-Code bei fehlender Konfiguration.
 * @param string $message Grund.
 * @return never
 */
function th_bail_setup(string $message): never
{
    fwrite(STDERR, 'SETUP-Fehler: ' . $message . PHP_EOL);
    th_finish();
    exit(TH_EXIT_SETUP);
}

/**
 * Schliesst die Suite ab: schreibt das JSON-Ergebnis und setzt den Exit-Code.
 *
 * @doc-function tests.lib.harness.th_finish
 * @doc-purpose Serialisiert Zustand, druckt die Zusammenfassung und setzt $GLOBALS['th_exit_code'].
 * @return void
 * @doc-note Idempotent: Mehrfachaufrufe schreiben die Ergebnisdatei nur einmal. Suiten beenden sich mit
 *           th_finish(); exit(th_exit_code());. Ein Shutdown-Netz schreibt das JSON auch bei Fatalfehlern.
 */
function th_finish(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $state = $GLOBALS['th_state'];
    $state['duration_s'] = round(microtime(true) - (float)$state['started_at'], 3);

    $counts = ['PASS' => 0, 'FAIL' => 0, 'SKIP' => 0];
    foreach ($state['checks'] as $c) {
        $counts[$c['status']] = ($counts[$c['status']] ?? 0) + 1;
    }
    $state['summary'] = $counts;

    $resultFile = (string)th_cfg('TH_RESULT_FILE', TH_TESTS_ROOT . '/_results/' . th_slug((string)($state['meta']['suite'] ?? 'suite')) . '.json');
    $dir = dirname($resultFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($resultFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    echo PHP_EOL . '--- ' . ($state['meta']['suite'] ?? '') . ': PASS=' . $counts['PASS']
        . ' FAIL=' . $counts['FAIL'] . ' SKIP=' . $counts['SKIP']
        . ' Dauer=' . $state['duration_s'] . 's ---' . PHP_EOL;

    $GLOBALS['th_exit_code'] = $counts['FAIL'] > 0
        ? TH_EXIT_FAIL
        : (($counts['PASS'] === 0 && $counts['SKIP'] > 0) ? TH_EXIT_SKIP : TH_EXIT_OK);
}

/**
 * Wandelt einen String in einen dateisystemsicheren Slug.
 *
 * @doc-function tests.lib.harness.th_slug
 * @doc-purpose Normalisiert Suite-Namen fuer Dateinamen.
 * @param string $value Eingabe.
 * @return string Slug.
 */
function th_slug(string $value): string
{
    $value = str_replace(['\\', '/', ':'], '_', $value);
    return preg_replace('/[^A-Za-z0-9_\-.]/', '', $value) ?: 'suite';
}

/**
 * Ermittelt den finalen Exit-Code (nach th_finish ueber den Shutdown-Handler gesetzt).
 *
 * @doc-function tests.lib.harness.th_exit_code
 * @doc-purpose Liefert den von th_finish gesetzten Exit-Code.
 * @return int Exit-Code.
 */
function th_exit_code(): int
{
    return (int)($GLOBALS['th_exit_code'] ?? TH_EXIT_OK);
}

// @doc-note Sicherheitsnetz: Schreibt das JSON-Ergebnis auch dann, wenn die Suite durch einen Fatalfehler
//           endet. Der Exit-Code wird bewusst NICHT hier gesetzt, damit explizite exit()-Aufrufe der Suiten
//           (z.B. SKIP/SETUP) erhalten bleiben.
register_shutdown_function(static function (): void {
    if (!isset($GLOBALS['th_state']['meta']['suite'])) {
        return;
    }
    th_finish();
});
