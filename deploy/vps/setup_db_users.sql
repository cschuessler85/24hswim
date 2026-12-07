-- Check Deck + LaneCounter – Datenbankbenutzer und Rechte (5-User-Modell, Least Privilege)
--
-- Zielumgebung: MariaDB auf demselben Host (127.0.0.1), Debian 12, kein Docker.
-- Ausfuehrung als Datenbankadministrator (z. B. `sudo mariadb < setup_db_users.sql`).
--
-- WICHTIG fuer Corbi:
--   1) Alle Platzhalter CHANGE_ME_* VOR dem Ausfuehren durch echte, lange Zufallspasswoerter ersetzen.
--      Passwoerter niemals in Dateien, Tickets oder Git schreiben.
--   2) Die Passwoerter danach in die jeweiligen Konfigurationen eintragen:
--        cd_app / cd_bridge  -> Check Deck  live_app/config/.env   (DB_USER/DB_PASS und LC_DB_USER/LC_DB_PASS)
--        lc_app              -> LaneCounter 24h-Schwimmen-main/config.json (db_user/db_pass)
--        cd_migrator         -> nur fuer CLI-Migrationen/Backups (nicht in .env hinterlegen)
--        cd_backup           -> nur fuer den Backup-Cron (per Cron-ENV uebergeben, nicht in .env)
--   3) Alle Benutzer sind strikt auf 127.0.0.1 beschraenkt (@'127.0.0.1'); ein Zugriff von aussen
--      ist damit ausgeschlossen.
--
-- Rechtebegruendung je Benutzer steht direkt an den jeweiligen GRANT-Bloecken.

CREATE DATABASE IF NOT EXISTS `dlrg_schwimmen`
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 1) cd_migrator – Schemaverwaltung (DDL) und Wartungsskripte
--    Braucht volle Rechte INNERHALB der Datenbank, weil scripts/migrate.php und
--    scripts/privacy_cleanup.php Tabellen/Spalten/Indizes/Fremdschluessel/Trigger
--    anlegen bzw. entfernen (CREATE/ALTER/DROP/INDEX/REFERENCES/TRIGGER).
--    Wird NIE im Web-Requestpfad verwendet, nur per CLI.
-- ---------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'cd_migrator'@'127.0.0.1' IDENTIFIED BY 'CHANGE_ME_MIGRATOR';
GRANT ALL PRIVILEGES ON `dlrg_schwimmen`.* TO 'cd_migrator'@'127.0.0.1';

-- ---------------------------------------------------------------------------
-- 2) cd_backup – ausschliesslich lesender Zugriff fuer die Sicherung
--    backup.php (PDO) liest per SHOW TABLES/SHOW CREATE TABLE/SELECT * alle fuer
--    den Benutzer sichtbaren Tabellen. Damit auch die LaneCounter-Tabellen
--    (benutzer, clients, schwimmer, actions) mitgesichert werden, benoetigt der
--    Backup-Lauf SELECT auf der gesamten Datenbank.
--    LOCK TABLES dient nur einem konsistenten Dump, falls spaeter auf mysqldump
--    umgestellt wird; der aktuelle PDO-Dump nutzt es nicht.
--    Der Backup-Cron ruft backup.php mit DB_USER=cd_backup auf (siehe Cron-Datei).
-- ---------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'cd_backup'@'127.0.0.1' IDENTIFIED BY 'CHANGE_ME_BACKUP';
GRANT SELECT, LOCK TABLES ON `dlrg_schwimmen`.* TO 'cd_backup'@'127.0.0.1';

-- ---------------------------------------------------------------------------
-- 3) cd_app – Check Deck Anwendungsbenutzer
--    Zugriff ausschliesslich auf die Check-Deck-Tabellen. Er beruehrt die
--    LaneCounter-Tabellen nie; Live-Daten liest Check Deck ueber den Bruecken-
--    benutzer cd_bridge.
--    Ausnahmen/Detailbegruendungen:
--      * bahn_ereignisse: Check Deck schreibt den Ereignis-Spiegel ueber diese
--        Verbindung und liest ihn fuer Admin/Dashboard (SELECT). Der Insert laeuft
--        als INSERT ... ON DUPLICATE KEY UPDATE id = id (idempotent gegen Doppel-
--        spiegelung); MySQL/MariaDB verlangen fuer diese Klausel ZUSAETZLICH das
--        UPDATE-Recht, deshalb wird es hier mitvergeben.
--        Kein DELETE von Hand noetig: das Loeschen erfolgt per FK-Kaskade beim
--        Entfernen eines Teilnehmers.
--      * audit_log: Die Datenbank-Trigger schreiben Aenderungen in diese Tabelle
--        (INSERT). Die Audit-Verwaltung liest (SELECT) und loescht (DELETE) sie.
--        TRUNCATE (Admin „Audit leeren“) verlangt in MySQL/MariaDB das
--        DROP-Privileg – daher wird DROP bewusst NUR auf audit_log vergeben.
--      * lc_bindung: kein Zugriff fuer cd_app – diese Tabelle pflegt ausschliesslich
--        die Bruecke (cd_bridge).
-- ---------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'cd_app'@'127.0.0.1' IDENTIFIED BY 'CHANGE_ME_APP';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`teams`               TO 'cd_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`teilnehmer`          TO 'cd_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`startnummern`        TO 'cd_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE        ON `dlrg_schwimmen`.`bahn_ereignisse`      TO 'cd_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`users`               TO 'cd_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`lane_timeframes`     TO 'cd_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`access_tokens`       TO 'cd_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`webauthn_credentials` TO 'cd_app'@'127.0.0.1';
GRANT SELECT, INSERT, DELETE, DROP   ON `dlrg_schwimmen`.`audit_log`           TO 'cd_app'@'127.0.0.1';

-- ---------------------------------------------------------------------------
-- 4) cd_bridge – Bruecke Check Deck <-> LaneCounter (Minimal-Set)
--    Die Bruecke laeuft unter LC_DB_USER/LC_DB_PASS (siehe .env) und arbeitet
--    ausschliesslich auf der gemeinsamen Datenbank. Rechte exakt nach
--    lc_bridge.php:
--      * teilnehmer : SELECT (Soll-Ermittlung bezahlter Teilnehmer und Ledger)
--      * actions    : SELECT (MAX(id) und ADD-Ereignisse lesen)
--      * schwimmer  : SELECT, INSERT, UPDATE, DELETE (uebernehmen/aktualisieren/
--        zuruecksetzen/entfernen)
--      * lc_bindung : SELECT, INSERT, UPDATE, DELETE (Bindung und Wasserzeichen
--        letzte_action_id pflegen)
--      * bahn_ereignisse : SELECT. Begruendung: Die Bruecke prueft per
--        lc_bridge_table_exists($pdo, 'bahn_ereignisse') ueber information_schema,
--        ob der Ereignis-Spiegel vorhanden ist. In MySQL/MariaDB listet
--        information_schema.TABLES eine Tabelle nur, wenn der Benutzer auf ihr
--        irgendein Privileg besitzt. Ohne dieses SELECT wuerde der Spiegel
--        stillschweigend als „nicht vorhanden“ gelten und nie laufen - deshalb
--        ist das lesende Recht hier fachlich erforderlich.
--    Kein Zugriff auf teams, users, lane_timeframes o. a.: Diese Tabellen liest/
--    schreibt Check Deck ueber cd_app.
-- ---------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'cd_bridge'@'127.0.0.1' IDENTIFIED BY 'CHANGE_ME_BRIDGE';
GRANT SELECT                         ON `dlrg_schwimmen`.`teilnehmer`       TO 'cd_bridge'@'127.0.0.1';
GRANT SELECT                         ON `dlrg_schwimmen`.`actions`          TO 'cd_bridge'@'127.0.0.1';
GRANT SELECT                         ON `dlrg_schwimmen`.`bahn_ereignisse`  TO 'cd_bridge'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`schwimmer`        TO 'cd_bridge'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`lc_bindung`       TO 'cd_bridge'@'127.0.0.1';

-- ---------------------------------------------------------------------------
-- 5) lc_app – LaneCounter Anwendungsbenutzer
--    LaneCounter nutzt ausschliesslich seine eigenen vier Tabellen und liest
--    keine Check-Deck-Daten. init_db() legt diese Tabellen per
--    CREATE TABLE IF NOT EXISTS an; auf der VPS werden sie einmalig ueber
--    lanecounter_schema.sql (als cd_migrator) vorab angelegt.
--    Hinweis (Nacharbeit bei Peter): lc_app besitzt bewusst KEIN CREATE. Das
--    Vorab-Anlegen beseitigt nur die Notwendigkeit des Anlegens, nicht die
--    Fehlermeldung: MariaDB prueft das CREATE-Recht vor der Existenzpruefung,
--    deshalb protokolliert init_db() im Requestpfad pro Aufruf und Tabelle
--    einen (harmlosen) Fehler 1142, obwohl nichts angelegt wird. Empfehlung:
--    init_db() im Requestpfad abschalten (z. B. Schalter auto_init_db in
--    config.json).
-- ---------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'lc_app'@'127.0.0.1' IDENTIFIED BY 'CHANGE_ME_LANE';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`benutzer` TO 'lc_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`clients`  TO 'lc_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`schwimmer` TO 'lc_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `dlrg_schwimmen`.`actions`  TO 'lc_app'@'127.0.0.1';

-- Rechte neu laden ist nach GRANT nicht zwingend erforderlich; die Zeile haelt
-- das Skript idempotent und schadet nicht.
FLUSH PRIVILEGES;

-- Kontrolle: erwartete Rechte je Benutzer ausgeben.
SHOW GRANTS FOR 'cd_migrator'@'127.0.0.1';
SHOW GRANTS FOR 'cd_backup'@'127.0.0.1';
SHOW GRANTS FOR 'cd_app'@'127.0.0.1';
SHOW GRANTS FOR 'cd_bridge'@'127.0.0.1';
SHOW GRANTS FOR 'lc_app'@'127.0.0.1';
