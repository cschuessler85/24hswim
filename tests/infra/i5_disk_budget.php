<?php
/**
 * @doc-file
 * @doc-id tests.infra.i5_disk_budget
 * @doc-kind test-suite
 * @doc-purpose Ueberwacht das Speicher-Budget: freier/belegter Platz des lokalen Test-Verzeichnisses,
 *             RAM-Auslastung sowie die Gesamtgroesse der Zieldatenbank und ihre Top-5-Tabellen
 *             (information_schema). Ab hoher Disk-Auslastung wird ein hohes Finding erzeugt.
 * @doc-entry CLI: php tests/infra/i5_disk_budget.php
 * @doc-input TH_TESTS_ROOT (lokaler Pfad) sowie optional TH_DB_* (Zieldatenbank); Deckelungen via TH_CFG.
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel;
 *             Exit-Code 0=OK, 1=FAIL, 3=SKIP (nur wenn keine der Messungen moeglich ist).
 * @doc-side-effects Nur lesende Messungen (Dateisystem, information_schema); keine Aenderungen.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('infra/i5_disk_budget', 'Disk-, RAM- und DB-Groessenbudget');

$fails = 0;
$root = TH_TESTS_ROOT;

// --- 1) Lokales Dateisystem -------------------------------------------------
$free = th_disk_free_mb($root);
$used = th_disk_used_percent($root);
th_metric('test_dir', $root, '');
th_metric('disk_free_mb', $free ?? 0.0, 'MB');
th_metric('disk_used_percent', $used ?? 0.0, '%');

$maxUsed = (float)th_cfg('TH_ABORT_DISK_PERCENT', 90);
if ($used === null) {
    th_skip('Disk-Auslastung < ' . $maxUsed . '%', 'Dateisystem-Auslastung nicht ermittelbar.');
} elseif (!th_check(
    'Disk-Auslastung < ' . $maxUsed . '%',
    $used < $maxUsed,
    $used . '% belegt',
    'hoch',
    'Aelteste Logs/Backups rotieren und Speicher freigeben.'
)) {
    $fails++;
}

$minFree = (float)th_cfg('TH_MIN_FREE_DISK_MB', 500);
if ($free === null) {
    th_skip('Freier Speicher >= ' . $minFree . ' MB', 'Freier Speicher nicht ermittelbar.');
} elseif (!th_check(
    'Freier Speicher >= ' . $minFree . ' MB',
    $free >= $minFree,
    $free . ' MB frei',
    'mittel',
    'Speicherplatz auf dem VPS freigeben (Logs/Backups rotieren).'
)) {
    $fails++;
}

// --- 2) RAM-Auslastung ------------------------------------------------------
$ram = th_ram_percent();
if ($ram === null) {
    th_skip('RAM-Auslastung < 85%', 'RAM-Kennzahl nicht ermittelbar (nicht Linux, /proc fehlt).');
} else {
    $ramMax = (float)th_cfg('TH_ABORT_RAM_PERCENT', 85);
    th_metric('ram_percent', $ram, '%');
    if (!th_check(
        'RAM-Auslastung < ' . $ramMax . '%',
        $ram < $ramMax,
        $ram . '% belegt',
        'mittel',
        'Speicherhungrige Prozesse pruefen und PHP-FPM-Pool begrenzen.'
    )) {
        $fails++;
    }
}

// --- 3) DB-Gesamtgroesse und Top-5-Tabellen ---------------------------------
$pdo = th_db();
if ($pdo === null) {
    th_skip('DB-Gesamtgroesse < Budget', 'Keine Testdatenbank konfiguriert oder erreichbar.');
} else {
    $totalBytes = (float)th_db_scalar(
        $pdo,
        'SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
    );
    $totalMb = round($totalBytes / 1048576.0, 2);
    th_metric('db_total_mb', $totalMb, 'MB');

    $budget = (float)th_cfg('TH_DB_BUDGET_MB', 2000);
    if (!th_check(
        'DB-Gesamtgroesse < ' . $budget . ' MB',
        $totalMb < $budget,
        $totalMb . ' MB',
        'mittel',
        'Gross gewachsene Tabellen archivieren bzw. optimieren.'
    )) {
        $fails++;
    }

    $top = th_db_rows(
        $pdo,
        'SELECT TABLE_NAME AS t, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 2) AS mb '
        . 'FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() '
        . 'ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC LIMIT 5'
    );
    foreach ($top as $i => $row) {
        th_metric('db_top' . ($i + 1) . '_' . (string)($row['t'] ?? '') . '_mb', (float)($row['mb'] ?? 0), 'MB');
    }
}

$score = match (true) {
    $fails === 0 => 4,
    $fails <= 1  => 3,
    $fails <= 2  => 2,
    default      => 1,
};
th_resilience($score, 'Budget: ' . ($fails === 0 ? 'im Rahmen' : $fails . ' Ueberschreitung(en)'));

th_finish();
exit(th_exit_code());
