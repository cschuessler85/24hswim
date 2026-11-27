-- LaneCounter – Tabellenschema (1:1 aus php/db.php, Funktion init_db() uebernommen)
--
-- Quelle der Wahrheit ist ausschliesslich init_db() im LaneCounter-Projekt
-- (lane_counter/24h-Schwimmen-main/php/db.php). Diese Datei ist die identische
-- Abschrift, damit das Schema auf der VPS einmalig vorab angelegt werden kann,
-- ohne dass LaneCounter im Requestpfad noch DDL ausfuehren muss. Bei Aenderungen
-- an init_db() muss diese Datei synchron nachgezogen werden.
--
-- Ausfuehrung als cd_migrator (DDL-Rechte), z. B.:
--   sudo mariadb dlrg_schwimmen < lanecounter_schema.sql
--
-- Reihenfolge ist durch die Fremdschluessel vorgegeben:
--   benutzer -> clients -> schwimmer / actions
--
-- Hinweis: LaneCounter und Check Deck teilen sich dieselbe Datenbank. Die
-- Tabellen teams, teilnehmer, startnummern, lc_bindung, bahn_ereignisse, users,
-- lane_timeframes, access_tokens, webauthn_credentials und audit_log legt
-- Check Deck an (live_app/setup.sql bzw. live_app/scripts/migrate.php).

CREATE TABLE IF NOT EXISTS benutzer (
    id           INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name         TEXT NOT NULL,
    benutzername VARCHAR(255) UNIQUE NOT NULL,
    passwort     TEXT NOT NULL,
    admin        TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clients (
    id                      INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ip                      TEXT NOT NULL,
    benutzer_id             INT,
    zeitpunkt_letzte_aktion TEXT,
    FOREIGN KEY (benutzer_id) REFERENCES benutzer(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schwimmer (
    nummer                  INT NOT NULL PRIMARY KEY,
    erstellt_von_client_id  INT,
    vorname                 TEXT,
    nachname                TEXT,
    istKind                 INT,
    gruppe                  TEXT,
    bahnanzahl              INT,
    strecke                 INT,
    auf_bahn                INT,
    aktiv                   TINYINT(1),
    FOREIGN KEY (erstellt_von_client_id) REFERENCES clients(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS actions (
    id          INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    benutzer_id INT,
    client_id   INT,
    zeitstempel TEXT,
    kommando    TEXT,
    parameter   TEXT,
    FOREIGN KEY (benutzer_id) REFERENCES benutzer(id),
    FOREIGN KEY (client_id)   REFERENCES clients(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
