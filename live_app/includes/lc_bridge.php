<?php
/**
 * @doc-file
 * @doc-id live_app.includes.lc_bridge
 * @doc-kind library
 * @doc-purpose Uebernimmt bezahlte Teilnehmer mit vergebener Startnummer aus der CheckDeck-Tabelle
 *             teilnehmer in die LaneCounter-Tabelle schwimmer derselben Datenbank und kapselt den
 *             gedrosselten Hintergrundlauf fuer Umgebungen ohne Cron.
 * @doc-entry Wird von scripts/lc_bridge.php (CLI) und vom Bootstrap includes/db_connect.php genutzt.
 * @doc-input Gemeinsame MySQL-Datenbank; die Bruecke verbindet sich mit eigenem DB-Benutzer ueber
 *            LC_DB_USER/LC_DB_PASS (auf dem VPS cd_bridge).
 * @doc-output Statistikarray mit Kandidaten- und Aenderungszahl.
 * @doc-side-effects Haelt die LaneCounter-Tabelle schwimmer mit den bezahlten Teilnehmern synchron, pflegt
 *                  die Bindungstabelle lc_bindung (Nummer <-> Teilnehmer) und uebertraegt beim Freigeben einer
 *                  Nummer deren Bahnenstand in teilnehmer.geschwommene_bahnen.
 * @doc-note Bindungsverfahren: Wechselt der Teilnehmer einer Nummer, werden die Live-Felder der betroffenen
 *           schwimmer-Zeile zurueckgesetzt, damit die Bahnen des Vorgaengers nie uebernommen werden.
 *           Faellt eine Nummer aus dem Soll (Freigabe oder Zahlung entzogen), wird die Zeile entfernt.
 *           Eine vorhandene schwimmer-Zeile ohne Bindungsnachweis (etwa vom Zaehler angelegt) wird
 *           uebernommen und behaelt ihre Live-Felder.
 * @doc-note Bahnen-Uebertrag: Beim Entfernen einer Nummer geht ihr bisheriger bahnanzahl-Stand an
 *           teilnehmer.geschwommene_bahnen; bindet sich dieselbe Person an eine neue Nummer, startet diese
 *           mit dem uebertragenen Stand. Der Rueckschreib laeuft ueber die CheckDeck-Verbindung (writebackPdo)
 *           und gated das Entfernen/Neubinden: gelingt er nicht, bleibt die Nummer gebunden und wird im
 *           naechsten Lauf erneut versucht, damit kein Bahnenstand verloren geht.
 * @doc-note Zeitfenster-Bahnen (Urkundengrundlage): LaneCounter protokolliert jede Bahn mit Zeitstempel in
 *           actions. Die Bruecke spiegelt diese ADD-Ereignisse dauerhaft und personenbezogen nach
 *           bahn_ereignisse. Die Zuordnung zu den Zeitfenstern (lane_timeframes) berechnet CheckDeck beim
 *           Anzeigen, die Zeitstempel werden dafuer von UTC in die Serverlokalzeit umgerechnet.
 * @doc-note Spiegel-Reihenfolge: Ereignisse werden immer VOR dem Bindungsabgleich uebertragen, damit die
 *           Bahnen einer Nummer noch ihrem bisherigen Inhaber zugeordnet werden, bevor die Nummer entfaellt
 *           oder an einen anderen Teilnehmer wechselt. Das Wasserzeichen lc_bindung.letzte_action_id
 *           verhindert, dass ein neuer Inhaber die Bahnen des Vorgaengers erbt.
 * @doc-note Zugangsdaten: Die Bruecke liest ihre Verbindung aus LC_DB_USER/LC_DB_PASS. Auf dem VPS
 *           nutzt sie den eigenen, minimal berechtigten DB-Benutzer cd_bridge; Check Deck verbindet sich
 *           ueber DB_USER/DB_PASS (cd_app). Beide teilen dieselbe Datenbank, jedoch mit getrennten Rechten
 *           (siehe deploy/vps/setup_db_users.sql).
 * @doc-note Ohne gesetzte LC_DB_USER/LC_DB_PASS ist die Bruecke inaktiv.
 * @doc-note Der gedrosselte Lauf haelt Fehler bewusst zurueck und protokolliert sie, damit der
 *           normale Seitenaufruf nicht beeintraechtigt wird.
 */
declare(strict_types=1);

if (!defined('LC_BRIDGE_INTERVAL_S')) {
    define('LC_BRIDGE_INTERVAL_S', 60);
}

if (!defined('LC_BRIDGE_TZ')) {
    define('LC_BRIDGE_TZ', 'Europe/Berlin');
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_env
 * @doc-purpose Liest einen Konfigurationswert aus der Umgebung oder aus $_ENV.
 * @doc-param string $key Schluesselname.
 * @doc-return string|null Wert oder null, wenn nicht gesetzt bzw. leer.
 *
 * @param string $key Schluesselname.
 * @return string|null Wert oder null, wenn nicht gesetzt bzw. leer.
 */
function lc_bridge_env(string $key): ?string
{
    $v = getenv($key);
    if ($v !== false && $v !== '') {
        return $v;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string)$_ENV[$key];
    }
    return null;
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_configured
 * @doc-purpose Prueft, ob alle fuer die Bruecke noetigen Zugangsdaten gesetzt sind.
 * @doc-return bool true, wenn die Bruecke konfiguriert und damit aktiv ist.
 *
 * @return bool true, wenn die Bruecke konfiguriert und damit aktiv ist.
 */
function lc_bridge_configured(): bool
{
    return lc_bridge_env('DB_HOST') !== null
        && lc_bridge_env('DB_NAME') !== null
        && lc_bridge_env('LC_DB_USER') !== null
        && lc_bridge_env('LC_DB_PASS') !== null;
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_connect
 * @doc-purpose Baut eine PDO-Verbindung mit den LaneCounter-Zugangsdaten auf.
 * @doc-return PDO Verbindung zur gemeinsamen Datenbank.
 * @doc-throws RuntimeException Wenn die Zugangsdaten unvollstaendig sind.
 *
 * @return PDO Verbindung zur gemeinsamen Datenbank.
 */
function lc_bridge_connect(): PDO
{
    if (!lc_bridge_configured()) {
        throw new RuntimeException('LC-Bruecke ist nicht konfiguriert (DB_HOST/DB_NAME/LC_DB_USER/LC_DB_PASS).');
    }

    $dsn = 'mysql:host=' . (string)lc_bridge_env('DB_HOST')
        . ';dbname=' . (string)lc_bridge_env('DB_NAME')
        . ';charset=utf8mb4';

    return new PDO($dsn, (string)lc_bridge_env('LC_DB_USER'), (string)lc_bridge_env('LC_DB_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_table_exists
 * @doc-purpose Prueft, ob eine Tabelle in der verbundenen Datenbank existiert.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param string $table Tabellenname.
 * @doc-return bool true, wenn die Tabelle vorhanden ist.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param string $table Tabellenname.
 * @return bool true, wenn die Tabelle vorhanden ist.
 */
function lc_bridge_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $stmt->execute([$table]);
    return (bool)$stmt->fetchColumn();
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_column_exists
 * @doc-purpose Prueft, ob eine Spalte in der verbundenen Datenbank existiert.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param string $table Tabellenname.
 * @doc-param string $column Spaltenname.
 * @doc-return bool true, wenn die Spalte vorhanden ist.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param string $table Tabellenname.
 * @param string $column Spaltenname.
 * @return bool true, wenn die Spalte vorhanden ist.
 */
function lc_bridge_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
    $stmt->execute([$table, $column]);
    return (bool)$stmt->fetchColumn();
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_parse_add
 * @doc-purpose Zerlegt den parameter-Text einer LaneCounter-Action in Schwimmernummer und Bahnenzahl.
 * @doc-param string $parameter JSON-Text im Format [nummer, anzahl, bahnnr].
 * @doc-return array{nummer:int,bahnen:int}|null Nummer und vorzeichenbehaftete Bahnenzahl oder null bei ungueltigem Text.
 * @doc-note Die Bahnenzahl ist bewusst vorzeichenbehaftet, da LaneCounter auch Ruecknahmen (-1) protokolliert.
 *
 * @param string $parameter JSON-Text im Format [nummer, anzahl, bahnnr].
 * @return array{nummer:int,bahnen:int}|null
 */
function lc_bridge_parse_add(string $parameter): ?array
{
    $decoded = json_decode($parameter, true);
    if (!is_array($decoded) || !isset($decoded[0]) || !is_numeric($decoded[0])) {
        return null;
    }
    $nummer = (int)$decoded[0];
    if ($nummer <= 0) {
        return null;
    }
    $bahnen = (isset($decoded[1]) && is_numeric($decoded[1])) ? (int)$decoded[1] : 0;
    return ['nummer' => $nummer, 'bahnen' => $bahnen];
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_local_datetime
 * @doc-purpose Rechnet einen LaneCounter-Zeitstempel (UTC) in die lokale Ereigniszeit um.
 * @doc-param string $raw Zeitstempel aus actions.zeitstempel, ueblicherweise ISO-8601 mit Z.
 * @doc-return string|null Lokale Zeit als 'Y-m-d H:i:s' oder null bei unlesbarem Wert.
 * @doc-note LaneCounter sendet Zeitstempel per new Date().toISOString() in UTC. Die Zeitfenster in
 *           lane_timeframes sind dagegen lokale Uhrzeiten ohne Zeitzone, daher wird hier in LC_BRIDGE_TZ
 *           (Europe/Berlin) umgerechnet.
 *
 * @param string $raw Zeitstempel aus actions.zeitstempel.
 * @return string|null
 */
function lc_bridge_local_datetime(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/[Zz]$/', $raw) === 1) {
        $raw = substr($raw, 0, -1) . '+00:00';
    }
    try {
        $local = (new DateTimeImmutable($raw, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(LC_BRIDGE_TZ));
    } catch (Throwable $e) {
        return null;
    }
    return $local->format('Y-m-d H:i:s');
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_mirror_events
 * @doc-purpose Spiegelt neue LaneCounter-ADD-Ereignisse dauerhaft und personenbezogen nach bahn_ereignisse.
 * @doc-param PDO $readPdo Verbindung mit den LaneCounter-Zugangsdaten (liest actions, schreibt lc_bindung).
 * @doc-param PDO $writePdo CheckDeck-Verbindung (schreibt bahn_ereignisse).
 * @doc-param array<int,array{teilnehmer_id:int,watermark:int}> $bindings Gebundene Nummern samt Wasserzeichen.
 * @doc-param int $actionCeiling Hoechste bereits vorhandene Action-ID; begrenzt den Lesebereich der actions.
 * @doc-return int Anzahl neu gespiegelter Ereignisse.
 * @doc-note Es werden nur ADD-Aktionen mit id groesser als das jeweilige Wasserzeichen uebernommen. Die
 *           Eindeutigkeit von quelle_action_id verhindert Doppelaufnahmen, daher wird ein bereits gespiegeltes
 *           Ereignis nie einem neuen Inhaber zugeordnet.
 * @doc-note Das INSERT laeuft als INSERT ... ON DUPLICATE KEY UPDATE id = id; MySQL/MariaDB benoetigen dafuer
 *           auf bahn_ereignisse neben INSERT auch das UPDATE-Recht (siehe deploy/vps/setup_db_users.sql).
 * @doc-note Nach dem Spiegeln wird das Wasserzeichen jeder gebundenen Nummer nur bis zur hoechsten
 *           tatsaechlich erfolgreich gespiegelten Action-ID fortgeschrieben. Schlaegt ein Ereignis fehl
 *           (oder hat es einen unlesbaren Zeitstempel), bleibt das Wasserzeichen dieser Nummer stehen, damit
 *           der naechste Lauf das fehlgeschlagene Ereignis erneut verarbeitet und nichts verschluckt. Ohne
 *           Fehler wird weiterhin die Obergrenze gesetzt, damit nur der neue Zuwachs gelesen wird.
 *
 * @param PDO $readPdo Verbindung mit den LaneCounter-Zugangsdaten.
 * @param PDO $writePdo CheckDeck-Verbindung.
 * @param array<int,array{teilnehmer_id:int,watermark:int}> $bindings Gebundene Nummern samt Wasserzeichen.
 * @param int $actionCeiling Hoechste bereits vorhandene Action-ID.
 * @return int Anzahl neu gespiegelter Ereignisse.
 */
function lc_bridge_mirror_events(PDO $readPdo, PDO $writePdo, array $bindings, int $actionCeiling): int
{
    if ($bindings === [] || $actionCeiling <= 0) {
        return 0;
    }

    $floor = null;
    foreach ($bindings as $binding) {
        $watermark = (int)$binding['watermark'];
        if ($floor === null || $watermark < $floor) {
            $floor = $watermark;
        }
    }
    if ($floor === null || $floor >= $actionCeiling) {
        return 0;
    }

    $insEvent = $writePdo->prepare('INSERT INTO bahn_ereignisse (teilnehmer_id, nummer, zeitstempel, bahnen, quelle_action_id) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id');
    $updWatermark = $readPdo->prepare('UPDATE lc_bindung SET letzte_action_id = ? WHERE nummer = ?');

    // @doc-note Die actions werden in Chunks gelesen (kein Vollpuffer), damit der Speicherbedarf auf dem
    //           1-GB-VPS auch nach 24 Stunden Laufzeit begrenzt bleibt. Das Wasserzeichen jeder Nummer wird
    //           fortlaufend mitgefuehrt.
    $chunkSize = 500;
    $batch = $readPdo->prepare("SELECT id, zeitstempel, parameter FROM actions WHERE kommando = 'ADD' AND id > ? AND id <= ? ORDER BY id ASC LIMIT " . (int)$chunkSize);

    $watermarks = [];
    foreach ($bindings as $nummer => $binding) {
        $watermarks[$nummer] = (int)$binding['watermark'];
    }
    // Nummern, fuer die ein Ereignis fehlschlug: ihr Wasserzeichen bleibt stehen, alle weiteren Ereignisse
    // dieser Nummer werden uebersprungen (idempotenter Retry im naechsten Lauf).
    $blocked = [];

    $inserted = 0;
    $cursor = $floor;
    while ($cursor < $actionCeiling) {
        $batch->execute([$cursor, $actionCeiling]);
        $rows = $batch->fetchAll();
        if ($rows === []) {
            break;
        }
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $cursor = $id;
            $parsed = lc_bridge_parse_add((string)$row['parameter']);
            if ($parsed === null) {
                continue;
            }
            $nummer = $parsed['nummer'];
            // @doc-note Wasserzeichen nur bis zur hoechsten erfolgreich gespiegelten Action-ID vorruecken.
            //           Bei Fehler oder unlesbarem Zeitstempel bleibt das Wasserzeichen dieser Nummer stehen,
            //           damit der naechste Lauf das Ereignis erneut (idempotent ueber quelle_action_id) verarbeitet.
            if (!array_key_exists($nummer, $watermarks) || isset($blocked[$nummer]) || $id <= $watermarks[$nummer]) {
                continue;
            }
            $zeit = lc_bridge_local_datetime((string)$row['zeitstempel']);
            if ($zeit === null) {
                error_log('lc_bridge: Bahn-Ereignis ' . $id . ' hat einen unlesbaren Zeitstempel; Wasserzeichen fuer Nummer ' . $nummer . ' bleibt bei ' . $watermarks[$nummer] . '.');
                $blocked[$nummer] = true;
                continue;
            }
            try {
                $insEvent->execute([(int)$bindings[$nummer]['teilnehmer_id'], $nummer, $zeit, $parsed['bahnen'], $id]);
                $inserted++;
                $watermarks[$nummer] = $id;
            } catch (Throwable $e) {
                error_log('lc_bridge: Bahn-Ereignis ' . $id . ' konnte nicht gespiegelt werden; Wasserzeichen fuer Nummer ' . $nummer . ' bleibt bei ' . $watermarks[$nummer] . '. ' . $e->getMessage());
                $blocked[$nummer] = true;
            }
        }
    }

    foreach ($watermarks as $nummer => $newWatermark) {
        $updWatermark->execute([$newWatermark, $nummer]);
    }

    return $inserted;
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_sync
 * @doc-purpose Uebernimmt alle bezahlten Teilnehmer mit Startnummer in die schwimmer-Tabelle, pflegt die
 *             Bindungstabelle lc_bindung, spiegelt die Bahn-Ereignisse nach bahn_ereignisse und uebertraegt
 *             beim Freigeben den Bahnenstand in den Teilnehmer.
 * @doc-param PDO $pdo Verbindung mit den LaneCounter-Zugangsdaten (liest und schreibt schwimmer/lc_bindung,
 *                    liest actions).
 * @doc-param PDO|null $writebackPdo Optionale CheckDeck-Verbindung; nur ueber sie werden
 *                                   teilnehmer.geschwommene_bahnen und die gespiegelten Bahn-Ereignisse
 *                                   (bahn_ereignisse) geschrieben. Ohne sie laeuft nur der Bindungsabgleich.
 * @doc-return array{candidates:int,inserted:int,updated:int,adopted:int,reset:int,removed:int,carried:int,events:int,affected:int}
 *         Kandidatenzahl, angelegte, aktualisierte, uebernommene, zurueckgesetzte, entfernte, uebertragene
 *         Zeilen sowie die Zahl der neu gespiegelten Bahn-Ereignisse.
 * @doc-throws RuntimeException Wenn eine der beteiligten Tabellen fehlt.
 * @doc-note Soll ist die Menge (Startnummer -> Teilnehmer) aller bezahlten Teilnehmer mit Nummer. startnummer
 *           ist durch uniq_teilnehmer_startnummer eindeutig, daher gehoert jede Nummer hoechstens einem Teilnehmer.
 * @doc-note Bindungswechsel loest einen harten Reset der Live-Felder aus; ein Nummernwechsel nimmt dadurch
 *           nie die Bahnen des vorherigen Schwimmers mit.
 * @doc-note Uebertrag: Verlaesst eine Nummer das Soll (Freigabe, Zahlung entzogen, Wechsel), wird ihr
 *           bisheriger bahnanzahl-Stand in teilnehmer.geschwommene_bahnen geschrieben (ueberschrieben, nicht
 *           addiert). Bindet sich dieselbe Person spaeter an eine neue Nummer, startet deren Live-Zeile mit
 *           diesem Stand, damit die geschwommenen Bahnen ueber die Nummern hinweg erhalten bleiben.
 * @doc-note Bahn-Ereignisse: Vor dem Bindungsabgleich werden die ADD-Ereignisse aller aktuell gebundenen
 *           Nummern personenbezogen nach bahn_ereignisse gespiegelt (Zeitstempel UTC -> lokal). Der
 *           Bindungsabgleich laeuft danach, damit eine entfernte oder neu vergebene Nummer ihre Bahnen noch
 *           an den bisherigen Inhaber abgibt.
 *
 * @param PDO $pdo Verbindung mit den LaneCounter-Zugangsdaten.
 * @param PDO|null $writebackPdo Optionale CheckDeck-Verbindung fuer den Rueckschreib in teilnehmer und
 *                               bahn_ereignisse.
 * @return array{candidates:int,inserted:int,updated:int,adopted:int,reset:int,removed:int,carried:int,events:int,affected:int}
 *         Kandidatenzahl, angelegte, aktualisierte, uebernommene, zurueckgesetzte, entfernte, uebertragene
 *         Zeilen sowie die Zahl der neu gespiegelten Bahn-Ereignisse.
 */
function lc_bridge_sync(PDO $pdo, ?PDO $writebackPdo = null): array
{
    if (!lc_bridge_table_exists($pdo, 'teilnehmer')) {
        throw new RuntimeException('Tabelle teilnehmer fehlt.');
    }
    if (!lc_bridge_table_exists($pdo, 'schwimmer')) {
        throw new RuntimeException('Tabelle schwimmer fehlt; LaneCounter-Webroot einmal aufrufen, damit init_db() sie anlegt.');
    }
    if (!lc_bridge_table_exists($pdo, 'lc_bindung')) {
        throw new RuntimeException('Tabelle lc_bindung fehlt; Migration ausfuehren (php live_app/scripts/migrate.php --force).');
    }

    // @doc-note Voraussetzungen fuer den Ereignis-Spiegel. Fehlt eine der Tabellen oder die Wasserzeichen-
    //           spalte, laeuft nur der Bindungsabgleich; es wird dann nichts gespiegelt, damit keine Bahn
    //           doppelt oder einem falschen Inhaber zugeordnet wird.
    $hasBindWatermark = lc_bridge_column_exists($pdo, 'lc_bindung', 'letzte_action_id');
    $hasActionLog     = lc_bridge_table_exists($pdo, 'actions');
    $hasEventMirror   = lc_bridge_table_exists($pdo, 'bahn_ereignisse');
    $mirrorEnabled    = $writebackPdo !== null && $hasBindWatermark && $hasActionLog && $hasEventMirror;

    // @doc-note Obergrenze der bereits vorhandenen Aktionen. Sie dient als Startwasserzeichen fuer neue oder
    //           neu vergebene Bindungen, damit ein neuer Inhaber nie die Bahnen des Vorgaengers erbt.
    $actionCeiling = 0;
    if ($hasActionLog) {
        $maxActionId = $pdo->query('SELECT MAX(id) FROM actions')->fetchColumn();
        $actionCeiling = ($maxActionId !== null && $maxActionId !== false) ? (int)$maxActionId : 0;
    }

    // @doc-note Soll: bezahlte Teilnehmer mit vergebener Startnummer.
    $soll = [];
    $stmt = $pdo->query(
        "SELECT t.startnummer AS nummer, t.id AS teilnehmer_id, t.vorname, t.nachname, t.volljaehrig, t.teamname
           FROM teilnehmer t
          WHERE t.bezahlt = 1
            AND t.startnummer IS NOT NULL
            AND t.startnummer > 0"
    );
    foreach ($stmt->fetchAll() as $row) {
        $soll[(int)$row['nummer']] = $row;
    }

    // @doc-note Ist: aktuell gebundene Nummern aus lc_bindung samt Wasserzeichen des Ereignis-Spiegels.
    $ist = [];
    $istWatermark = [];
    $istCols = $hasBindWatermark ? 'nummer, teilnehmer_id, letzte_action_id' : 'nummer, teilnehmer_id';
    foreach ($pdo->query('SELECT ' . $istCols . ' FROM lc_bindung')->fetchAll() as $row) {
        $nummer = (int)$row['nummer'];
        $ist[$nummer] = (int)$row['teilnehmer_id'];
        $istWatermark[$nummer] = $hasBindWatermark ? (int)$row['letzte_action_id'] : 0;
    }

    // @doc-note Vorhandene schwimmer-Zeilen inklusive Bahnenstand, damit zwischen "anlegen", "uebernehmen"
    //           und dem Bahnen-Uebertrag unterschieden werden kann.
    $existing = [];
    $liveCount = [];
    foreach ($pdo->query('SELECT nummer, bahnanzahl FROM schwimmer')->fetchAll() as $row) {
        $nummer = (int)$row['nummer'];
        $existing[$nummer] = true;
        $liveCount[$nummer] = (int)$row['bahnanzahl'];
    }

    // @doc-note Uebertragsstand je Teilnehmer. Er wird beim Entfernen einer Nummer in PHP mitgefuehrt, damit
    //           eine Neubindung im selben Lauf bereits den frischen Stand erhaelt. Fehlt die Spalte (Migration
    //           noch nicht gelaufen), bleibt der Uebertrag neutral.
    $hasLedger = lc_bridge_column_exists($pdo, 'teilnehmer', 'geschwommene_bahnen');
    $ledger = [];
    if ($hasLedger) {
        // @doc-note ARCH-06: Nur Teilnehmer mit bereits uebertragenem Bahnenstand laden, damit kein
        //           Full-Table-Scan auf teilnehmer bei jedem Bridge-Lauf entsteht. Fehlende Eintraege
        //           werden spaeter neutral mit 0 behandelt.
        foreach ($pdo->query('SELECT id, geschwommene_bahnen FROM teilnehmer WHERE geschwommene_bahnen > 0')->fetchAll() as $row) {
            $ledger[(int)$row['id']] = (int)$row['geschwommene_bahnen'];
        }
    }

    $stats = [
        'candidates' => count($soll),
        'inserted'   => 0,
        'updated'    => 0,
        'adopted'    => 0,
        'reset'      => 0,
        'removed'    => 0,
        'carried'    => 0,
        'events'     => 0,
        'affected'   => 0,
    ];

    // @doc-note Der Insert ist idempotent (ON DUPLICATE KEY UPDATE), damit ein paralleler Zaehler-Eintrag die
    //           Zeile nicht mit einem Duplikatfehler abbrechen laesst; die Live-Felder bleiben dabei unberuehrt.
    //           erstellt_von_client_id wird explizit NULL uebergeben, damit die Bridge-Zeile nie auf einen
    //           (ggf. nicht existierenden) LaneCounter-Client verweist und der Fremdschluessel nicht bricht.
    $insRow   = $pdo->prepare('INSERT INTO schwimmer (nummer, vorname, nachname, istKind, gruppe, bahnanzahl, strecke, auf_bahn, aktiv, erstellt_von_client_id) VALUES (?, ?, ?, ?, ?, ?, 0, 0, 0, NULL) ON DUPLICATE KEY UPDATE vorname = VALUES(vorname), nachname = VALUES(nachname), istKind = VALUES(istKind), gruppe = VALUES(gruppe)');
    $updRow   = $pdo->prepare('UPDATE schwimmer SET vorname = ?, nachname = ?, istKind = ?, gruppe = ? WHERE nummer = ?');
    $adoptRow = $pdo->prepare('UPDATE schwimmer SET vorname = ?, nachname = ?, istKind = ?, gruppe = ?, bahnanzahl = ? WHERE nummer = ?');
    $resetRow = $pdo->prepare('UPDATE schwimmer SET vorname = ?, nachname = ?, istKind = ?, gruppe = ?, bahnanzahl = ?, strecke = 0, auf_bahn = 0, aktiv = 0 WHERE nummer = ?');
    $delRow   = $pdo->prepare('DELETE FROM schwimmer WHERE nummer = ?');
    // @doc-note Neue und neu vergebene Bindungen starten mit dem aktuellen Wasserzeichen, damit der neue
    //           Inhaber keine Bahnen des Vorgaengers erbt. Fortgeschriebene Bindungen laufen nicht hier durch.
    $insBind = $hasBindWatermark
        ? $pdo->prepare('INSERT INTO lc_bindung (nummer, teilnehmer_id, letzte_action_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE teilnehmer_id = VALUES(teilnehmer_id), letzte_action_id = VALUES(letzte_action_id)')
        : $pdo->prepare('INSERT INTO lc_bindung (nummer, teilnehmer_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE teilnehmer_id = VALUES(teilnehmer_id)');
    $bindNumber = static function (int $bindNummer, int $bindTid) use ($insBind, $hasBindWatermark, $actionCeiling): void {
        if ($hasBindWatermark) {
            $insBind->execute([$bindNummer, $bindTid, $actionCeiling]);
        } else {
            $insBind->execute([$bindNummer, $bindTid]);
        }
    };
    $delBind  = $pdo->prepare('DELETE FROM lc_bindung WHERE nummer = ?');

    // @doc-note Entfernungen laufen zuerst, damit ein gleichzeitiger Nummernwechsel den frischen Uebertragsstand
    //           der neuen Nummer bereits vorfindet.
    $nummern = array_keys($soll + $ist);
    sort($nummern);
    $entfernen = [];
    $uebrige = [];
    foreach ($nummern as $nummer) {
        if (isset($soll[$nummer])) {
            $uebrige[] = $nummer;
        } else {
            $entfernen[] = $nummer;
        }
    }

    // @doc-note Der Bahnen-Rueckschreib laeuft ueber die CheckDeck-Verbindung (eigene Verbindung, nicht Teil
    //           der Bruecken-Transaktion) und wird pro betroffener Nummer sofort vor dem Entfernen/Neubinden
    //           ausgefuehrt. Gelingt er nicht, wird die Nummer bewusst NICHT aus dem Soll genommen, damit der
    //           naechste Lauf den Bahnenstand erneut uebertragen kann und nichts verloren geht.
    $updLedger = ($writebackPdo !== null && $hasLedger)
        ? $writebackPdo->prepare('UPDATE teilnehmer SET geschwommene_bahnen = ? WHERE id = ?')
        : null;
    $writeBack = static function (int $stand, int $tid) use ($updLedger): bool {
        if ($updLedger === null) {
            return true;
        }
        try {
            $updLedger->execute([$stand, $tid]);
            return true;
        } catch (Throwable $e) {
            error_log('lc_bridge: Rueckschreib des Bahnenstands fuer Teilnehmer ' . $tid . ' fehlgeschlagen; Nummer bleibt gebunden und wird im naechsten Lauf erneut versucht. ' . $e->getMessage());
            return false;
        }
    };

    // @doc-note Ereignis-Spiegel (Flush): Erst die Bahn-Ereignisse der aktuell gebundenen Nummern sichern,
    //           bevor Nummern entfernt oder neu vergeben werden. So wird jede Bahn noch ihrem bisherigen
    //           Inhaber zugeordnet. Fehler werden protokolliert und blockieren den Bindungsabgleich nicht.
    if ($mirrorEnabled) {
        try {
            $bindings = [];
            foreach ($ist as $nummer => $tid) {
                $bindings[$nummer] = [
                    'teilnehmer_id' => (int)$tid,
                    'watermark'     => (int)($istWatermark[$nummer] ?? 0),
                ];
            }
            $stats['events'] = lc_bridge_mirror_events($pdo, $writebackPdo, $bindings, $actionCeiling);
        } catch (Throwable $e) {
            error_log('lc_bridge: Spiegeln der Bahn-Ereignisse fehlgeschlagen: ' . $e->getMessage());
        }
    }

    $pdo->beginTransaction();
    try {
        foreach (array_merge($entfernen, $uebrige) as $nummer) {
            $inSoll  = isset($soll[$nummer]);
            $inIst   = isset($ist[$nummer]);
            $sollTid = $inSoll ? (int)$soll[$nummer]['teilnehmer_id'] : null;

            if ($inSoll) {
                $vorname  = (string)$soll[$nummer]['vorname'];
                $nachname = (string)$soll[$nummer]['nachname'];
                // @doc-note volljaehrig wird invertiert zu istKind; teamname wird zur Gruppe.
                $istKind  = (int)$soll[$nummer]['volljaehrig'] === 1 ? 0 : 1;
                $gruppe   = trim((string)($soll[$nummer]['teamname'] ?? ''));
            }

            if ($inSoll && !$inIst) {
                // @doc-note Keine Bindung: neu anlegen oder vorhandene, zaehlerangelegte Zeile uebernehmen.
                $uebertrag = (int)($ledger[$sollTid] ?? 0);
                if (!isset($existing[$nummer])) {
                    $insRow->execute([$nummer, $vorname, $nachname, $istKind, $gruppe, $uebertrag]);
                    $stats['inserted']++;
                } else {
                    // @doc-note Bereits gezaehlte Bahnen der Zaehler-Zeile bleiben erhalten und werden dem
                    //           Uebertragsstand hinzugerechnet.
                    $adoptRow->execute([$vorname, $nachname, $istKind, $gruppe, (int)($liveCount[$nummer] ?? 0) + $uebertrag, $nummer]);
                    $stats['adopted']++;
                }
                $bindNumber($nummer, $sollTid);
            } elseif ($inSoll && $ist[$nummer] !== $sollTid) {
                // @doc-note ARCH-12: Die Nummer wechselt an einen anderen Teilnehmer. Vor dem Reset der
                //           Live-Zeile zwingend den bisherigen Bahnenstand des Vorgaengers (altTid) in den
                //           Ledger und die Rueckschreibungen uebernehmen - analog zum Freigabe-Zweig. Ohne
                //           dies gingen die Bahnen des Vorgaengers bei einem Nummernwechsel verloren.
                $altTid = (int)$ist[$nummer];
                $stand  = (int)($liveCount[$nummer] ?? 0);
                // @doc-note Gelingt der Rueckschreib an den Vorgaenger nicht, wird der Wechsel in diesem Lauf
                //           ausgelassen (Nummer bleibt beim Vorgaenger) und im naechsten Lauf erneut versucht.
                if (!$writeBack($stand, $altTid)) {
                    continue;
                }
                $ledger[$altTid] = $stand;
                $stats['carried']++;
                // @doc-note Erst nach gesichertem Vorgaenger-Stand die Live-Felder auf den Uebertragsstand
                //           des neuen Inhabers setzen (Ledger wurde in diesem Lauf ggf. bereits aufgefrischt).
                $resetRow->execute([$vorname, $nachname, $istKind, $gruppe, (int)($ledger[$sollTid] ?? 0), $nummer]);
                $bindNumber($nummer, $sollTid);
                $stats['reset']++;
            } elseif ($inSoll) {
                // @doc-note Gleicher Teilnehmer: nur Stammdaten auffrischen, Live-Felder unangetastet.
                $updRow->execute([$vorname, $nachname, $istKind, $gruppe, $nummer]);
                $stats['updated']++;
            } else {
                // @doc-note Freigabe oder Zahlung entzogen: Bahnenstand an den Teilnehmer uebertragen und Zeile entfernen.
                if ($inIst) {
                    $altTid = (int)$ist[$nummer];
                    $stand  = (int)($liveCount[$nummer] ?? 0);
                    // @doc-note Gelingt der Rueckschreib nicht, bleibt die Nummer gebunden (Zeile und Bindung
                    //           unangetastet) und wird im naechsten Lauf erneut versucht - kein Bahnenverlust.
                    if (!$writeBack($stand, $altTid)) {
                        continue;
                    }
                    $ledger[$altTid] = $stand;
                    $stats['carried']++;
                }
                $delRow->execute([$nummer]);
                $delBind->execute([$nummer]);
                $stats['removed']++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // @doc-note Der Bahnen-Rueckschreib wurde bereits je betroffener Nummer vor dem Entfernen/Neubinden
    //           ausgefuehrt (siehe $writeBack); die Bruecken-Transaktion bleibt damit frei von Fremd-DML.
    $stats['affected'] = $stats['inserted'] + $stats['updated'] + $stats['adopted'] + $stats['reset'] + $stats['removed'];

    return $stats;
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_overview
 * @doc-purpose Ermittelt Kennzahlen und verwaiste schwimmer-Zeilen fuer die Bruecken-Verwaltungsseite.
 * @doc-param PDO $pdo Verbindung mit den LaneCounter-Zugangsdaten.
 * @doc-return array{candidates:int,live_rows:int,bound:int,orphans:list<array<string,mixed>>,harmless:int}
 *         Kandidatenzahl, Zeilen in schwimmer, gebundene Nummern, verwaiste Zeilen und davon harmlose (ohne Bahnen).
 * @doc-note Verwaist bedeutet: schwimmer-Zeile ohne bezahlten Teilnehmer mit dieser Nummer.
 *
 * @param PDO $pdo Verbindung mit den LaneCounter-Zugangsdaten.
 * @return array{candidates:int,live_rows:int,bound:int,orphans:list<array<string,mixed>>,harmless:int}
 */
function lc_bridge_overview(PDO $pdo): array
{
    $candidates = (int)$pdo->query(
        'SELECT COUNT(*) FROM teilnehmer WHERE bezahlt = 1 AND startnummer IS NOT NULL AND startnummer > 0'
    )->fetchColumn();
    $liveRows = (int)$pdo->query('SELECT COUNT(*) FROM schwimmer')->fetchColumn();
    $bound = lc_bridge_table_exists($pdo, 'lc_bindung')
        ? (int)$pdo->query('SELECT COUNT(*) FROM lc_bindung')->fetchColumn()
        : 0;

    $orphans = $pdo->query(
        "SELECT s.nummer, s.vorname, s.nachname, s.bahnanzahl
           FROM schwimmer s
           LEFT JOIN teilnehmer t ON t.startnummer = s.nummer AND t.bezahlt = 1
          WHERE t.id IS NULL
          ORDER BY s.nummer ASC"
    )->fetchAll();

    $harmless = 0;
    foreach ($orphans as $orphan) {
        if ((int)$orphan['bahnanzahl'] === 0) {
            $harmless++;
        }
    }

    return [
        'candidates' => $candidates,
        'live_rows'  => $liveRows,
        'bound'      => $bound,
        'orphans'    => $orphans,
        'harmless'   => $harmless,
    ];
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_cleanup_harmless
 * @doc-purpose Entfernt verwaiste schwimmer-Zeilen ohne Bahnen (Datensparsamkeit) samt zugehoeriger Bindungen.
 * @doc-param PDO $pdo Verbindung mit den LaneCounter-Zugangsdaten.
 * @doc-return int Anzahl entfernter Zeilen.
 * @doc-note Es werden ausschliesslich Zeilen geloescht, die keinem bezahlten Teilnehmer zugeordnet sind und
 *           deren bahnanzahl 0 betraegt. Zeilen mit gezaehlten Bahnen bleiben unangetastet.
 *
 * @param PDO $pdo Verbindung mit den LaneCounter-Zugangsdaten.
 * @return int Anzahl entfernter Zeilen.
 */
function lc_bridge_cleanup_harmless(PDO $pdo): int
{
    $rows = $pdo->query(
        "SELECT s.nummer
           FROM schwimmer s
           LEFT JOIN teilnehmer t ON t.startnummer = s.nummer AND t.bezahlt = 1
          WHERE t.id IS NULL AND s.bahnanzahl = 0"
    )->fetchAll(PDO::FETCH_COLUMN);

    if (!$rows) {
        return 0;
    }

    $nummern = array_map('intval', $rows);
    $placeholders = implode(',', array_fill(0, count($nummern), '?'));

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM schwimmer WHERE nummer IN ($placeholders)")->execute($nummern);
        if (lc_bridge_table_exists($pdo, 'lc_bindung')) {
            $pdo->prepare("DELETE FROM lc_bindung WHERE nummer IN ($placeholders)")->execute($nummern);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return count($nummern);
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_paths
 * @doc-purpose Ermittelt Marker- und Sperrdatei der Bruecke, sofern der Lauf im Requestzyklus zulaessig ist.
 * @doc-return array{marker:string,lock:string}|null Pfade oder null, wenn der Lauf unterbleiben soll.
 * @doc-note Buendelt die gemeinsamen Vorpruefungen des gedrosselten und des erzwungenen Laufs.
 *
 * @return array{marker:string,lock:string}|null
 */
function lc_bridge_paths(): ?array
{
    if (PHP_SAPI === 'cli') {
        return null;
    }
    if (defined('APP_LC_BRIDGE_DISABLED') && APP_LC_BRIDGE_DISABLED) {
        return null;
    }
    if (!lc_bridge_configured()) {
        return null;
    }

    $storageDir = APP_ROOT . DIRECTORY_SEPARATOR . 'storage';
    if (!is_dir($storageDir) || !is_writable($storageDir)) {
        return null;
    }

    return [
        'marker' => $storageDir . DIRECTORY_SEPARATOR . '.lc_bridge.last',
        'lock' => $storageDir . DIRECTORY_SEPARATOR . '.lc_bridge.lock',
    ];
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_maybe_run
 * @doc-purpose Fuehrt die Bruecke hoechstens einmal je LC_BRIDGE_INTERVAL_S im Web-Requestzyklus aus.
 * @doc-param PDO|null $writebackPdo Optionale CheckDeck-Verbindung fuer den Bahnen-Rueckschreib.
 * @doc-return void
 * @doc-side-effects Schreibt die Markerdatei storage/.lc_bridge.last und protokolliert Fehler.
 * @doc-note Der Lauf wird per Dateisperre serialisiert, damit parallele Aufrufe nicht doppelt schreiben.
 *
 * @param PDO|null $writebackPdo Optionale CheckDeck-Verbindung fuer den Bahnen-Rueckschreib.
 * @return void
 */
function lc_bridge_maybe_run(?PDO $writebackPdo = null): void
{
    $paths = lc_bridge_paths();
    if ($paths === null) {
        return;
    }

    $marker = $paths['marker'];
    $lockPath = $paths['lock'];

    if (is_file($marker) && (time() - (int)@filemtime($marker)) < LC_BRIDGE_INTERVAL_S) {
        return;
    }

    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        return;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return;
    }

    try {
        clearstatcache(true, $marker);
        if (is_file($marker) && (time() - (int)@filemtime($marker)) < LC_BRIDGE_INTERVAL_S) {
            return;
        }
        lc_bridge_sync(lc_bridge_connect(), $writebackPdo);
    } catch (Throwable $e) {
        error_log('lc_bridge: ' . $e->getMessage());
    } finally {
        @touch($marker);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * @doc-function live_app.includes.lc_bridge.lc_bridge_run_now
 * @doc-purpose Erzwingt einen Bruecken-Lauf und ignoriert dabei bewusst das Drosselintervall.
 * @doc-param PDO|null $writebackPdo Optionale CheckDeck-Verbindung fuer den Bahnen-Rueckschreib.
 * @doc-return void
 * @doc-side-effects Schreibt die Markerdatei storage/.lc_bridge.last und protokolliert Fehler.
 * @doc-note Gedacht als Sofort-Ausloeser nach fachlichen Ereignissen, etwa der Startnummernvergabe,
 *           damit neue Teilnehmer nicht bis zu LC_BRIDGE_INTERVAL_S auf die Uebernahme warten.
 * @doc-note Fehler werden wie beim gedrosselten Lauf zurueckgehalten, damit der ausloesende Request
 *           durch die Bruecke nie beeintraechtigt wird.
 * @doc-note Der Aufrufer muss sicherstellen, dass die ausloesende Aenderung bereits committet ist;
 *           die Bruecke nutzt eine eigene Verbindung und sieht offene Transaktionen nicht.
 *
 * @param PDO|null $writebackPdo Optionale CheckDeck-Verbindung fuer den Bahnen-Rueckschreib.
 * @return void
 */
function lc_bridge_run_now(?PDO $writebackPdo = null): void
{
    $paths = lc_bridge_paths();
    if ($paths === null) {
        return;
    }

    $lock = @fopen($paths['lock'], 'c');
    if ($lock === false) {
        return;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return;
    }

    try {
        lc_bridge_sync(lc_bridge_connect(), $writebackPdo);
    } catch (Throwable $e) {
        error_log('lc_bridge: ' . $e->getMessage());
    } finally {
        @touch($paths['marker']);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
