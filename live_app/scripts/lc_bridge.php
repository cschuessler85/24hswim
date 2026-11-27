<?php
/**
 * @doc-file
 * @doc-id live_app.scripts.lc_bridge
 * @doc-kind cli-script
 * @doc-purpose Fuehrt die Uebernahme bezahlter Teilnehmer mit Startnummer aus teilnehmer in die
 *             LaneCounter-Tabelle schwimmer einmalig explizit aus.
 * @doc-entry CLI-Aufruf: php scripts/lc_bridge.php
 * @doc-input Gemeinsame MySQL-Datenbank; die Bruecke verbindet sich mit eigenem DB-Benutzer ueber
 *            LC_DB_USER/LC_DB_PASS (auf dem VPS cd_bridge).
 * @doc-output Statuszeile mit Kandidatenzahl und geschriebenen Zeilen.
 * @doc-side-effects Legt fehlende schwimmer-Zeilen an und aktualisiert Stammdaten bestehender Zeilen;
 *                  die Live-Felder bahnanzahl, strecke, auf_bahn und aktiv bleiben unangetastet.
 * @doc-note Idempotent: schwimmer.nummer ist Primaerschluessel, daher erzeugt der mehrfache Aufruf keine Duplikate.
 * @doc-note Fuer Umgebungen ohne Cron uebernimmt db_connect.php denselben Lauf gedrosselt im Web-Requestzyklus.
 * @doc-note Setzt APP_MIGRATION_AUTORUN_DISABLED, damit der CLI-Lauf keine Schema-Migration ausloest.
 */
declare(strict_types=1);

define('APP_MIGRATION_AUTORUN_DISABLED', true);
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/lc_bridge.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'Nur per CLI aufrufbar.';
    exit;
}

try {
    $result = lc_bridge_sync(lc_bridge_connect(), $pdo);
} catch (Throwable $e) {
    fwrite(STDERR, '[lc_bridge] Fehler: ' . $e->getMessage() . "\n");
    exit(1);
}

echo sprintf(
    "[lc_bridge] OK: %d Kandidaten, %d angelegt, %d aktualisiert, %d uebernommen, %d zurueckgesetzt, %d entfernt, %d Bahnenstand uebertragen, %d Bahn-Ereignisse gespiegelt (%s)\n",
    $result['candidates'],
    $result['inserted'],
    $result['updated'],
    $result['adopted'],
    $result['reset'],
    $result['removed'],
    $result['carried'],
    (int)($result['events'] ?? 0),
    date('c')
);
exit(0);
