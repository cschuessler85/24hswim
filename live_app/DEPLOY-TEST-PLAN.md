# Deploy- und Testplan

## Ziel

Diese Anwendung soll auf dem Strato-Webspace so synchronisiert werden, dass `/home/www/testing` der öffentliche Webroot bleibt und die private Anwendung separat unter `/home/www/testing_app` liegt.

## Zielstruktur auf dem Server

Konkrete Strato-Zielpfade:

```text
/home/www/
├── testing/
│   ├── .htaccess
│   ├── _bootstrap.php
│   ├── index.php
│   ├── admin.php
│   ├── numbers.php
│   ├── timeframes.php
│   ├── export.php
│   ├── impressum.php
│   ├── assets/
│   ├── static/
│   └── dashboard/
│       ├── .htaccess
│       └── dashboard.php
└── testing_app/
    ├── config/
    │   ├── .env
    │   ├── .env.example
    │   └── http/
    │       └── .htpasswd
    ├── includes/
    ├── scripts/
    ├── storage/
    ├── dashboard/
    ├── index.php
    ├── admin.php
    ├── numbers.php
    ├── timeframes.php
    ├── export.php
    ├── backup.php
    ├── diagnose.php
    ├── impressum.php
    └── setup.sql
```

## Vorbereitung

1. Aktuelle Serverkopie sichern.
2. Bestehende Datenbank exportieren.
3. Bestehende `.env`, `.htpasswd` und Webserver-Konfiguration sichern.
4. Prüfen, ob auf dem Server `php`, Datenbankzugang und Schreibrechte für `storage/` vorhanden sind.

## Sync-Ablauf

1. Inhalt von `public/` nach `/home/www/testing` synchronisieren.
2. Restliches Projekt nach `/home/www/testing_app` synchronisieren.
3. `config/.env.example` in `/home/www/testing_app/config/.env` kopieren und produktive Werte eintragen.
4. Prüfen, dass in `/home/www/testing/.htaccess` und `/home/www/testing/dashboard/.htaccess` der Pfad `/home/www/testing_app/config/http/.htpasswd` stimmt.
5. Rechte prüfen:
   - Webserver braucht Leserechte auf `/home/www/testing` und `/home/www/testing_app`.
   - `/home/www/testing_app/storage/backups` und `/home/www/testing_app/storage/logs` müssen beschreibbar sein.
   - `/home/www/testing_app/config/.env` und `/home/www/testing_app/config/http/.htpasswd` dürfen nicht öffentlich lesbar sein.

## Konfiguration

Empfohlene Werte in `/home/www/testing_app/config/.env`:

```dotenv
APP_ENV=production
APP_DEBUG=0
DB_HOST=127.0.0.1
DB_NAME=dlrg_schwimmen
DB_USER=dlrg_user
DB_PASS=...
ALLOW_SETUP_PASSWORD=0
ADMIN_SETUP_PASSWORD=
AUDIT_INCLUDE_REQUEST_HASHES=0
```

## Datenbank

1. Datenbank und DB-Benutzer bewusst anlegen.
2. Falls nötig `setup.sql` importieren.
3. Anwendung gegen die produktive DB verbinden.
4. Ersten Admin per CLI anlegen:

```bash
cd /home/www/testing_app
php scripts/create_admin.php <benutzername> admin   # Passwort wird interaktiv abgefragt
```

## Funktionstests

### Basis

1. `https://deine-domain/` öffnet die Startseite.
2. CSS, JavaScript und Logos laden korrekt.
3. `https://deine-domain/admin.php` fordert Basic-Auth an.

### Registrierung

1. Testanmeldung mit neuer Person durchführen.
2. Erfolgsseite prüfen.
3. QR-Code prüfen.
4. Dublettenprüfung testen.

### Admin

1. Login mit dem per CLI angelegten Admin testen.
2. Teilnehmer per Code suchen.
3. Teilnehmer als bezahlt markieren.
4. Startnummer zuweisen.
5. Teamverwaltung und Benutzerverwaltung öffnen.
6. `timeframes.php` öffnen sowie Anlegen, Bearbeiten und JSON-Ausgabe testen.

### Startnummern

1. Reservierung eines Bereichs testen.
2. Zuweisung an Teilnehmer testen.
3. Freigabe testen.

### Dashboard

1. `https://deine-domain/dashboard/dashboard.php` testen.
2. Zugriffsschutz und Rollen prüfen.

### Export

1. CSV exportieren.
2. Prüfen, dass keine `ip_adresse` und kein `browser_agent` exportiert werden.

### CLI

1. Diagnose:

```bash
cd /home/www/testing_app
php scripts/diagnose.php
```

2. Backup:

```bash
cd /home/www/testing_app
php scripts/backup.php
```

3. Optional Datenschutzbericht:

```bash
cd /home/www/testing_app
php scripts/privacy_cleanup.php report
```

## Sicherheitschecks

Diese URLs dürfen auf `testing.corbinianschuessler.de` nicht erreichbar sein:

- `/config/.env`
- `/.env`
- `/backup.php`
- `/diagnose.php`
- `/scripts/create_admin.php`

## LaneCounter-Subdomain (`lanecounter.stups.eu`)

Der LaneCounter läuft als PHP/MySQL-Variante auf derselben Strato-Datenbank wie CheckDeck.

### Zielstruktur auf dem Server

```text
/home/www/lanecounter/            Projektstamm
├── config.json                   DB-Zugangsdaten (eine Ebene ÜBER dem Webroot)
├── .htaccess                     Schutznetz: sperrt config.json/*.py/data per HTTP
├── static/
├── flask_templates/
├── data/                         Logs (muss beschreibbar sein, wird bei Bedarf angelegt)
└── php/                          ← DocumentRoot der Subdomain
    ├── .htaccess
    ├── index.php
    ├── config.php
    ├── db.php
    ├── logger.php
    └── templates/
```

### Einrichtung

1. Ganzes Verzeichnis `lane_counter/24h-Schwimmen-main/` nach `/home/www/lanecounter` übertragen (nicht nur `php/`).
2. In der Strato-Verwaltung die Subdomain `lanecounter.stups.eu` auf den Ordner `/home/www/lanecounter/php` zeigen lassen (DocumentRoot = `php/`, **nicht** der Projektstamm).
3. PHP-Version 8.1+ mit `pdo_mysql` aktivieren, SSL für die Subdomain einschalten.
4. In `config.json` die **gemeinsame** Datenbank eintragen (dieselben Werte wie auf CheckDeck):
   `db_host=<STRATO_DB_HOST>`, `db_name=<STRATO_DB_NAME>`, `db_user=CHANGE_ME_DB_USER`, `db_pass=<STRATO_DB_PASS>`.
5. `data/` anlegen und beschreibbar machen (der Logger erzeugt es sonst selbst per `mkdir`).
6. Subdomain einmal aufrufen: `init_db()` legt `benutzer`, `clients`, `schwimmer`, `actions` an.
7. Login `<DEFAULT_ADMIN_USER>` / `<DEFAULT_ADMIN_PASS>` und Passwort sofort ändern.

### Brücke (CheckDeck → LaneCounter)

In `/home/www/testing_app/config/.env` dieselben Zugangsdaten der gemeinsamen DB hinterlegen:

```dotenv
LC_DB_USER=CHANGE_ME_DB_USER
LC_DB_PASS=CHANGE_ME_STRONG_PASSWORD
```

Danach:
1. `storage/` in `/home/www/testing_app` muss beschreibbar sein (Marker-/Sperrdatei der Brücke).
2. Schema prüfen: Die Bindungstabelle `lc_bindung` (inkl. Spalte `letzte_action_id`), die Spalte `teilnehmer.geschwommene_bahnen` (Bahnen-Übertrag), die Tabelle `bahn_ereignisse` (Spiegel der Bahn-Ereignisse) sowie die Beispiel-Zeitfenster in `lane_timeframes` werden durch die Migration automatisch angelegt. Auf Bestandsinstallationen einmalig erzwingen: `cd /home/www/testing_app && php scripts/migrate.php --force` (Markerstand `storage/.schema_v5.migrated`).
3. Prüfen: `cd /home/www/testing_app && php scripts/diagnose.php` → Zeile `[OK] LC-Bruecke` und `[OK] Verwaiste Schwimmer-Zeilen`.
4. Testübernahme: Teilnehmer in CheckDeck als bezahlt markieren **und** Startnummer zuweisen → danach in `lanecounter.stups.eu/v2` sichtbar.
5. Nummernwechsel testen: Startnummer freigeben und dieselbe Nummer einem anderen Teilnehmer zuweisen → die Bahnen in der Zeitnahme müssen auf 0 stehen.
6. Bahnen-Übertrag testen: Einem Teilnehmer eine Nummer zuweisen, im LaneCounter einige Bahnen zählen lassen, dann die Nummer freigeben → `teilnehmer.geschwommene_bahnen` des Teilnehmers muss sofort den gezählten Stand enthalten (`SELECT id, geschwommene_bahnen FROM teilnehmer WHERE id = …`). Weist man demselben Teilnehmer anschließend eine neue Nummer zu, muss die neue `schwimmer`-Zeile mit diesem Stand starten (z. B. 21 Bahnen).
7. Bahn-Ereignisse je Zeitfenster testen: Einem Teilnehmer eine Nummer zuweisen, im LaneCounter einige Bahnen zählen lassen, dann die Brücke laufen lassen (`php scripts/lc_bridge.php`) → `bahn_ereignisse` enthält je Bahn eine Zeile mit lokalem `zeitstempel` und `quelle_action_id`; die Nummer erneut zählen und abermals laufen lassen → keine Doppelzeilen (Eindeutigkeit von `quelle_action_id`). Im Admin-Dialog des Teilnehmers muss die Tabelle „Bahnen je Zeitfenster“ die Bahnen dem passenden `lane_timeframes`-Fenster zuordnen (vorher in `timeframes.php` auf das echte Veranstaltungsdatum setzen, da das Beispiel-Fenster nur die Uhrzeiten abbildet).
8. Manueller Brückenlauf bei Bedarf: `php scripts/lc_bridge.php` oder über die Seite `bridge.php` (Status, Sofort-Abgleich, Aufräumen harmloser Zeilen).

### Sicherheitschecks LaneCounter

Auf `lanecounter.stups.eu` dürfen nicht erreichbar sein:

- `/config.json`
- `/.git/config`
- `/data/serverlog_php.log`

## Abnahme

Ein Deployment gilt als sauber, wenn:

1. die Subdomain nur `/home/www/testing` ausliefert,
2. interne Seiten per Basic-Auth und App-Login geschützt sind,
3. Registrierung, Admin, Startnummern, Zeitfenster, Export und Dashboard funktionieren,
4. keine sensiblen Dateien aus `/home/www/testing_app` per HTTP erreichbar sind,
5. CLI-Skripte per SSH in `/home/www/testing_app` sauber laufen,
6. `lanecounter.stups.eu` nur aus `/home/www/lanecounter/php` ausliefert und `/config.json` mit 403 antwortet.
