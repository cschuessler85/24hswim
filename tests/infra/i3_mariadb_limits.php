<?php
/**
 * @doc-file
 * @doc-id tests.infra.i3_mariadb_limits
 * @doc-kind test-suite
 * @doc-purpose Prueft zentrale MariaDB-Servervariablen (max_connections, innodb_buffer_pool_size,
 *             wait_timeout, max_allowed_packet) auf Plausibilitaet fuer einen 1-GB-VPS und kontrolliert,
 *             dass alle Tabellen der Zieldatenbank die InnoDB-Engine nutzen.
 * @doc-entry CLI: php tests/infra/i3_mariadb_limits.php
 * @doc-input TH_DB_HOST/TH_DB_NAME/TH_DB_USER/TH_DB_PASS (Testdatenbank).
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel;
 *             Exit-Code 0=OK, 1=FAIL, 3=SKIP (keine DB erreichbar).
 * @doc-side-effects Nur lesende Abfragen (SHOW VARIABLES, information_schema); keine Aenderungen.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('infra/i3_mariadb_limits', 'MariaDB-Serverlimits und Engine-Konsistenz');

$pdo = th_db_required();
$fails = 0;

// --- 1) Servervariablen auslesen --------------------------------------------
$vars = [];
foreach (th_db_rows($pdo, 'SHOW VARIABLES') as $row) {
    $vals = array_values($row);
    if (count($vals) >= 2) {
        $vars[(string)$vals[0]] = (string)$vals[1];
    }
}

$version = (string)($vars['version'] ?? '');
th_metric('mariadb_version', $version, '');

// --- 2) max_connections ------------------------------------------------------
$maxConn = (int)($vars['max_connections'] ?? 0);
th_metric('max_connections', $maxConn, 'verbindungen');
if (!th_check(
    'max_connections >= 50',
    $maxConn >= 50,
    'max_connections=' . $maxConn,
    'mittel',
    'max_connections fuer Eventlast auf mindestens 50 anheben.'
)) {
    $fails++;
}

// --- 3) innodb_buffer_pool_size (sinnvoll fuer 1 GB RAM) ---------------------
$bpsBytes = (int)($vars['innodb_buffer_pool_size'] ?? 0);
$bpsMb = (int)round($bpsBytes / 1048576);
th_metric('innodb_buffer_pool_size_mb', $bpsMb, 'MB');
if (!th_check(
    'innodb_buffer_pool_size plausibel (64-512 MB)',
    $bpsMb >= 64 && $bpsMb <= 512,
    'innodb_buffer_pool_size=' . $bpsMb . ' MB',
    'mittel',
    'Buffer Pool an 1-GB-VPS anpassen (empfohlen 128-384 MB).'
)) {
    $fails++;
}

// --- 4) wait_timeout ---------------------------------------------------------
$waitTimeout = (int)($vars['wait_timeout'] ?? 0);
th_metric('wait_timeout_s', $waitTimeout, 's');
$waitMax = (int)th_cfg('TH_DB_WAIT_TIMEOUT_MAX', 600);
if (!th_check(
    'wait_timeout <= ' . $waitMax . ' s',
    $waitTimeout > 0 && $waitTimeout <= $waitMax,
    'wait_timeout=' . $waitTimeout . ' s',
    'niedrig',
    'wait_timeout senken, damit idle Verbindungen auf dem kleinen VPS Ressourcen freigeben.'
)) {
    $fails++;
}

// --- 5) max_allowed_packet ---------------------------------------------------
$packet = (int)($vars['max_allowed_packet'] ?? 0);
th_metric('max_allowed_packet_bytes', $packet, 'bytes');
if (!th_check(
    'max_allowed_packet >= 1 MB',
    $packet >= 1048576,
    'max_allowed_packet=' . $packet . ' bytes',
    'niedrig',
    'max_allowed_packet mindestens auf 1 MB setzen.'
)) {
    $fails++;
}

// --- 6) Engine-Konsistenz (InnoDB) ------------------------------------------
$engines = th_db_rows(
    $pdo,
    "SELECT ENGINE AS eng, COUNT(*) AS cnt FROM information_schema.TABLES "
    . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' GROUP BY ENGINE"
);
$total = 0;
$nonInno = 0;
foreach ($engines as $row) {
    $cnt = (int)($row['cnt'] ?? 0);
    $total += $cnt;
    if (strcasecmp((string)($row['eng'] ?? ''), 'InnoDB') !== 0) {
        $nonInno += $cnt;
    }
}
th_metric('tabellen_gesamt', $total, 'tabellen');
if (!th_check(
    'Alle Tabellen nutzen InnoDB',
    $nonInno === 0,
    $nonInno . ' von ' . $total . ' Tabellen nicht-InnoDB',
    'mittel',
    'MyISAM/Aria-Tabellen auf InnoDB (Transaktionen, FK) migrieren.'
)) {
    $fails++;
}

$score = match (true) {
    $fails === 0 => 4,
    $fails <= 2  => 3,
    default      => 1,
};
th_resilience($score, 'DB-Limits: ' . ($fails === 0 ? 'plausibel' : $fails . ' Abweichung(en)'));

th_finish();
exit(th_exit_code());
