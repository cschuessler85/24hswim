<?php
/**
 * @doc-file
 * @doc-id tests.reset_test_data
 * @doc-kind test-tool
 * @doc-purpose Reset-/Teardown-Werkzeug der Testsuite: leert die Testdatenbank kontrolliert, spielt
 *             Testdaten (Seed) ein oder verifiziert den Rollback-Zustand. Schuetzt Produktivsysteme.
 * @doc-entry CLI: php tests/reset_test_data.php --mode=truncate|seed|verify
 * @doc-input tests/.env.test bzw. Umgebungsvariablen; Guardrail erlaubt nur Test-/Staging-DBs.
 * @doc-output Konsolenbericht; Exit 0 = OK, 2 = Setup/Guard-Fehler.
 * @doc-side-effects Loescht und erzeugt Daten ausschliesslich in der (guarded) Testdatenbank.
 * @doc-note Der Seed laeuft ueber das bestehende live_app/seed_test_data.php weiter, damit die Datenlogik
 *           nicht dupliziert wird.
 */
declare(strict_types=1);

require_once __DIR__ . '/lib/harness.php';

// Guardrails auch fuer dieses Werkzeug erzwingen.
th_guard_environment();

/**
 * Liest den --mode-Parameter.
 *
 * @doc-function tests.reset_test_data.th_reset_mode
 * @doc-purpose Ermittelt den gewuenschten Modus (Default: verify).
 * @return string Modus.
 */
function th_reset_mode(array $argv): string
{
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--mode=')) {
            return substr($arg, 7);
        }
    }
    return 'verify';
}

/**
 * Leert eine Liste von Tabellen, sofern sie existieren.
 *
 * @doc-function tests.reset_test_data.th_truncate_tables
 * @doc-purpose Entfernt alle Zeilen der genannten Tabellen rollback-sicher (FK-Checks aus).
 * @param PDO $pdo Verbindung.
 * @param array<int,string> $tables Tabellennamen.
 * @return array<int,string> Tatsaechlich geleerte Tabellen.
 */
function th_truncate_tables(PDO $pdo, array $tables): array
{
    $done = [];
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $t) {
        try {
            $exists = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]);
            if ($exists > 0) {
                $pdo->exec('TRUNCATE TABLE `' . str_replace('`', '', $t) . '`');
                $done[] = $t;
            }
        } catch (Throwable $e) {
            fwrite(STDERR, 'WARN: Tabelle ' . $t . ' konnte nicht geleert werden: ' . $e->getMessage() . PHP_EOL);
        }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    return $done;
}

/**
 * Verifiziert den Zustand nach einem Reset/Seed.
 *
 * @doc-function tests.reset_test_data.th_verify
 * @doc-purpose Prueft Kernzahlen und Referenzintegritaet der Testdatenbank.
 * @param PDO $pdo Verbindung.
 * @return int Anzahl gefundener Inkonsistenzen.
 */
function th_verify(PDO $pdo): int
{
    $checks = [
        'teilnehmer.gesamt' => 'SELECT COUNT(*) FROM teilnehmer',
        'startnummern.vergeben_ohne_teilnehmer' => "SELECT COUNT(*) FROM startnummern WHERE status = 'vergeben' AND teilnehmer_id IS NULL",
        'teilnehmer.mit_nummer_ohne_eintrag' => "SELECT COUNT(*) FROM teilnehmer t WHERE t.startnummer IS NOT NULL AND NOT EXISTS (SELECT 1 FROM startnummern s WHERE s.nummer = t.startnummer AND s.teilnehmer_id = t.id)",
    ];
    $problems = 0;
    foreach ($checks as $label => $sql) {
        try {
            $val = (int)th_db_scalar($pdo, $sql);
        } catch (Throwable $e) {
            echo '  [WARN] ' . $label . ': ' . $e->getMessage() . PHP_EOL;
            continue;
        }
        if ($label !== 'teilnehmer.gesamt' && $val > 0) {
            $problems++;
            echo '  [FAIL] ' . $label . ' = ' . $val . PHP_EOL;
        } else {
            echo '  [ OK ] ' . $label . ' = ' . $val . PHP_EOL;
        }
    }
    return $problems;
}

$mode = th_reset_mode($argv ?? []);
if (!in_array($mode, ['truncate', 'seed', 'verify'], true)) {
    fwrite(STDERR, 'Unbekannter Modus: ' . $mode . ' (erlaubt: truncate|seed|verify)' . PHP_EOL);
    exit(TH_EXIT_SETUP);
}

$pdo = th_db();
if ($pdo === null) {
    fwrite(STDERR, 'Keine Testdatenbank konfiguriert/erreichbar (TH_DB_*).' . PHP_EOL);
    exit(TH_EXIT_SETUP);
}

// Prueft, ob die DB einen Test-/Staging-Hinweis traegt (Defense in depth).
$dbName = (string)th_db_scalar($pdo, 'SELECT DATABASE()');
echo 'Testdatenbank: ' . $dbName . ' | Modus: ' . $mode . PHP_EOL;
if (th_cfg('TH_ALLOW_PRODUCTION', '0') !== '1' && !th_host_looks_like_test($dbName)) {
    fwrite(STDERR, 'ABBRUCH: Datenbank "' . $dbName . '" traegt keinen Test-/Staging-Hinweis.' . PHP_EOL);
    exit(TH_EXIT_SETUP);
}

$cdTables = ['bahn_ereignisse', 'lc_bindung', 'startnummern', 'teilnehmer', 'lane_timeframes', 'teams', 'access_tokens', 'webauthn_credentials', 'audit_log', 'users'];
$lcTables = ['actions', 'schwimmer', 'clients', 'benutzer'];

if ($mode === 'truncate' || $mode === 'seed') {
    echo 'Leere Check-Deck-Tabellen...' . PHP_EOL;
    $a = th_truncate_tables($pdo, $cdTables);
    echo 'Leere LaneCounter-Tabellen...' . PHP_EOL;
    $b = th_truncate_tables($pdo, $lcTables);
    echo 'Geleert: ' . count($a) . ' Check-Deck-Tabellen, ' . count($b) . ' LaneCounter-Tabellen.' . PHP_EOL;

    if ($mode === 'seed') {
        $seed = dirname(__DIR__) . '/live_app/seed_test_data.php';
        if (!is_file($seed)) {
            fwrite(STDERR, 'Seed-Skript nicht gefunden: ' . $seed . PHP_EOL);
            exit(TH_EXIT_SETUP);
        }
        echo 'Fuehre Seed aus: ' . $seed . ' --truncate' . PHP_EOL;
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($seed) . ' --truncate';
        passthru($cmd, $code);
        if ($code !== 0) {
            fwrite(STDERR, 'Seed fehlgeschlagen (Exit ' . $code . ').' . PHP_EOL);
            exit(TH_EXIT_SETUP);
        }
    }
}

echo PHP_EOL . 'Verifikation:' . PHP_EOL;
$problems = th_verify($pdo);
echo PHP_EOL . ($problems === 0 ? 'Ergebnis: OK' : 'Ergebnis: ' . $problems . ' Inkonsistenz(en)') . PHP_EOL;

th_finish();
exit($problems === 0 ? TH_EXIT_OK : TH_EXIT_FAIL);
