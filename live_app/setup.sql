-- @doc-file
-- @doc-id live_app.setup_sql
-- @doc-kind schema
-- @doc-purpose Beschreibt das Grundschema und Initialdaten fuer die relationale Anwendung.
-- @doc-entry Wird bei Einrichtung oder manueller DB-Vorbereitung ausgefuehrt.
-- @doc-input SQL-Client, leere oder vorbereitete Datenbank.
-- @doc-output Angelegte Tabellen, Indizes und Startdaten.
-- @doc-side-effects Erzeugt oder veraendert Datenbankstrukturen und Inhalte.
-- @doc-note Dieses Schema ist fuer die initiale Einrichtung gedacht und wird nur einmal ausgefuehrt.
-- @doc-note Bei abweichender Zielumgebung muss insbesondere der Datenbankname angepasst werden.
-- @doc-note Historische Request-Metadaten werden nicht mehr gespeichert; Altspalten entfernt das Skript scripts/privacy_cleanup.php.
-- @doc-note Bahnen je Zeitfenster (Urkundengrundlage): LaneCounter protokolliert jede Bahn mit Zeitstempel in actions.
--           Die Bruecke spiegelt diese ADD-Ereignisse dauerhaft und personenbezogen nach bahn_ereignisse; die
--           Zuordnung zu Zeitfenstern erfolgt in CheckDeck anhand der Tabelle lane_timeframes.
-- @doc-note Die abschliessenden INSERTs zu lane_timeframes sind Beispiel-Zeitfenster (Standard dieser Veranstaltung).
--           Die Datumsangaben sind Platzhalter und werden fuer die echte Veranstaltung in timeframes.php auf das
--           tatsaechliche Veranstaltungsdatum/-ende gesetzt.
-- @doc-note Dieses Skript ist die fachliche Single Source of Truth des Schemas. Fuer Bestandsinstallationen
--           wird dieselbe Struktur idempotent durch scripts/migrate.php hergestellt; beide Dateien muessen
--           inhaltlich synchron gehalten werden.
-- @doc-note Audit-Trigger werden bewusst nicht hier angelegt, sondern ausschliesslich in scripts/migrate.php.

CREATE TABLE IF NOT EXISTS teams (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_team_name (name)
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teilnehmer (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(32) NOT NULL,
  vorname VARCHAR(100) NOT NULL,
  nachname VARCHAR(100) NOT NULL,
  volljaehrig TINYINT(1) NOT NULL,
  geschlecht VARCHAR(20) NOT NULL,
  team_id INT DEFAULT NULL,
  teamname VARCHAR(150) DEFAULT NULL,
  teilnahmebedingungen_akzeptiert TINYINT(1) NOT NULL,
  dsgvo_akzeptiert TINYINT(1) NOT NULL,
  bild_ton_akzeptiert TINYINT(1) NOT NULL,
  bezahlt TINYINT(1) NOT NULL DEFAULT 0,
  bezahlt_am TIMESTAMP NULL DEFAULT NULL,
  registriert_am TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  startnummer INT DEFAULT NULL,
  geschwommene_bahnen INT NOT NULL DEFAULT 0,
  UNIQUE KEY uniq_teilnehmer_code (code),
  KEY idx_teilnehmer_bezahlt (bezahlt),
  UNIQUE KEY uniq_teilnehmer_startnummer (startnummer),
  KEY idx_teilnehmer_team_id (team_id),
  KEY idx_teilnehmer_name (vorname, nachname),
  KEY idx_teilnehmer_registriert_am (registriert_am),
  FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE SET NULL
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS startnummern (
  nummer INT PRIMARY KEY,
  status ENUM('frei', 'reserviert', 'vergeben') NOT NULL DEFAULT 'frei',
  reserviert_fuer VARCHAR(150) DEFAULT NULL,
  team_id INT DEFAULT NULL,
  teilnehmer_id INT DEFAULT NULL,
  KEY idx_status (status),
  KEY idx_team_id (team_id),
  KEY idx_teilnehmer_id (teilnehmer_id),
  FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE SET NULL,
  FOREIGN KEY (teilnehmer_id) REFERENCES teilnehmer(id) ON DELETE SET NULL
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lc_bindung (
  nummer INT NOT NULL PRIMARY KEY,
  teilnehmer_id INT NOT NULL,
  zeitpunkt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  letzte_action_id INT NOT NULL DEFAULT 0
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

-- @doc-note bahn_ereignisse ist der dauerhafte, personenbezogene Spiegel der LaneCounter-ADD-Ereignisse.
--           quelle_action_id verweist auf actions.id und ist eindeutig, damit ein Ereignis nie doppelt
--           uebernommen wird. bahnen ist bewusst vorzeichenbehaftet, da LaneCounter auch -1-Bahnen kennt.
--           Der Fremdschluessel kaskadiert, damit das Loeschen eines Teilnehmers seine Bahn-Ereignisse mitnimmt.
CREATE TABLE IF NOT EXISTS bahn_ereignisse (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  teilnehmer_id INT NOT NULL,
  nummer INT NOT NULL,
  zeitstempel DATETIME NOT NULL,
  bahnen INT NOT NULL,
  quelle_action_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_bahn_ereignisse_quelle (quelle_action_id),
  KEY idx_bahn_ereignisse_teilnehmer_zeit (teilnehmer_id, zeitstempel),
  KEY idx_bahn_ereignisse_nummer (nummer),
  CONSTRAINT fk_bahn_ereignisse_teilnehmer FOREIGN KEY (teilnehmer_id) REFERENCES teilnehmer(id) ON DELETE CASCADE
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(60) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','cashier','orga','viewer') NOT NULL DEFAULT 'viewer',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_username (username),
  KEY idx_users_role (role)
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lane_timeframes (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  start_at DATETIME NOT NULL,
  end_at DATETIME NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_lane_timeframes_active_sort (active, sort_order, start_at, end_at),
  KEY idx_lane_timeframes_start_end (start_at, end_at)
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS access_tokens (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  token_hash CHAR(64) NOT NULL,
  description VARCHAR(200) NOT NULL,
  created_by INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NULL,
  last_used_at DATETIME NULL,
  revoked TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uniq_token_hash (token_hash),
  KEY idx_access_tokens_created_by (created_by),
  CONSTRAINT fk_access_tokens_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webauthn_credentials (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  credential_id VARCHAR(512) NOT NULL,
  public_key TEXT NOT NULL,
  name VARCHAR(100) NOT NULL DEFAULT '',
  sign_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  UNIQUE KEY uniq_credential_id (credential_id),
  KEY idx_webauthn_user_id (user_id),
  CONSTRAINT fk_webauthn_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

-- @doc-note user_preferences speichert benutzerbezogene Oberflaechen-Einstellungen. open_mode steuert
--           das Oeffnungsverhalten fuer Unterseiten (inline = im aktuellen Fenster, tab = neuer Tab,
--           window = eigenes Fenster). prefs_json buendelt weitere Profil-/Anzeigeeinstellungen als
--           validiertes JSON (Theme, Akzentfarbe, Sprache, Bugreport-Mail-Schalter); prefs_version ist
--           die Vergleichsversion fuer konfliktfreies Speichern ueber mehrere Clients. Ein Datensatz je
--           Benutzer; fehlt er, gelten die Standardwerte (inline, leere Zusatz-Einstellungen).
CREATE TABLE IF NOT EXISTS user_preferences (
  user_id INT NOT NULL PRIMARY KEY,
  open_mode ENUM('inline','tab','window') NOT NULL DEFAULT 'inline',
  prefs_json LONGTEXT NULL,
  prefs_version INT NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_user_preferences_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

-- @doc-note app_settings speichert aplikationsweite Schalter, die NICHT an einen Benutzer gebunden sind
--           (z. B. den globalen An/Aus-Schalter fuer den Bugreport-Button). Es ist eine kleine
--           Schluessel-Wert-Tabelle; fehlt ein Schluessel, gilt der im Code definierte Standardwert.
CREATE TABLE IF NOT EXISTS app_settings (
  setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
  setting_value VARCHAR(255) NOT NULL DEFAULT '',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

-- @doc-section initial-timeframes
-- @doc-purpose Beispiel-Zeitfenster (Standard dieser Veranstaltung), abgeleitet aus den LaneCounter-Spezialzeiten.
-- @doc-note Platzhalter-Anker 01.01.2000 12:00 (Samstag). Die Uhrzeiten bilden ein 24-Stunden-Event von Samstag
--           12:00 bis Sonntag 12:00 ab; nur die Uhrzeiten sind fachlich relevant, das Datum ist ein Platzhalter.
-- @doc-note Vor der Veranstaltung in timeframes.php auf das echte Datum/Uhrzeit verschieben. Endzeiten stehen wie
--           in timeframes.php ueblich auf :59, damit die volle letzte Minute erhalten bleibt und sich die Fenster
--           nicht ueberlappen.
INSERT INTO lane_timeframes (name, start_at, end_at, active, sort_order) VALUES
  ('Tag1',          '2000-01-01 12:00:00', '2000-01-01 23:59:59', 1, 10),
  ('Geisterstunde', '2000-01-02 00:00:00', '2000-01-02 00:59:59', 1, 20),
  ('Gute Nacht',    '2000-01-02 01:00:00', '2000-01-02 04:59:59', 1, 30),
  ('Frühaufsteher', '2000-01-02 05:00:00', '2000-01-02 05:59:59', 1, 40),
  ('Tag2',          '2000-01-02 06:00:00', '2000-01-02 11:59:59', 1, 50);
