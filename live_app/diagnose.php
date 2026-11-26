<?php
/**
 * @doc-file
 * @doc-id live_app.diagnose
 * @doc-kind cli-script
 * @doc-purpose Prueft Betrieb, Konfiguration und LaneCounter-Bruecke der Anwendung und meldet den Status pro Punkt.
 * @doc-entry CLI-Aufruf: php live_app/diagnose.php (HTTP wird mit 404 abgewiesen).
 * @doc-input Datenbankverbindung, Konfigurationsdatei und Storage-Verzeichnis.
 * @doc-output Statuszeilen auf STDOUT/STDERR und Exit-Code.
 * @doc-side-effects Liest nur Systemzustand; veraendert keine Daten.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo 'Not Found';
    exit;
}

require_once __DIR__ . '/includes/db_connect.php';

$checks = [];

try {
    $checks[] = ['name' => 'PDO-Verbindung', 'status' => 'ok', 'details' => 'Datenbankverbindung hergestellt'];
    $checks[] = [
        'name' => 'Tabellenanzahl',
        'status' => 'ok',
        'details' => 'Gefundene Tabellen: ' . (string)$pdo->query('SHOW TABLES')->rowCount(),
    ];
    $checks[] = [
        'name' => 'Backup-Ordner',
        'status' => is_dir(APP_ROOT . '/storage/backups') ? 'ok' : 'warn',
        'details' => APP_ROOT . '/storage/backups',
    ];
    $checks[] = [
        'name' => 'Konfiguration',
        'status' => is_readable(APP_ROOT . '/config/.env') ? 'ok' : 'fail',
        'details' => APP_ROOT . '/config/.env',
    ];
} catch (Throwable $e) {
    fwrite(STDERR, "Diagnose fehlgeschlagen: " . $e->getMessage() . "\n");
    exit(1);
}

// @doc-note LaneCounter-Bruecke pruefen: Ist die Uebernahme der Startnummern aktiv und gibt es
//           schwimmer-Zeilen mit gezaehlten Bahnen ohne zugehoerigen bezahlten Teilnehmer? Solche
//           verwaisten Zeilen wuerden die Bahn-Statistik verfaelschen.
try {
    require_once APP_ROOT . '/includes/lc_bridge.php';

    if (!lc_bridge_configured()) {
        $checks[] = ['name' => 'LC-Bruecke', 'status' => 'warn', 'details' => 'LC_DB_USER/LC_DB_PASS nicht gesetzt - Bruecke bleibt inaktiv'];
    } else {
        $bridgePdo = lc_bridge_connect();
        if (!lc_bridge_table_exists($bridgePdo, 'teilnehmer')) {
            $checks[] = ['name' => 'LC-Bruecke', 'status' => 'fail', 'details' => 'Tabelle teilnehmer fehlt'];
        } elseif (!lc_bridge_table_exists($bridgePdo, 'schwimmer')) {
            $checks[] = ['name' => 'LC-Bruecke', 'status' => 'fail', 'details' => 'Tabelle schwimmer fehlt - LaneCounter-Webroot einmal aufrufen'];
        } elseif (!lc_bridge_table_exists($bridgePdo, 'lc_bindung')) {
            $checks[] = ['name' => 'LC-Bruecke', 'status' => 'fail', 'details' => 'Tabelle lc_bindung fehlt - Migration ausfuehren (php live_app/scripts/migrate.php --force)'];
        } else {
            $candidates = (int)$bridgePdo->query(
                'SELECT COUNT(*) FROM teilnehmer WHERE bezahlt = 1 AND startnummer IS NOT NULL AND startnummer > 0'
            )->fetchColumn();
            $checks[] = [
                'name' => 'LC-Bruecke',
                'status' => 'ok',
                'details' => sprintf('aktiv, %d uebernehmbare Teilnehmer', $candidates),
            ];

            $orphans = $bridgePdo->query(
                'SELECT s.nummer, s.bahnanzahl
                   FROM schwimmer s
                   LEFT JOIN teilnehmer t ON t.startnummer = s.nummer AND t.bezahlt = 1
                  WHERE s.bahnanzahl > 0 AND t.id IS NULL
                  ORDER BY s.nummer'
            )->fetchAll();
            if ($orphans) {
                $liste = implode(', ', array_map(
                    static fn(array $r): string => sprintf('%d (%d Bahnen)', (int)$r['nummer'], (int)$r['bahnanzahl']),
                    $orphans
                ));
                $checks[] = [
                    'name' => 'Verwaiste Schwimmer-Zeilen',
                    'status' => 'warn',
                    'details' => count($orphans) . ' Nummern mit Bahnen ohne bezahlten Teilnehmer: ' . $liste,
                ];
            } else {
                $checks[] = ['name' => 'Verwaiste Schwimmer-Zeilen', 'status' => 'ok', 'details' => 'keine'];
            }
        }
    }

    $checks[] = [
        'name' => 'Bruecken-Marker (storage/)',
        'status' => is_writable(APP_ROOT . '/storage') ? 'ok' : 'fail',
        'details' => APP_ROOT . '/storage',
    ];
} catch (Throwable $e) {
    $checks[] = ['name' => 'LC-Bruecke', 'status' => 'fail', 'details' => $e->getMessage()];
}

foreach ($checks as $check) {
    fwrite(STDOUT, sprintf("[%s] %s - %s\n", strtoupper((string)$check['status']), (string)$check['name'], (string)$check['details']));
}
