# Check Deck – Technische Referenz

> **Projekt:** Check Deck – Event- und Teilnehmerverwaltung für das 24h-Schwimmen der DLRG Sankt Augustin e.V.
> **Stack:** PHP ≥ 8.2 (`declare(strict_types=1)`, PSR-12) · MySQL/MariaDB (PDO, `pdo_mysql`) · Vanilla JS (Zero-CDN)
> **Betrieb:** VPS (Debian 12, nginx + PHP-FPM (Sury bzw. CloudPanel) + MariaDB) mit Split-Webroot und 5-User-Datenbankmodell; historisch auch Strato-Webspace.
> **Stand der Doku:** automatisch aus dem Quellcode abgeleitet. Alle Angaben stammen aus `live_app/`, `live_web/`, `deploy/vps/`, `setup.sql` und den `@doc-*`-, PHPDoc- und JSDoc-Blöcken.
> **Hinweis:** Diese Referenz enthält ausschließlich Platzhalter. Sie enthält bewusst **keine** echten Zugangsdaten, Hosts, Personen- oder Kontaktdaten.

**Inhaltsverzeichnis**

1. [Architektur & Schnittstellen](#1-architektur--schnittstellen)
2. [Datenbank-Schema](#2-datenbank-schema)
3. [Routen-, AJAX- & API-Referenz](#3-routen--ajax--api-referenz)
4. [Modul- & Funktions-Referenz](#4-modul--funktions-referenz)
5. [Betrieb, Konfiguration, CLI & Doku-Lücken](#5-betrieb-konfiguration-cli--doku-lücken)

---

## 1. Architektur & Schnittstellen

### 1.1 Split-Webroot

Check Deck trennt strikt zwischen einem öffentlichen Webroot und privatem Anwendungscode.

```
live_web/                     ← öffentlicher Webroot (DocumentRoot)
├─ _bootstrap.php             ← Loader: app_private_root() / app_require_private()
├─ index.php, admin.php, …    ← Proxy-Wrapper (nur Include + Delegation)
├─ dashboard/                 ← Wrapper für Dashboard/Kiosk/JSON
├─ assets/                    ← CSS, JS, Bilder (Single Source of Truth)
├─ static/                    ← lokale Drittanbieter-Bibliotheken (Zero-CDN)
└─ .htaccess                  ← HTTPS, Security-Header, CSP, Datei-Sperren

live_app/                     ← privat (nicht über HTTP erreichbar)
├─ index.php, admin.php, …    ← eigentliche Logik / Templates
├─ includes/                  ← Module (auth, registration, analytics, bridge, …)
├─ config/                    ← .env, .env.example, event.php, http/.htpasswd
├─ scripts/                   ← CLI-Skripte (migrate, backup, …)
├─ dashboard/                 ← Dashboard-Logik
├─ storage/                   ← Logs, Backups, Session- und Cache-Dateien
└─ .htaccess                  ← „Require all denied"
```

**Ablauf eines Aufrufs:** Der öffentliche Wrapper (z. B. `live_web/admin.php`) bindet `live_web/_bootstrap.php` ein. `app_private_root()` lokalisiert das private Wurzelverzeichnis (zuerst über die Umgebungsvariable `APP_PRIVATE_ROOT`, danach über bekannte Kandidatenpfade), `app_require_private()` lädt die zugehörige private Datei aus `live_app/`. Fehlt die Datei oder die Wurzel, antwortet der Loader mit HTTP 500 und Klartextmeldung (kein Stacktrace).

Bekannte Wrapper-Routen (Auswahl): `index.php`, `admin.php`, `numbers.php`, `export.php`, `timeframes.php`, `bridge.php`, `devops.php`, `impressum.php`, `eventlifkiosk.php` sowie `dashboard/{dashboard,eventlifkiosk,json_live}.php`. Jeder Wrapper ist ein reiner `entrypoint-proxy` ohne eigene Geschäftslogik.

**VPS-Pfade (Split-Webroot):** Auf dem VPS liegt der öffentliche Webroot unter `/var/www/checkdeck/live_web` (DocumentRoot), der private Code unter `/var/www/checkdeck/live_app`. nginx reicht das private Wurzelverzeichnis über `fastcgi_param APP_PRIVATE_ROOT /var/www/checkdeck/live_app` an PHP weiter. Der LaneCounter läuft parallel unter `/var/www/lanecounter` mit dem Webroot `/var/www/lanecounter/php` (siehe 5.1).

### 1.2 Asset-Struktur

- **Single Source of Truth:** Alle Styles, Skripte und Bilder liegen ausschließlich in `live_web/assets/` und `live_web/static/`. Es gibt keine Kopien unter `live_app/`.
- **CSS (`live_web/assets/`):** `style.css`, `admin.css`, `numbers.css`, `timeframes.css`, `export.css`, `dashboard.css`, `event_live.css`, `json_live.css`, `bridge.css`, `bug-report.css`, `devops.css`.
- **JS (`live_web/assets/`):** `app.js` (globale Helfer, u. a. `window.appFetchJson`), `admin.js`, `numbers.js`, `timeframes.js`, `export.js`, `dashboard.js`, `event_live.js`, `json_live.js`, `devops.js`, `registration_qr.js`, `admin-sidebar-init.js`, `theme-init.js`, `theme-toggle.js`.
- **Lokale Bibliotheken (`live_web/static/`):** `qrcode.min.js` (QR-Erzeugung), `html5-qrcode.min.js` (QR-Scan per Kamera). Keine CDN-, Font- oder Tracker-Abhängigkeit (Zero-CDN), CSP `default-src 'self'`.
- **Cache-Busting:** `app_asset_version()` erzeugt pro Asset eine Versionskennung aus dem Änderungszeitpunkt; `app_asset_real_path()` findet die real vorhandene Datei.

### 1.3 LaneCounter-Integration

Check Deck und der LaneCounter (Bahn-Zählung) laufen auf demselben Server und teilen sich **eine gemeinsame MySQL-Datenbank** (`dlrg_schwimmen`). Es gibt keine HTTP-Schnittstelle zwischen den Anwendungen; der Datenaustausch läuft ausschließlich über Tabellen (Detail-Spezifikation: `docs/SCHNITTSTELLE_LANECOUNTER.md`).

**Datenbankbenutzer (Least Privilege, VPS):** Beide Anwendungen greifen mit **getrennten, minimal berechtigten DB-Benutzern** auf dieselbe Datenbank zu (angelegt über `deploy/vps/setup_db_users.sql`; alle `@'127.0.0.1'`):

| Benutzer | Verwendung | Ablage der Zugangsdaten | Rechte (Kurzfassung) |
|---|---|---|---|
| `cd_app` | Check Deck Anwendung | `.env` (`DB_USER`/`DB_PASS`) | CRUD auf `teilnehmer`, `teams`, `startnummern`, `users`, `lane_timeframes`, `access_tokens`, `webauthn_credentials`; `bahn_ereignisse` SELECT/INSERT/UPDATE; `audit_log` SELECT/INSERT/DELETE/DROP; **kein** Zugriff auf `schwimmer`/`actions`/`lc_bindung` |
| `cd_bridge` | Brücke Check Deck ↔ LaneCounter | `.env` (`LC_DB_USER`/`LC_DB_PASS`) | `SELECT` auf `teilnehmer`, `actions`, `bahn_ereignisse`; CRUD auf `schwimmer` und `lc_bindung` |
| `lc_app` | LaneCounter Anwendung | `config.json` | CRUD auf `benutzer`, `clients`, `schwimmer`, `actions` |
| `cd_migrator` | CLI-Migration/DSGVO (nur CLI) | nicht in `.env` | `ALL PRIVILEGES` innerhalb `dlrg_schwimmen` |
| `cd_backup` | Backup-Cron | inline in der Cron-Datei | `SELECT`, `LOCK TABLES` |

**Historischer Webspace:** In der früheren Strato-Webspace-Umgebung teilten sich beide Anwendungen **einen** gemeinsamen DB-Benutzer (`LC_DB_USER` = `DB_USER`). Auf dem VPS gilt das oben beschriebene Rechtetrennungsmodell (siehe 5.1).

**Beteiligte Tabellen**

| Tabelle | Herkunft | Rolle in der Integration |
|---|---|---|
| `teilnehmer` | Check Deck | Soll-Quelle: bezahlte Teilnehmer mit Startnummer |
| `schwimmer` | LaneCounter | Ziel: Zähl-Zeile je Startnummer (`nummer`, `vorname`, `nachname`, `bahnanzahl`, `strecke`, `auf_bahn`, `aktiv`, …) |
| `actions` | LaneCounter | Ereignisprotokoll aller Bahn-Aktionen (`id`, `kommando`, `parameter`, `zeitstempel`); relevant sind `kommando = 'ADD'` |
| `lc_bindung` | Check Deck | Bindungs-/Wasserzeichentabelle: `nummer` ↔ `teilnehmer_id` plus `letzte_action_id` |
| `bahn_ereignisse` | Check Deck | dauerhafter, personenbezogener Spiegel der ADD-Ereignisse (Urkundengrundlage je Zeitfenster) |

**Brücke (`live_app/includes/lc_bridge.php`, CLI/cron: `live_app/scripts/lc_bridge.php`)**

- `lc_bridge_sync()` gleicht das **Soll** (alle bezahlten Teilnehmer mit `startnummer > 0`) mit dem **Ist** (`schwimmer`) ab und pflegt `lc_bindung`. `startnummer` ist durch `uniq_teilnehmer_startnummer` eindeutig, daher gehört jede Nummer höchstens einem Teilnehmer.
- **Anlegen/Übernehmen:** Fehlt eine Bindung, wird die `schwimmer`-Zeile neu angelegt oder eine bereits vom Zähler erzeugte Zeile übernommen (deren Live-Felder `bahnanzahl`/`strecke`/`auf_bahn`/`aktiv` bleiben dabei erhalten).
- **Nummernwechsel:** Wechselt eine Nummer zu einem anderen Teilnehmer, werden die Live-Felder zurückgesetzt, damit Bahnen nicht „vererbt" werden. Vor dem Reset wird zwingend der bisherige `bahnanzahl`-Stand des Vorgängers in den Übertragsstand (Ledger) und per Rückschreib gesichert (ARCH-12). Gelingt der Rückschreib nicht, wird der Wechsel in diesem Lauf ausgelassen.
- **Freigabe/Zahlung entzogen:** Fällt eine Nummer aus dem Soll, wird ihre `schwimmer`-Zeile entfernt und ihr `bahnanzahl`-Stand nach `teilnehmer.geschwommene_bahnen` übertragen (Rückschreib über die **CheckDeck-Verbindung** `cd_app`, Überschreiben statt Addieren). Schlägt der Rückschreib fehl, bleibt die Nummer gebunden und wird im nächsten Lauf erneut versucht — kein Bahnenverlust.
- **Ereignis-Spiegel:** `actions`-`ADD`-Ereignisse werden **vor** dem Bindungsabgleich personenbezogen nach `bahn_ereignisse` gespiegelt, damit jede Bahn noch ihrem bisherigen Inhaber zugeordnet wird. Zeitstempel (UTC/ISO-8601, erzeugt per `new Date().toISOString()`) werden in `Europe/Berlin` (`LC_BRIDGE_TZ`) umgerechnet. Die `actions` werden in 500er-Chunks gelesen (RAM-Schonung im 1-GB-VPS).
- **Wasserzeichen:** `lc_bindung.letzte_action_id` verhindert die Doppelübernahme; neue oder neu vergebene Bindungen starten mit dem aktuellen `MAX(actions.id)`, damit ein neuer Inhaber keine Bahnen des Vorgängers erbt. Nach dem Spiegeln wird je Nummer nur bis zur höchsten **erfolgreich** gespiegelten `action_id` vorgerückt; scheitert ein Ereignis (oder hat es einen unlesbaren Zeitstempel), bleibt das Wasserzeichen dieser Nummer stehen und der nächste Lauf verarbeitet es erneut — idempotent über das UNIQUE `bahn_ereignisse.quelle_action_id` (`INSERT ... ON DUPLICATE KEY UPDATE`).
- **Konfiguration:** Zugangsdaten kommen aus `LC_DB_USER`/`LC_DB_PASS` (auf dem VPS `cd_bridge`). Ohne diese Werte ist die Brücke inaktiv.
- **Trigger-Politik:** Zwei Wege — (a) **Cron** jede Minute (`flock -n` auf `storage/.lc_bridge.lock`, das mit dem Web-Trigger dieselbe Sperrdatei nutzt) und (b) gedrosselter Hintergrundlauf `lc_bridge_maybe_run()` (`LC_BRIDGE_INTERVAL_S`, Default 60 s) **nur im authentifizierten Admin-/Dashboard-Kontext** — nie bei öffentlichen Seitenaufrufen. `lc_bridge_run_now()` erzwingt einen Lauf (Verwaltungsseite `bridge.php`). Fehler werden protokolliert, nicht nach außen gereicht.

**Datenfluss (Kurzform)**

```
Kasse (admin.php) ── mark_paid ─▶ teilnehmer (bezahlt, startnummer)
                                      │
   Cron (jede Minute) bzw. lc_bridge_maybe_run() [nur authentifiziert]
                          lc_bridge_sync()
                                      ▼
                     schwimmer (LaneCounter) + lc_bindung
                                      │
            LaneCounter zählt Bahnen ──▶ actions (ADD)
                                      ▼
                    bahn_ereignisse ──▶ Dashboard/Kiosk (dashboard, json_live)
```

### 1.4 Sicherheitsfundament (Querschnitt)

- Jede private Route bindet `includes/db_connect.php` (lädt `includes/security_bootstrap.php`, Session-Härtung, Session-Pfad, PDO).
- Gemeinsame Helfer: `auth_can()` (Deny-by-Default), `csrf_token_get()`/`csrf_token_verify()`, `app_require_post()`, `app_json_response()` (JSON + Status + `never`), `escape()`, `app_csv_safe()`, `app_log_error()`.
- Fehler werden in Produktion nie im Klartext ausgeliefert; Details gehen in `storage/logs/app-error.log`.
- **HTTP-Härtung:** Auf dem VPS übernimmt nginx die Header (HTTPS-Redirect, CSP Zero-CDN, `X-Frame-Options: SAMEORIGIN`, `nosniff`, HSTS, `Permissions-Policy`), ergänzt um Zugriffssperren für Dotfiles und `.sql/.env/.ini/.log/.py/.sh/.md/.json` u. a. (`deploy/vps/nginx-checkdeck.conf`). Auf Apache/Webspace spiegelt die Datei `live_web/.htaccess` dieselben Regeln.

### 1.5 Dev-Ops-Konsole / Kill-Switch (nur Entwicklungsbetrieb)

Die Dev-Ops-Konsole ist ein **reines Werkzeug für Test-/Entwicklungsumgebungen**. Sie sichert und leert die Datenbank („Kill-Switch"), setzt Benutzer zurück, erzeugt Übungsdaten und führt eine 24h-Event-Simulation aus. Alle destruktiven Funktionen sind **Fail-Closed** und werden nur bei aktivem Entwicklungsmodus sowie für die Rolle `admin` ausgeführt.

**Bestandteile (Split-Webroot-konform):**

| Baustein | Pfad | Rolle |
|---|---|---|
| Öffentlicher Wrapper | `live_web/devops.php` | `entrypoint-proxy`, delegiert per `app_require_private('devops.php')` |
| Seitencontroller | `live_app/devops.php` | Web-UI (Gate: Login + `role === 'admin'`, spiegelt `devops_is_enabled()`), bedient AJAX zuerst |
| Endpunkte | `live_app/includes/admin_devops_endpoints.php` | Modulares `admin_*_endpoints.php`-Muster, `admin_handle_devops_ajax()` gibt `bool` zurück |
| Bibliothek | `live_app/includes/devops_lib.php` | Backup/Wipe/Reset/Stats/Konsistenz/Journal/Report, `devops_is_enabled()` |
| CLI-Orchestrator | `live_app/scripts/devops.php` | Subkommandos `reset-users`, `wipe`, `seed`, `simulate`, `backup`, `report`, `help` |
| Frontend | `live_web/assets/devops.js`, `live_web/assets/devops.css` | Vanilla JS (Zero-CDN) über `window.appFetchJson`, Job-Beobachtung |

**Zugriffs- und Sicherheitsmodell:**

- **Gate 1 – Modus:** `devops_is_enabled()` prüft `app_security_is_dev()` bzw. `APP_ENV ∈ {development, dev, local}`. Ist der Modus nicht aktiv, zeigt die Seite einen Sperrhinweis („Gesperrt … Fail-Closed") und alle schreibenden Aktionen bleiben gesperrt.
- **Gate 2 – Rolle:** `role === 'admin'`. Nur die rein lesenden Statusaktionen (`devops_status`, `devops_report`) sind per GET erlaubt; `devops_job_tail` (liest Job-Logs) sowie alle ändernden Aktionen verlangen `POST` (`app_require_post()`), einen gültigen `csrf_token` (`csrf_token_verify()`) und den Entwicklungsmodus (SEC-04).
- **Menüzugang:** Der „Dev-Ops"-Knopf erscheint in `live_app/admin.php` nur, wenn `$is_logged_in && $role === 'admin' && devops_is_enabled()`; er öffnet `devops.php` in einem neuen Tab/Frame.
- **Kein Klartext-Secret im Code (SEC-02):** Das Standard-Adminpasswort für den Benutzer-Reset kommt aus der `.env` (`DEVOPS_DEFAULT_ADMIN_PASS`), sonst interaktiv über STDIN (CLI) bzw. Formularfeld (Web). Ohne Passwort kein Konto (Fail-Closed).
- **Formulare nie per GET (STAB-20):** Alle vier Dev-Ops-Formulare nutzen `method="post"` und blockieren den nativen Submit per JS (`preventDefault`), damit u. a. das Passwort nie in URL/History landet.

**Datenfluss (Backup/Wipe/Seed/Simulation):**

```
devops.php ──▶ admin_handle_devops_ajax() ──▶ devops_lib.php
   │                                              │
   │  status/report (GET)                        ├─ devops_backup_database()  → storage/backups/<db>_<ts>_<tag>.sql
   │  backup/wipe/seed/simulate (POST)           ├─ devops_wipe_tables()      → TRUNCATE (FOREIGN_KEY_CHECKS=0)
   │                                              ├─ devops_reset_users()      → users (ARGON2ID/BCRYPT)
   │                                              └─ devops_run_cli_background() → proc_open(Array-Form) → scripts/devops.php
   ▼
Journal storage/logs/devops_<YYYY-MM-DD>.jsonl  +  Joblog storage/logs/devops_job_<tag>_<ts>.log
```

**Hintergrundjobs (`PERF-18`):** Backup und Kill-Switch laufen bevorzugt als entkoppelter Prozess (`devops_run_cli_background()`, `proc_open` in Array-Form, Ausgabe in `devops_job_*.log`). Die Antwort enthält `job`, `pid` und `log`; `devops.js` beobachtet den Job über `devops_job_tail` (Polling, max. 300 Zeilen). Ist `proc_open`/`exec` per `disable_functions` gesperrt (`devops_cli_available() === false`), fällt das Backup auf einen synchronen Lauf zurück bzw. die Seite verweist auf das CLI. Das Backup selbst nutzt **kein** `mysqldump`, sondern schreibt streaming-basiert in reinem PHP (`SHOW CREATE TABLE` + `INSERT`-Zeilen), damit sich das Werkzeug auch auf Webhosting ohne Shell-Rechte einsetzen lässt.

**Simulation (Zeitmodell):** `interval_ms = 60000 / (clicks-per-min × speed)`; `speed = 1` läuft in Echtzeit, höhere Werte zeitgerafft (z. B. ×360 ≈ 24 h in 4 Minuten). Es wird eine Profildatei `storage/logs/sim_profile_<ts>.json` erzeugt und das Harness `tests/lane_counter/03_event_day_simulation.php` über `TH_LC_SIM_PROFILES_FILE` gestartet.

---


## 2. Datenbank-Schema

**Quellen:** `live_app/setup.sql` (Basisschema, einmalig) und `live_app/scripts/migrate.php` (idempotente Migration inkl. Trigger) für die Check-Deck-Tabellen; `deploy/vps/lanecounter_schema.sql` für die LaneCounter-Tabellen (identische Abschrift aus `init_db()`).
`setup.sql` ist die fachliche „Single Source of Truth" der Struktur; `migrate.php` stellt dieselbe Struktur für Bestandsinstallationen her und ist zusätzlich für Audit-Trigger und Nachrüstungen zuständig. Beide Dateien sind inhaltlich synchron zu halten.
Zeichenkodierung durchgängig `utf8mb4` / `utf8mb4_unicode_ci`, Engine InnoDB (Transaktionen, FKs).

> **Dev-Ops ohne Schemaänderung:** Die Dev-Ops-Konsole legt **keine eigenen Tabellen** an. Sie arbeitet ausschließlich auf den bestehenden Check-Deck- und LaneCounter-Tabellen (siehe 1.3) und hält ihre Ergebnisse in Dateien (`storage/backups/`, `storage/logs/devops_*.jsonl`). Die von ihr zugrunde gelegten, per Whitelist geschützten Tabellennamen sind in `devops_tables()` fest hinterlegt: `core = bahn_ereignisse, lc_bindung, startnummern, teilnehmer, lane_timeframes, teams`; `users = access_tokens, webauthn_credentials, audit_log, users`; `lc = actions, schwimmer, clients, benutzer`.

### 2.1 `teams`

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `id` | INT | NOT NULL / AUTO_INCREMENT | PRIMARY KEY |
| `name` | VARCHAR(150) | NOT NULL | UNIQUE `uniq_team_name` |
| `created_at` | TIMESTAMP | NOT NULL / CURRENT_TIMESTAMP | – |

**Zweck:** Stammdaten der Mannschaften; referenziert von `teilnehmer`, `startnummern`.

### 2.2 `teilnehmer`

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `id` | INT | NOT NULL / AUTO_INCREMENT | PRIMARY KEY |
| `code` | VARCHAR(32) | NOT NULL | UNIQUE `uniq_teilnehmer_code` |
| `vorname` | VARCHAR(100) | NOT NULL | INDEX `idx_teilnehmer_name` |
| `nachname` | VARCHAR(100) | NOT NULL | INDEX `idx_teilnehmer_name` |
| `volljaehrig` | TINYINT(1) | NOT NULL | – |
| `geschlecht` | VARCHAR(20) | NOT NULL | – |
| `team_id` | INT | DEFAULT NULL | FK→`teams(id)` ON DELETE SET NULL, INDEX `idx_teilnehmer_team_id` |
| `teamname` | VARCHAR(150) | DEFAULT NULL | – |
| `teilnahmebedingungen_akzeptiert` | TINYINT(1) | NOT NULL | – |
| `dsgvo_akzeptiert` | TINYINT(1) | NOT NULL | – |
| `bild_ton_akzeptiert` | TINYINT(1) | NOT NULL | – |
| `bezahlt` | TINYINT(1) | NOT NULL / 0 | INDEX `idx_teilnehmer_bezahlt` |
| `bezahlt_am` | TIMESTAMP | NULL | – |
| `registriert_am` | TIMESTAMP | CURRENT_TIMESTAMP | INDEX `idx_teilnehmer_registriert_am` |
| `startnummer` | INT | DEFAULT NULL | UNIQUE `uniq_teilnehmer_startnummer` |
| `geschwommene_bahnen` | INT | NOT NULL / 0 | – |

**Zweck:** Kern-Tabelle aller angemeldeten Schwimmer (Stammdaten, Einwilligungen, Bezahlstatus, Startnummer, übertragener Bahnenstand).
**Migrationshinweis:** `startnummer`, `team_id`, `geschwommene_bahnen` und die Indizes `idx_teilnehmer_*`/`uniq_teilnehmer_startnummer` werden von `migrate.php` nachgerüstet, falls sie fehlen. Die Tabelle selbst muss aus `setup.sql` stammen.

### 2.3 `startnummern`

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `nummer` | INT | NOT NULL | PRIMARY KEY |
| `status` | ENUM('frei','reserviert','vergeben') | NOT NULL / 'frei' | INDEX `idx_status` |
| `reserviert_fuer` | VARCHAR(150) | DEFAULT NULL | – |
| `team_id` | INT | DEFAULT NULL | FK→`teams(id)` ON DELETE SET NULL, INDEX `idx_team_id` |
| `teilnehmer_id` | INT | DEFAULT NULL | FK→`teilnehmer(id)` ON DELETE SET NULL, INDEX `idx_teilnehmer_id` |

**Zweck:** Nummern-Pool (1–999) mit Status und Zuordnung zu Team/Teilnehmer. `migrate.php` seedet den Pool (1–999) transaktional, falls die Tabelle leer ist.

### 2.4 `lc_bindung`

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `nummer` | INT | NOT NULL | PRIMARY KEY |
| `teilnehmer_id` | INT | NOT NULL | – |
| `zeitpunkt` | TIMESTAMP | NOT NULL / CURRENT_TIMESTAMP ON UPDATE | – |
| `letzte_action_id` | INT | NOT NULL / 0 | – |

**Zweck:** Bindet eine LaneCounter-Nummer an einen Teilnehmer und dient als Wasserzeichen (`letzte_action_id`) für die Ereignis-Spiegelung.

### 2.5 `bahn_ereignisse`

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `id` | INT | NOT NULL / AUTO_INCREMENT | PRIMARY KEY |
| `teilnehmer_id` | INT | NOT NULL | FK→`teilnehmer(id)` ON DELETE CASCADE, INDEX `idx_bahn_ereignisse_teilnehmer_zeit` |
| `nummer` | INT | NOT NULL | INDEX `idx_bahn_ereignisse_nummer` |
| `zeitstempel` | DATETIME | NOT NULL | INDEX `idx_bahn_ereignisse_teilnehmer_zeit` |
| `bahnen` | INT | NOT NULL (vorzeichenbehaftet) | – |
| `quelle_action_id` | INT | NOT NULL | UNIQUE `uniq_bahn_ereignisse_quelle` |
| `created_at` | TIMESTAMP | NOT NULL / CURRENT_TIMESTAMP | – |

**Zweck:** Dauerhafter, personenbezogener Spiegel der LaneCounter-`ADD`-Ereignisse (Grundlage der Zeitfenster-Auswertung/Urkunden).

### 2.6 `users`

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `id` | INT | NOT NULL / AUTO_INCREMENT | PRIMARY KEY |
| `username` | VARCHAR(60) | NOT NULL | UNIQUE `uniq_username` |
| `password_hash` | VARCHAR(255) | NOT NULL | – |
| `role` | ENUM('admin','cashier','orga','viewer') | NOT NULL / 'viewer' | INDEX `idx_users_role` |
| `created_at` | TIMESTAMP | NOT NULL / CURRENT_TIMESTAMP | – |

**Zweck:** Benutzerkonten mit Rolle. Passwörter als Hash (ARGON2ID, Fallback BCRYPT).

### 2.7 `lane_timeframes`

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `id` | INT | NOT NULL / AUTO_INCREMENT | PRIMARY KEY |
| `name` | VARCHAR(100) | NOT NULL | – |
| `start_at` | DATETIME | NOT NULL | INDEX (siehe unten) |
| `end_at` | DATETIME | NOT NULL | INDEX (siehe unten) |
| `active` | TINYINT(1) | NOT NULL / 1 | INDEX `idx_lane_timeframes_active_sort` |
| `sort_order` | INT | NOT NULL / 0 | INDEX `idx_lane_timeframes_active_sort` |
| `created_at` | TIMESTAMP | NOT NULL / CURRENT_TIMESTAMP | – |
| `updated_at` | TIMESTAMP | NOT NULL / CURRENT_TIMESTAMP ON UPDATE | – |

**Indizes:** `idx_lane_timeframes_active_sort (active, sort_order, start_at, end_at)`, `idx_lane_timeframes_start_end (start_at, end_at)`.
**Zweck:** Zeitfenster (Schichten/Spezialzeiten) zur Live-Auswertung und als Urkundengrundlage (Bahnen je Fenster).
**Seed:** `setup.sql` fügt Beispiel-Fenster ein (`Tag1`, `Geisterstunde`, `Gute Nacht`, `Frühaufsteher`, `Tag2`) mit Datumsplatzhalter `2000-01-01/02`. Vor der Veranstaltung in `timeframes.php` auf das echte Datum/Uhrzeit verschieben. Endzeiten enden auf `:59`, damit sich Fenster nicht überlappen.

### 2.8 `access_tokens`

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `id` | INT | NOT NULL / AUTO_INCREMENT | PRIMARY KEY |
| `token_hash` | CHAR(64) | NOT NULL | UNIQUE `uniq_token_hash` |
| `description` | VARCHAR(200) | NOT NULL | – |
| `created_by` | INT | NOT NULL | FK→`users(id)` ON DELETE CASCADE, INDEX `idx_access_tokens_created_by` |
| `created_at` | TIMESTAMP | NOT NULL / CURRENT_TIMESTAMP | – |
| `expires_at` | DATETIME | NULL | – |
| `last_used_at` | DATETIME | NULL | – |
| `revoked` | TINYINT(1) | NOT NULL / 0 | – |

**Zweck:** API-/Dauerzugriffs-Tokens (nur als Hash gespeichert).

### 2.9 `webauthn_credentials`

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `id` | INT | NOT NULL / AUTO_INCREMENT | PRIMARY KEY |
| `user_id` | INT | NOT NULL | FK→`users(id)` ON DELETE CASCADE, INDEX `idx_webauthn_user_id` |
| `credential_id` | VARCHAR(512) | NOT NULL | UNIQUE `uniq_credential_id` |
| `public_key` | TEXT | NOT NULL | – |
| `name` | VARCHAR(100) | NOT NULL / '' | – |
| `sign_count` | INT UNSIGNED | NOT NULL / 0 | – |
| `created_at` | TIMESTAMP | NOT NULL / CURRENT_TIMESTAMP | – |
| `last_used_at` | DATETIME | NULL | – |

**Zweck:** Registrierte Passkeys (WebAuthn) für passwortlosen Login. `sign_count` prüft Replay-Schutz.

### 2.10 `audit_log` (nur in `migrate.php`)

| Spalte | Typ | NULL/Default | Key |
|---|---|---|---|
| `id` | BIGINT | NOT NULL / AUTO_INCREMENT | PRIMARY KEY |
| `occurred_at` | TIMESTAMP | NOT NULL / CURRENT_TIMESTAMP | INDEX `idx_audit_table_time`, `idx_audit_user_time` |
| `table_name` | VARCHAR(64) | NOT NULL | INDEX `idx_audit_table_time` |
| `action` | ENUM('INSERT','UPDATE','DELETE') | NOT NULL | – |
| `row_pk` | VARCHAR(128) | NOT NULL | – |
| `user_id` | INT | NULL | INDEX `idx_audit_user_time` |
| `username` | VARCHAR(60) | NULL | – |
| `role` | VARCHAR(20) | NULL | – |
| `old_data` | LONGTEXT | NULL | – |
| `new_data` | LONGTEXT | NULL | – |

**Zweck:** Revisionsprotokoll, wird von Audit-Triggern befüllt (siehe 2.11).

### 2.11 Audit-Trigger (nur in `migrate.php`)

Je drei Trigger (INSERT/UPDATE/DELETE) für `teilnehmer`, `startnummern` und `users` (insgesamt 9). Sie schreiben Unterschiede (`old_data`/`new_data`) nach `audit_log` und lesen den Akteur aus den Session-Variablen `@audit_user_id`, `@audit_username`, `@audit_role`.
Namen: `audit_<tabelle>_ai` / `_au` / `_ad`. Bestehende Trigger werden nur mit `--force-triggers` neu erstellt.

**Audit-Katalog (überwachte Spalten):**
- `teilnehmer`: `id, code, vorname, nachname, team_id, teamname, bezahlt, bezahlt_am, startnummer`
- `startnummern`: `nummer, status, reserviert_fuer, team_id, teilnehmer_id`
- `users`: `id, username, role, created_at`

### 2.12 Migrationsschritte (`migrate.php`, idempotent)

Marker-Datei `storage/.schema_v5.migrated`, Serialisierung über Datei-Lock `storage/.schema_v5.lock`. **DDL läuft nie in einer Transaktion** (impliziter Commit); nur der Nummern-Seed ist transaktional.

1. Basistabellen anlegen (teams, startnummern, lc_bindung, bahn_ereignisse, users, lane_timeframes, audit_log, access_tokens, webauthn_credentials). `teilnehmer` **nicht** — muss aus `setup.sql` stammen.
2. Fehlende Spalten/Indizes nachrüsten (`teilnehmer.*`, `idx_teilnehmer_*`, `idx_users_role`, `startnummern.team_id`+`idx_team_id`, `lc_bindung.letzte_action_id`, `webauthn_credentials.sign_count`, `lane_timeframes.*`).
3. Startnummern-Pool 1–999 seeden (nur wenn leer, transaktional).
4. Standard-Zeitfenster seeden (nur wenn leer).
5. Team-Backfill (Freitext-`teamname`/`reserviert_fuer` → `teams`, setzt `team_id`).
6. Team-Fremdschlüssel anlegen (`fk_teilnehmer_team_id`, `fk_startnummern_team_id`, ON DELETE SET NULL).
7. Legacy-Spalten entfernen (`browser_agent`, `ip_adresse`, `audit_log.ip_hash`, `audit_log.ua_hash`).
8. Unique-Startnummer erzwingen (`uniq_teilnehmer_startnummer`, bereinigt 0/Dubletten).
9. Startnummern-Konsistenz reparieren (`teilnehmer` ist führend).
10. Audit-Trigger anlegen (`--force-triggers` erzwingt Neuanlage).

Optionen: `--force` (auch bei vorhandenem Marker), `--force-triggers` (Trigger neu). Exit-Codes: `0` Erfolg/übersprungen, `1` Fehler, `2` unbekannte Option.

### 2.13 LaneCounter-Tabellen (gemeinsame Datenbank)

Diese Tabellen gehören dem LaneCounter und liegen in derselben Datenbank. Auf dem VPS werden sie einmalig über `deploy/vps/lanecounter_schema.sql` (identische Abschrift von `init_db()` aus `php/db.php`) vorab angelegt; im Requestpfad legt LaneCounter sie nur noch idempotent per `CREATE TABLE IF NOT EXISTS` an.

| Tabelle | Zweck | Kernspalten |
|---|---|---|
| `benutzer` | LaneCounter-Bediener | `id`, `name`, `benutzername` (UNIQUE), `passwort`, `admin` |
| `clients` | Zähler-Clients | `id`, `ip`, `benutzer_id` (FK→`benutzer`), `zeitpunkt_letzte_aktion` |
| `schwimmer` | Live-Zähl-Zeile je Startnummer | `nummer` (PK), `erstellt_von_client_id` (FK→`clients`, nullable), `vorname`, `nachname`, `istKind`, `gruppe`, `bahnanzahl`, `strecke`, `auf_bahn`, `aktiv` |
| `actions` | Ereignisprotokoll | `id` (PK, AUTO_INCREMENT), `benutzer_id` (FK), `client_id` (FK), `zeitstempel`, `kommando`, `parameter` |

Hinweise: In `schwimmer.erstellt_von_client_id` muss bei fehlendem Client **`NULL`** (nicht `0`) geschrieben werden (FK). `actions.parameter` trägt bei `kommando = 'ADD'` den JSON-Text `[nummer, anzahl, bahnnr]` (Bahnenzahl vorzeichenbehaftet, Rücknahmen als `-1`).

---

## 3. Routen-, AJAX- & API-Referenz

**Konventionen:** Schreibende Endpunkte sind strikt `POST` + CSRF (`csrf_token_verify`). AJAX-Handler in `includes/admin_*_endpoints.php` werden über `$_GET['ajax_action']` (GET) bzw. `$_POST['ajax_action']` (POST) dispatcht, prüfen `auth_can()` und antworten über `app_json_response()`. READ = `GET/Lesen`, WRITE = `POST/ändern`.

### 3.1 Öffentliche Wrapper (`live_web/`)

Alle delegieren per `app_require_private()` an die korrespondierende Datei in `live_app/`.

| Wrapper | Delegiert an | Zugriff |
|---|---|---|
| `live_web/index.php` | `live_app/index.php` | öffentlich |
| `live_web/admin.php` | `live_app/admin.php` | Anmeldung erforderlich |
| `live_web/numbers.php` | `live_app/numbers.php` | `numbers.read` |
| `live_web/export.php` | `live_app/export.php` | `exports.participants` |
| `live_web/timeframes.php` | `live_app/timeframes.php` | `timeframes.manage` |
| `live_web/bridge.php` | `live_app/bridge.php` | `participants.edit` |
| `live_web/devops.php` | `live_app/devops.php` | `admin` + Entwicklungsmodus |
| `live_web/impressum.php` | `live_app/impressum.php` | öffentlich |
| `live_web/eventlifkiosk.php` | `live_app/dashboard/eventlifkiosk.php` | `participants.read` |
| `live_web/dashboard/dashboard.php` | `live_app/dashboard/dashboard.php` | `participants.read` |
| `live_web/dashboard/eventlifkiosk.php` | `live_app/dashboard/eventlifkiosk.php` | `participants.read` |
| `live_web/dashboard/json_live.php` | `live_app/dashboard/json_live.php` | `participants.read` |

Hinweis: Die Kiosk-Wrapper delegieren an `live_app/dashboard/eventlifkiosk.php`, das seinerseits die kanonische Datei `live_app/dashboard/event_live.php` per `require` rendert.

### 3.2 `live_app/index.php` — Voranmeldung (öffentlich)

| Route | Methode | Aktion/Parameter | Antwort | Fehler |
|---|---|---|---|---|
| Formular anzeigen | GET | – | HTML (Formular + Teamliste) | – |
| Teilnehmer anlegen | POST | `vorname`, `nachname`, `volljaehrig`, `geschlecht`, `team_select`, `new_team`, `teilnahmebedingungen`, `dsgvo`, `bildton`, `csrf_token` | HTML-Erfolgsseite (Name, Team, Bezahl-Code, QR) | CSRF-Fehler, Validierungsfehler aus `registration_create_participant()` |

### 3.3 `live_app/admin.php` — Admin-Controller

**Formularaktionen (POST → HTML)**

| Aktion/Erkennung | Berechtigung | Parameter | Fehler (Auswahl) |
|---|---|---|---|
| Logout (`action=logout`) | eingeloggt | `csrf_token` | – |
| Login (`login_username`, `login_password`) | öffentlich (ausgeloggt) | `csrf_token` | CSRF, „Benutzername oder Passwort ist falsch.", Throttling |
| Recovery-Login (Setup-Modus) | öffentlich | `password`, `csrf_token` | Lockout, falsches Passwort |
| `user_action=create_user` | `users.manage` | `new_username`, `new_password`, `new_role` | Duplikat, Validierung |
| `user_action=update_role` | `users.manage` | `user_id`, `role` | Letzter-Admin-Schutz |
| `user_action=update_password` | `users.manage` | `user_id`, `password` | Validierung |
| `user_action=delete_user` | `users.manage` | `user_id` | Letzter-Admin-Schutz |
| `token_action=generate_token` | `users.manage` | `token_description` | – (Anzeige einmalig) |
| `token_action=revoke_token` | `users.manage` | `token_id` | ungültige ID |
| `profile_action=change_password` | eingeloggt | `current_password`, `new_password`, `new_password_confirm` | falsches PW, Richtlinie |
| `profile_action=update_profile` | eingeloggt (+`users.manage` für Rolle) | `profile_username`, `profile_role` | Letzter-Admin-Schutz |
| `team_action=create_team` | `teams.manage` | `team_name` | Duplikat |
| `participant_action=create` | `participants.create` | `vorname`, `nachname`, `volljaehrig`, `geschlecht`, `team_select`, `new_team`, `teamname` | Validierung |
| `mark_paid` (Formular) | `payments.mark` + `numbers.assign` | `code` | ungültiger Code, bereits bezahlt |
| Code-Suche `?code=` | eingeloggt | `code` (GET) | nicht gefunden |

**AJAX-Dispatcher:** `admin_handle_webauthn_ajax()`, `admin_handle_audit_ajax()`, `admin_handle_cashier_ajax()`, `admin_handle_participant_ajax()`, `admin_handle_team_ajax()` (alle JSON über `app_json_response`).

### 3.4 WebAuthn — `includes/admin_webauthn_endpoints.php`

Dispatch über `$_POST['webauthn_action']` (bewusst nicht `ajax_action`, damit Ausgeloggte erreichbar bleiben).

| Aktion | Methode | Berechtigung | Parameter | Antwort | Fehlercodes |
|---|---|---|---|---|---|
| `login_challenge` | POST | ausgeloggt | `username`, `csrf_token` | `{success, challenge, rpId, allowCredentials[], userVerification}` | 400/403/429/500 |
| `login` | POST | ausgeloggt | `credential_id`, `client_data_json`, `authenticator_data`, `signature` | `{success, redirect}` | 400/403/404/429/500 |
| `register_challenge` | POST | eingeloggt | `csrf_token` | `{success, challenge, rp, user, pubKeyCredParams, …}` | 400/403 |
| `register` | POST | eingeloggt | `client_data_json`, `attestation_object`, `credential_name` | `{success, message}` | 400/403/500 |

### 3.5 Kasse — `includes/admin_cashier_endpoints.php`

| Aktion | Methode | Berechtigung | Parameter | Antwort | Fehlercodes |
|---|---|---|---|---|---|
| `search` | GET | `participants.read` | `code` | `{success, data[]}` (max 10, je `suggested_startnummer`) | 400/404 |
| `mark_paid` | POST | `payments.mark` + `numbers.assign` | `code`, `wunschnummer` | `{success, message, bezahlt_am, startnummer}` | 400/403/404/500 |
| `change_startnummer` | POST | `numbers.assign` | `code`, `neue_nummer` | `{success, message, startnummer}` | 400/403/404/500 |

### 3.6 Teilnehmer — `includes/admin_participant_endpoints.php`

| Aktion | Methode | Berechtigung | Parameter | Antwort | Fehlercodes |
|---|---|---|---|---|---|
| `participant_search` | GET | `teams.manage` | `q` | `{success, data[]}` (max 25) | 500 |
| `participant_lane_windows` | GET | `participants.read` | `id` | `{success, data}` (Bahnen je Zeitfenster) | 400/500 |
| `update_participant` | POST | `participants.edit` | `id`, `vorname`, `nachname`, `volljaehrig`, `geschlecht`, `team_select`, `new_team`, `teamname` | `{success, data{…}}` | 400/403/404/500 |
| `delete_participant` | POST | `role === 'admin'` | `id` | `{success, deleted_id}` | 400/403/404/500 |

### 3.7 Teams — `includes/admin_team_endpoints.php`

| Aktion | Methode | Berechtigung | Parameter | Antwort |
|---|---|---|---|---|
| `team_members` | GET | `teams.manage` | `team` (ID/Name) | `{success, data[]}` |
| `unassigned_participants` | GET | `teams.manage` | – | `{success, data[]}` (max 2000) |
| `team_set_member` | POST | `teams.manage` | `participant_id`, `teamname` | `{success}` |
| `team_rename` | POST | `teams.manage` | `old_teamname`, `new_teamname` | `{success, updated_members}` |
| `team_delete` | POST | `teams.manage` | `teamname` | `{success, removed_members}` |

### 3.8 Audit — `includes/admin_audit_endpoints.php`

Gemeinsame Voraussetzung: `role === 'admin'`.

| Aktion | Methode | Parameter | Antwort | Fehlercodes |
|---|---|---|---|---|
| `audit_log` | GET | `limit` (1–200, Default 50), `before_id`, `table`, `action`, `user`, `q`, `from`, `to` | `{success, has_more, rows[], server_time}` | 403/500 |
| `audit_delete` | POST | `id`, `csrf_token` | `{success, deleted}` | 400/403/405/500 |
| `audit_clear_table` | POST | `table_name` ∈ {teilnehmer, startnummern, users}, `csrf_token` | `{success, deleted}` | 400/403/405/500 |
| `audit_clear_all` | POST | `csrf_token` | `{success, deleted}` | 403/405/500 |

### 3.9 Startnummern — `live_app/numbers.php`

Grundberechtigung `numbers.read`.

| Aktion | Methode | Berechtigung | Parameter | Fehler |
|---|---|---|---|---|
| Übersicht | GET | `numbers.read` | `standalone=1` (optional) | – |
| `action=reserve` | POST | `numbers.reserve` | `start`, `end`, `reserviert_fuer` | „Einige Nummern in diesem Bereich sind bereits reserviert oder vergeben." |
| `action=free` | POST | `numbers.unassign` | `nummer` | „Freigabe fehlgeschlagen." |
| `action=assign` | POST | `numbers.assign` | `nummer`, `t_id` | „Startnummer konnte nicht zugewiesen werden. Bitte Nummer prüfen." |

### 3.10 Zeitfenster — `live_app/timeframes.php`

Grundberechtigung `timeframes.manage` (nur `admin` via `*`).

| Aktion | Methode | Parameter | Antwort |
|---|---|---|---|
| Übersicht | GET | `edit=<id>` (optional) | HTML (Tabelle + Formular) |
| JSON-Liste | GET | `format=json`, `active` (0/1) | `{success, timeframes[]}` |
| `action=save` | POST | `id`, `name`, `start_date`, `start_time`, `end_date`, `end_time`, `active`, `sort_order` | HTML-Meldung |
| `action=delete` | POST | `id` | HTML-Meldung |
| `action=toggle` | POST | `id` | HTML-Meldung |

### 3.11 Brücke — `live_app/bridge.php`

Grundberechtigung `participants.edit`.

| Aktion | Methode | Parameter | Antwort |
|---|---|---|---|
| Status | GET | `standalone=1` (optional) | HTML-Statusübersicht (Karten: „Bezahlt + Startnr.", „Zeilen in Zeitnahme", „Gebundene Nummern", „Verwaiste Zeilen") + verwaiste Zeilen |
| `action=run` | POST | `csrf_token` | HTML-Statistik (angelegt/aktualisiert/übernommen/zurückgesetzt/entfernt/Bahnenstand übertragen/Bahn-Ereignisse gespiegelt) |
| `action=cleanup` | POST | `csrf_token` | HTML (Anzahl entfernter harmloser Zeilen ohne Bahnen) |

### 3.12 Export — `live_app/export.php`

Grundberechtigung `exports.participants`.

| Aktion | Methode | Parameter | Antwort |
|---|---|---|---|
| Export-UI | GET | `standalone=1` (optional) | HTML-Konfigurator |
| `action=preview` | GET | `source` (participants/teams/start_numbers), `columns[]`, `filters[…]`, `sort1`, `dir1`, `sort2`, `dir2` | HTML-Tabelle (max 50 Zeilen) |
| `action=export` | GET | wie `preview` | CSV-Download (UTF-8 BOM, `;`-getrennt, Formel-Injektionsschutz) |

### 3.13 Dashboard / Kiosk / Live-API

| Route | Methode | Berechtigung | Parameter | Antwort |
|---|---|---|---|---|
| `dashboard/dashboard.php` | GET | `participants.read` | – | HTML-KPI-Übersicht |
| `dashboard/event_live.php` (privat; öffentlich über `eventlifkiosk.php`) | GET | `participants.read` | `standalone=1`, `format=json` | HTML-Kiosk bzw. JSON-Übersicht |
| `dashboard/eventlifkiosk.php` | GET | `participants.read` | – | Kioskansicht (rendert `event_live.php`) |
| `dashboard/json_live.php` | GET | `participants.read` | `format=json`, `full=1` | HTML bzw. JSON; `*_full`-Toplisten nur mit `full=1` (Datensparsamkeit) |
| `impressum.php` | GET | öffentlich | – | HTML-Impressum |

### 3.14 Dev-Ops-Konsole (nur Entwicklungsmodus) — `live_app/devops.php` + `includes/admin_devops_endpoints.php`

Gemeinsame Voraussetzungen: `role === 'admin'`. Nur die rein lesenden Statusaktionen (`devops_status`, `devops_report`) sind per GET erlaubt; `devops_job_tail` (liest Job-Logs) und alle ändernden Aktionen verlangen `POST` + CSRF-Token **und** `devops_is_enabled()` (Fail-Closed, SEC-04). Dispatch über `admin_handle_devops_ajax()`; jeder Handler antwortet über `app_json_response()` und gibt `bool` zurück.

| AJAX-Aktion | Methode | Berechtigung | Parameter | Antwort |
|---|---|---|---|---|
| `devops_status` | GET | `admin` | – | `{success, enabled, cli, stats{…}, consistency{…}, critical[], server_time}` |
| `devops_report` | GET | `admin` | `since` (Y-m-d, optional) | `{success, report{generated_at, stats, consistency, critical[], journal{since,total,by_mode,errors,latest[]}}}` |
| `devops_job_tail` | POST | `admin` + CSRF | `log` (Basisname `devops_job_*.log`) | `{success, log, lines[]}` (max. 300 Zeilen) |
| `devops_backup` | POST | `admin` + Dev-Modus + CSRF | – | `{success, job, pid, log}` (Job) bzw. `{success, file, bytes, sync:true}` (Fallback) |
| `devops_wipe` | POST | `admin` + Dev-Modus + CSRF | `with_users` (0/1), `then_reset_users` (0/1) | `{success, job, pid, log}` (Job) bzw. `{success, backup_file, backup_bytes, cleared[], reset_user?, reset_ok?}` (Fallback) |
| `devops_reset_users` | POST | `admin` + Dev-Modus + CSRF | `username`, `password` (leer = `.env`), `role` | `{success, user, role}` |
| `devops_seed` | POST | `admin` + Dev-Modus + CSRF | `participants`, `teams`, `paid_ratio`, `truncate` | `{success, job, pid, log}` |
| `devops_simulate` | POST | `admin` + Dev-Modus + CSRF | `lanes`, `clicks_per_min`, `duration_h`, `speed`, `participants` | `{success, job, pid, log}` |

**Fehlercodes/Hinweise:** `403` bei fehlender admin-Rolle, fehlendem CSRF-Token oder inaktivem Entwicklungsmodus; `400` bei fehlendem/schwachem Passwort beim Reset; `404` bei unbekannter Job-Logdatei; `500` bei fehlgeschlagenem Backup/Synchron-Lauf (inkl. `cli_hint` mit dem passenden CLI-Aufruf). Beim Kill-Switch gilt strikt **Backup vor Wipe** (Fail-Closed): Scheitert das Backup, wird nicht geleert. Job-Logpfade werden über `admin_devops_job_log_path()` auf `storage/logs/` beschränkt und auf das Namensschema `devops_job_[A-Za-z0-9_-]+\.log` geprüft (Path-Traversal-Schutz).

---

## 4. Modul- & Funktions-Referenz

### 4.1 PHP-Module (`live_app/includes/`)

**`security_bootstrap.php`** — *bootstrap* · Zentrale Sicherheitsgrundlage (Logging, Fehler-Handling, Session-Härtung, Request-Guards, CSV-Schutz).

| Funktion | Signatur | Zweck |
|---|---|---|
| `app_security_env` | `(string $key, string $default = ''): string` | Umgebungswert aus `getenv`/`$_ENV` lesen |
| `app_security_is_dev` | `(): bool` | Entwicklungsmodus erkennbar? |
| `app_storage_dir` | `(string $sub = ''): string` | Absoluter Pfad im `storage/` |
| `app_log_error` | `(string $message): void` | Fehler in `storage/logs/app-error.log` |
| `app_register_error_handlers` | `(): void` | Fehler-/Exception-/Shutdown-Handler |
| `app_session_harden_ini` | `(): void` | Strikte Session-INI |
| `app_session_expire` | `(): void` | Session verwerfen + Cookie löschen |
| `app_session_enforce_timeouts` | `(): void` | Idle-/Absolut-Timeout, ID-Rotation |
| `app_enforce_request_guards` | `(): void` | Methoden-/Payload-Guards, `nosniff` |
| `app_require_post` | `(): void` | POST erzwingen |
| `app_csv_safe` | `(string $value): string` | Formel-Injektion entschärfen |
| `app_json_response` | `(array $payload, int $status = 200): never` | JSON-Antwort + Status + `exit` |

**`db_connect.php`** — *bootstrap* · Initialisiert Umgebung, Session, DB-Verbindung, Audit-Kontext und stößt im authentifizierten Admin-/Dashboard-Kontext den gedrosselten Brückenlauf an (auf öffentlichen Seiten wie `index.php` entfällt er).

| Funktion | Signatur | Zweck |
|---|---|---|
| `app_session_configured_path` | `(): ?string` | Session-Pfad aus PHP-Konfig lesen |
| `app_session_ensure_storage_dir` | `(string $path): ?string` | Session-Verzeichnis sicherstellen |
| `app_session_bootstrap_path` | `(): ?string` | Beschreibbaren Session-Pfad ermitteln |
| `safe_substr` | `($value, $start, $length = null): string` | Multibyte-sicheres Kürzen |

**`auth.php`** — *shared-library* · Authentifizierung, Rollen/Rechte, Login-Drosselung, CSRF, Passwort.

| Funktion | Signatur | Zweck |
|---|---|---|
| `csrf_token_get` | `(): string` | Session-CSRF-Token (erzeugt bei Bedarf) |
| `csrf_token_verify` | `(?string $token): bool` | Zeitkonstanter Tokenvergleich |
| `admin_is_logged_in` | `(): bool` | Admin-Session aktiv? |
| `admin_login` | `(): void` | Session als Admin markieren + ID rotieren |
| `admin_logout` | `(): void` | Session vollständig beenden |
| `auth_password_hash` | `(string $password): string` | Hash (ARGON2ID, Fallback BCRYPT) |
| `auth_role_permissions` | `(): array` | **Zentrale Rechte-Matrix** (siehe 5.6) |
| `auth_is_logged_in` | `(PDO $pdo): bool` | Angemeldet? |
| `auth_can` | `(PDO $pdo, string $permission): bool` | Berechtigung prüfen (Deny-by-Default) |
| `auth_login_with_credentials` | `(PDO $pdo, string $username, string $password): bool` | Login inkl. Sperrlogik |
| `auth_password_validate` | `(string $password): array` | Richtlinienprüfung, sammelt Fehler |

**`functions.php`** — *shared-library* · Zentrale Helfer (Ausgabe, Assets, Suche, Bug-Report).

| Funktion | Signatur | Zweck |
|---|---|---|
| `escape` | `(?string $value): string` | HTML-sichere Ausgabe (`ENT_QUOTES\|ENT_SUBSTITUTE\|ENT_HTML5`) |
| `db_escape_like` | `(string $value): string` | `LIKE`-Muster entschärfen |
| `app_asset_real_path` | `(string $relativePath): ?string` | Ersten vorhandenen Asset-Pfad finden |
| `app_asset_version` | `(string $relativePath): string` | Cache-Busting-Version aus mtime |
| `bug_report_fab` | `(): string` | Markup des schwebenden Melde-Buttons |

**`registration.php`** — *shared-library* · Teilnehmererstellung, Codes, Teams, Startnummernvergabe.

| Funktion | Signatur | Zweck |
|---|---|---|
| `push_notify_new_registration` | `(): void` | Datensparsame Benachrichtigung an konfigurierten Kanal |
| `registration_code_generate` | `(int $random_len = 9): string` | Registrierungs-/Bezahl-Code mit Prüfziffer |
| `registration_create_participant` | `(PDO $pdo, array $input): array` | Teilnehmer anlegen (Validierung, Dubletten, Team) |
| `assign_startnummer` | `(PDO $pdo, int $teilnehmer_id, ?int $team_id, int $wunschnummer = 0, bool $markPaid = false): ?int` | Startnummer vergeben (atomare Transaktion, `FOR UPDATE`) |
| `get_existing_teams` | `(PDO $pdo): array` | Teams als ID-Name-Paare |

**`live_analytics.php`** — *shared-library* · Live-Daten aus LaneCounter-Tabellen + Kennzahlen.

| Funktion | Signatur | Zweck |
|---|---|---|
| `live_load_overview` | `(?PDO $pdo = null): array` | Live-Übersicht (mit Fehler-Fallback) |
| `json_live_build_overview` | `(array $payload, ?PDO $pdo = null, string $sourceMode = 'mysql', ?string $sourcePath = null): array` | Übersichtsmodell für Dashboard/Kiosk |
| `json_live_load_lane_timeframes` | `(PDO $pdo): array` | Aktive Zeitfenster + Bahnenzählung |
| `participant_lane_windows` | `(PDO $pdo, int $teilnehmerId): array` | Bahnen je Zeitfenster eines Teilnehmers (Urkundengrundlage) |

**`lc_bridge.php`** — *library* · Übernahme bezahlter Teilnehmer + Bahn-Spiegelung (siehe 1.3).

| Funktion | Signatur | Zweck |
|---|---|---|
| `lc_bridge_env` | `(string $key): ?string` | Konfigwert lesen |
| `lc_bridge_configured` | `(): bool` | Zugangsdaten vollständig? |
| `lc_bridge_connect` | `(): PDO` | PDO-Verbindung (LC-/Brücken-Zugangsdaten `cd_bridge`) |
| `lc_bridge_table_exists` | `(PDO $pdo, string $table): bool` | Tabellenexistenz prüfen |
| `lc_bridge_column_exists` | `(PDO $pdo, string $table, string $column): bool` | Spaltenexistenz prüfen |
| `lc_bridge_parse_add` | `(string $parameter): ?array` | JSON-`parameter` (`[nummer, anzahl, bahnnr]`) → `{nummer, bahnen}`; ausgewertet werden nur Feld 0 (Nummer) und 1 (Bahnenzahl, vorzeichenbehaftet) |
| `lc_bridge_local_datetime` | `(string $raw): ?string` | UTC-Zeitstempel → lokale Ereigniszeit (`Europe/Berlin`) |
| `lc_bridge_mirror_events` | `(PDO $readPdo, PDO $writePdo, array $bindings, int $actionCeiling): int` | Neue ADD-Ereignisse personenbezogen nach `bahn_ereignisse` spiegeln (Chunk-Read, Wasserzeichen) |
| `lc_bridge_sync` | `(PDO $pdo, ?PDO $writebackPdo = null): array` | Soll/Ist-Abgleich, Bindung, Ereignis-Spiegelung, Bahnenübertrag |
| `lc_bridge_overview` | `(PDO $pdo): array` | Kennzahlen + verwaiste `schwimmer`-Zeilen |
| `lc_bridge_cleanup_harmless` | `(PDO $pdo): int` | Verwaiste Zeilen ohne Bahnen entfernen |
| `lc_bridge_paths` | `(): ?array` | Marker- und Sperrdateipfade (bzw. `null`, wenn kein Lauf zulässig) |
| `lc_bridge_maybe_run` | `(?PDO $writebackPdo = null): void` | Gedrosselter Lauf (Intervall, `flock`) |
| `lc_bridge_run_now` | `(?PDO $writebackPdo = null): void` | Erzwungener Lauf (ignoriert Drosselung) |

**`devops_lib.php`** — *library* · Zentrale Dev-Ops-Bibliothek (Kill-Switch, Backup, Reset, Seed/Simulation-Orchestrierung, Journal, Report). Bewusst dependency-frei (kein `mysqldump`/Shell-Zwang).

| Funktion | Signatur | Zweck |
|---|---|---|
| `devops_default_admin_pass` | `(): string` | Standard-Adminpasswort aus `DEVOPS_DEFAULT_ADMIN_PASS` (leer = kein Default, SEC-02) |
| `devops_is_enabled` | `(): bool` | Fail-Closed-Guard: nur im Entwicklungsmodus (`APP_ENV=development/dev/local`) |
| `devops_env` | `(string $key, string $default = ''): string` | Umgebungswert aus `getenv`/`$_ENV` |
| `devops_logs_dir` / `devops_backups_dir` | `(): string` | Privates `storage/logs` (0700) bzw. `storage/backups` (0750) sicherstellen |
| `devops_journal_path` | `(?string $date = null): string` | Tagespfad `storage/logs/devops_<Y-m-d>.jsonl` |
| `devops_journal` | `(string $mode, array $event): void` | PII-freien Vorgang als JSON-Zeile protokollieren (LOCK_EX) |
| `devops_tables` | `(PDO $pdo): array` | Vorhandene Tabellen (Whitelist) → `{core, lc, users}` |
| `devops_backup_database` | `(PDO $pdo, string $tag = 'manual'): array` | Streaming-SQL-Backup (`{ok,file,bytes,error}`), DB-Name hart validiert (SEC-14) |
| `devops_wipe_tables` | `(PDO $pdo, array $tables, bool $withUsers = false): array` | FK-sicheres `TRUNCATE` (`{ok,cleared,error}`) |
| `devops_reset_users` | `(PDO $pdo, ?string $username = null, ?string $password = null, ?string $role = null): array` | `users` zurücksetzen, Standard-Admin anlegen (ohne Passwort Fail-Closed) |
| `devops_stats` | `(PDO $pdo): array` | Kernkennzahlen (`users`, `teams`, `teilnehmer`, …) |
| `devops_consistency` | `(PDO $pdo): array` | Konsistenzprüfungen (siehe unten) |
| `devops_journal_read` | `(int $limit = 100, string $since = ''): array` | Jüngste Journal-Einträge (Limit 1–2000) |
| `devops_cli_available` | `(): bool` | Erkennt, ob `proc_open`/`exec` erlaubt sind (Hintergrundjobs) |
| `devops_run_cli_background` | `(array $args, string $tag): array` | CLI als Hintergrundjob (`proc_open`, Array-Form) → `{ok,pid,log,error}` |
| `devops_report` | `(PDO $pdo, string $since = ''): array` | Aggregierter Bericht (Stats + Konsistenz + kritische Keys + Journal) |

**Konsistenzschlüssel (`devops_consistency`):** `startnummern.vergeben_ohne_teilnehmer`, `teilnehmer.mit_nummer_ohne_eintrag`, `teilnehmer.teamname_mismatch`, `teilnehmer.dubletten_code`, `users.ohne_admin`. Als **kritisch** gelten (Wert > 0) `startnummern.vergeben_ohne_teilnehmer`, `teilnehmer.mit_nummer_ohne_eintrag`, `teilnehmer.dubletten_code`, `users.ohne_admin`.

**`admin_devops_endpoints.php`** — *helper-module* · JSON-Endpunkte der Dev-Ops-Konsole (modulares Muster).

| Funktion | Signatur | Zweck |
|---|---|---|
| `admin_devops_json_response` | `(array $payload, int $status = 200): never` | JSON-Antwort über `app_json_response()` |
| `admin_devops_current_ajax_action` | `(): string` | Aktion bestimmen (POST hat Vorrang vor URL) |
| `admin_devops_job_log_path` | `(string $name): ?string` | Job-Logpfad validieren (nur `devops_job_*.log` in `storage/logs`) |
| `admin_handle_devops_ajax` | `(PDO $pdo, array $currentUser): bool` | Zentrale Behandlung inkl. Rollen-, Modus-, Methoden- und CSRF-Prüfung |

**`webauthn.php`** — *shared-library* · Passkey-Login (CBOR/COSE-Dekodierung, Signaturprüfung).

| Funktion | Signatur | Zweck |
|---|---|---|
| `webauthn_base64url_encode` | `(string $data): string` | Base64-URL ohne Padding |
| `webauthn_cbor_decode` | `(string $data, int &$offset = 0, int $depth = 0)` | CBOR-Wert dekodieren |
| `webauthn_cose_public_key_to_pem` | `(array $coseKey): ?string` | COSE-EC2 → PEM |
| `webauthn_verify_registration` | `(string $clientDataJSON, string $attestationObject, string $expectedChallenge): ?array` | Registrierung verifizieren |
| `webauthn_verify_authentication` | `(…, int $storedSignCount = 0, int &$newSignCount = null): bool` | Anmelde-Assertion verifizieren |

**`config/event.php`** — *library* · White-Label-Konfiguration.

| Element | Signatur | Zweck |
|---|---|---|
| `app_event_config_int` | `(string $key, int $default): int` | Ganzzahlwert > 0 mit sicherem Fallback |
| `EVENT_NAME` / `ORG_NAME` | Konstante | Veranstaltungs-/Ausrichter-Name |
| `POOL_LENGTH_M` / `LANE_COUNT` | Konstante | Beckenlänge (Default 100) / Bahnanzahl (Default 3) |

### 4.2 JavaScript-Module (`live_web/assets/`)

**`app.js`** — *frontend-controller* · Globale UI-Helfer.

| Funktion | Signatur | Zweck |
|---|---|---|
| `escapeHtml` | `(str)` | HTML-Sicherung für dynamisches Markup |
| `appBack` | `(fallbackUrl?)` | Browser-Historie zurück / Fallback |
| `appFetchJson` | `(url, options?, timeoutMs?)` | JSON-Fetch mit `AbortController`-Timeout |
| `appSetupResizableTable` | `(table, options?)` | Tabellen-Spaltenbreiten (LocalStorage) |

**`admin.js`** — *frontend-controller* · Kasse, QR-Scan, Suchtreffer, Zahlungsaktionen.
**`numbers.js`** — *frontend-controller* · Startnummern.

| Funktion | Signatur | Zweck |
|---|---|---|
| `switchTab` | `(index)` | Nummernbereich umschalten |
| `applyFilter` | `()` | Filter nach Status/Suchtext/Tab |
| `openNumModal` | `(num, status, info)` | Dialog je Startnummer |
| `init` | `()` | Interaktionen verdrahten |

**`timeframes.js`** — *frontend-controller* · Zeitfenster-Tabelle.
`applyFilter()`, `applyColumnVisibility(save)`, `persistColumnWidths()`, `getColumnWidth(key)`.

**`export.js`** — *frontend-controller* · Export-Konfigurator.
`renderSelectedColumns()`, `getSelectedKeys()`, `getColumnLabel(key)`, `getCheckboxes()`.

**`dashboard.js`** — *frontend-controller* · Uhrzeit, Auto-Refresh, Online-Status.
`autoRefreshTick()`, `setOfflineState(offline)`.

**`event_live.js`** — *frontend-controller* · Kiosk-Rotation.
`fetchLatest()`, `renderCurrentSlide()`, `applyPreset(presetKey)`, `nextSlide()`, `prevSlide()`.

**`json_live.js`** — *frontend-controller* · Animierte Live-Übersicht.
`fetchLatest()`, `render(data)`, `animateValue(element, nextValue, formatter)`.

**`devops.js`** — *frontend-controller* · Dev-Ops-Konsole (Kill-Switch). Alle Aufrufe über `window.appFetchJson`; CSRF aus `#devops_csrf`.

| Funktion | Signatur | Zweck |
|---|---|---|
| `devopsRequest` | `(action, params?, isGet?)` | JSON-Anfrage an `devops.php` (GET/POST) |
| `devopsAlert` | `(type, message)` | Hinweisbox (DOM-API, kein `innerHTML` mit Serverdaten) |
| `devopsBusy` | `(el, busy)` | Doppel-Submit-Schutz |
| `devopsRenderStatus` / `refreshStatus` | `(data)` / `()` | Status/Kennzahlen aktualisieren |
| `runBackup` / `runWipe` / `runReset` | `()` | Backup, Kill-Switch (mit Bestätigung), Benutzer-Reset |
| `runSeed` / `runSimulate` | `()` | Seed- bzw. Simulations-Job starten |
| `watchJob` | `(log)` | Job-Log über `devops_job_tail` beobachten (Polling, Stop nach 2 unveränderten Läufen) |
| `loadReport` / `initDevops` | `()` | Bericht laden bzw. Handler verdrahten (`preventDefault`, STAB-20) |

UI-Flow `devops-killswitch` ist als `@doc-ui-flow`/`@doc-ui-step`/`@doc-ui-target`/`@doc-ui-result` in `devops.js` dokumentiert (Targets `#devops_backup`, `#devops_wipe`, `#devops_reset`, `#devops_joblog`).

**`registration_qr.js`** — *frontend-controller* · QR-Code der Erfolgsseite aus `data-code`.
**`admin-sidebar-init.js`** — *frontend-controller* · Sidebar-Einklappzustand (`admin_sidebar_collapsed_v1`) vor dem Render.
**`theme-init.js`** — *frontend-controller* · Farbschema vor dem Render setzen (`readStorage`, `prefersDark`).
**`theme-toggle.js`** — *frontend-controller* · Hell/Dunkel-Umschalter (`applyTheme`, `init`).

---

## 5. Betrieb, Konfiguration, CLI & Doku-Lücken

### 5.1 VPS-Betriebsmodell

Zielumgebung ist ein **Strato-Linux-VPS (Debian 12, 1 vCPU, 1 GB RAM, kein Docker)** mit LEMP-Stack:

- **Webserver:** nginx; **PHP:** PHP-FPM (Herkunft je Betriebsart: self-managed = Sury-Repo, managed = CloudPanel-eigenes Repo); **DB:** MariaDB auf `127.0.0.1:3306` (nur lokal). Die PHP-Version ist nicht fest verdrahtet: sie wird im Deploy als `PHPVER` gesetzt und über den Platzhalter `CHANGE_ME_PHPVER` in die Vorlagen eingesetzt (siehe `deploy/vps/DEPLOYMENT_CHECKLIST.md`, Abschnitt „Umgebung & PHP-Version").
- **Zwei getrennte Anwendungen, eine Datenbank:** Check Deck (`/var/www/checkdeck`, Webroot `live_web`) und LaneCounter (`/var/www/lanecounter`, Webroot `php`). Beide teilen sich die Datenbank `dlrg_schwimmen` und **einen** PHP-FPM-Socket (`/run/php/php${PHPVER}-fpm-checkdeck.sock`).
- **PHP-FPM-Tuning:** `pm.max_children = 3`, `memory_limit = 64M` im Live-Betrieb (für die mPDF-Urkundenerzeugung `export.php` nach dem Event temporär auf `256M` anheben → `reload`), `display_errors = Off`, Session-Härtung als zweites Netz, OPcache aktiv (`deploy/vps/php-fpm-tuning.conf`).
- **MariaDB-Tuning:** `innodb_buffer_pool_size = 256M`, `max_connections = 24`, kleine Per-Connection-Puffer, `bind-address = 127.0.0.1`, `default_time_zone = '+00:00'`, `utf8mb4` (`deploy/vps/mariadb-99-checkdeck.cnf`). UTC als Datenbasis ist gewollt; die lokale Umrechnung erfolgt in PHP (`lc_bridge_local_datetime`, `LC_BRIDGE_TZ = Europe/Berlin`).
- **Datenbankbenutzer (5-User-Modell):** `cd_migrator` (DDL/CLI), `cd_backup` (Backup), `cd_app` (Check Deck), `cd_bridge` (Brücke), `lc_app` (LaneCounter) — alle `@'127.0.0.1'`, angelegt über `deploy/vps/setup_db_users.sql` (siehe Rechte-Übersicht in 1.3).
- **Cron (`/etc/cron.d/checkdeck`, `0600`, `root:root`):** Brücke jede Minute (`flock -n` auf `storage/.lc_bridge.lock`); Backup täglich 03:15 als `cd_backup`; DSGVO-Bereinigung täglich 04:15 als `cd_migrator` – in der Vorlage **auskommentiert**, also erst nach dem Einkommentieren aktiv und dann zusätzlich nur bei gesetztem `PRIVACY_BAHN_RETENTION_DATUM`. Laufzeit-Logs unter `storage/logs/`.
- **Logrotation (`/etc/logrotate.d/checkdeck`):** `size 10M`, `rotate 4`, `compress`, `copytruncate`, `su www-data www-data` für `storage/logs/*.log` (10-GB-SSD-Schutz).
- **Deploy-Artefakte (`deploy/vps/`, versioniert, ohne Daten/Secrets):** `DEPLOYMENT_CHECKLIST.md`, `setup_db_users.sql`, `lanecounter_schema.sql`, `nginx-checkdeck.conf`, `nginx-lanecounter.conf`, `php-fpm-tuning.conf`, `mariadb-99-checkdeck.cnf`, `cron-checkdeck`, `logrotate-checkdeck`, `prepare-config.sh` (erzeugt aus den Vorlagen fertige Dateien mit frisch generierten Passwörtern).
- **Migration Webspace → VPS:** `.env` auf `DB_USER=cd_app` / `LC_DB_USER=cd_bridge` umstellen; LaneCounter `config.json` auf `127.0.0.1` / `lc_app`. Der frühere Webspace-Betrieb mit einem einzigen gemeinsamen DB-Benutzer gilt nicht mehr.

### 5.2 Benötigte Umgebung

- **PHP ≥ 8.2** (Produktion aktueller Patchstand; VPS je Betriebsart: self-managed 8.3 (Sury) bzw. managed 8.4 (CloudPanel); steuerbar über `PHPVER`/`CHANGE_ME_PHPVER`), Erweiterungen: `pdo_mysql`, `mbstring`, `json`, `openssl` (WebAuthn), `fileinfo` (Backup).
- **MySQL/MariaDB** mit InnoDB (Transaktionen, FKs). Zugriff ausschließlich über PDO Prepared Statements.
- **Webserver:** nginx (VPS, siehe 5.1) oder Apache mit `mod_rewrite`/`mod_headers` (Webspace, `live_web/.htaccess`). DocumentRoot = `live_web/`.
- Optional: lokale Bibliotheken unter `live_web/static/` (QR-Erzeugung/-Scan). Kein Internet/CDN nötig.
- **Kein Framework/Composer-Dependency:** `composer.json` fordert nur `php >=8.2`.

### 5.3 Konfiguration (`live_app/config/.env`, Vorlage `.env.example`)

| Schlüssel | Zweck | Platzhalter-Beispiel |
|---|---|---|
| `APP_ENV` | Laufzeitumgebung (`development`/`production`) | `production` |
| `APP_DEBUG` | Debug-Modus (Produktion: `0`) | `0` |
| `APP_ORIGIN` | Kanonische Origin (WebAuthn-Origin) | `https://checkdeck.example.org` |
| `WEBAUTHN_RP_ID` | Relying-Party-ID (Domain ohne Schema/Port; leer = aus `APP_ORIGIN` abgeleitet) | `checkdeck.example.org` |
| `DB_HOST` | MySQL-Host | `127.0.0.1` |
| `DB_NAME` | Datenbankname | `dlrg_schwimmen` |
| `DB_USER` / `DB_PASS` | Check-Deck-Zugang (VPS: `cd_app`) | `cd_app` / `CHANGE_ME` |
| `LC_DB_USER` / `LC_DB_PASS` | Brücken-Zugang (VPS: `cd_bridge`; leer = Brücke inaktiv) | `cd_bridge` / `CHANGE_ME` |
| `EVENT_NAME` / `ORG_NAME` | White-Label-Namen | `DLRG 24-Stunden-Schwimmen` / `DLRG Ortsgruppe …` |
| `POOL_LENGTH_M` / `LANE_COUNT` | Beckenlänge / Bahnanzahl (int > 0) | `100` / `3` |
| `ALLOW_SETUP_PASSWORD` | Setup-Passwort-Flow erlauben | `0` |
| `ADMIN_SETUP_PASSWORD` | Initiales Setup-Passwort | `CHANGE_ME` |
| `AUDIT_INCLUDE_REQUEST_HASHES` | Request-Hashes ins Audit-Log | `0` |
| `PRIVACY_BAHN_RETENTION_DATUM` | Aufbewahrungsdatum Bahn-Ereignisse (`YYYY-MM-DD`, leer = keine Löschung) | `2026-12-31` |
| `DEVOPS_DEFAULT_ADMIN_PASS` | Standard-Adminpasswort für den Dev-Ops-Reset (nur Entwicklung; leer = Reset verlangt Passwort, Fail-Closed) | `CHANGE_ME_MIN_12_ZEICHEN` |
| `BUG_REPORT_EMAIL` / `BUG_REPORT_ENABLED` | Empfänger / Sichtbarkeit „Bug melden" | `bugreport@example.org` / `1` |
| `APP_PRIVATE_ROOT` (Umgebungsvariable, VPS über `fastcgi_param`) | Pfad zum privaten Wurzelverzeichnis | `/var/www/checkdeck/live_app` |

Konstanten aus `config/event.php`: `EVENT_NAME`, `ORG_NAME`, `POOL_LENGTH_M` (Default 100), `LANE_COUNT` (Default 3); ungültige/fehlende Werte fallen auf die Defaults zurück. `LC_DB_USER`/`LC_DB_PASS` liegen bewusst **nicht** als separate Datei vor, sondern in derselben `.env`; LaneCounter-Zugang (`lc_app`) steht in `/var/www/lanecounter/config.json`.

### 5.4 CLI-Skripte

| Skript | Aufruf | Zweck | Exit |
|---|---|---|---|
| `scripts/migrate.php` | `php live_app/scripts/migrate.php [--force] [--force-triggers]` | Schema/Trigger idempotent herstellen (als `cd_migrator`) | 0/1/2 |
| `scripts/create_admin.php` | `php live_app/scripts/create_admin.php <benutzer> [rolle]` | Admin/Benutzer anlegen (Passwort via STDIN) | 0/1 |
| `scripts/backup.php` → `backup.php` | `DB_USER=cd_backup DB_PASS=… php live_app/backup.php` | SQL-Dump nach `storage/backups/`, Rotation 7 Tage | 0/1 |
| `scripts/diagnose.php` → `diagnose.php` | `php live_app/scripts/diagnose.php` | Betriebs-/Config-/Brücken-Check (`[OK]/[WARN]/[FAIL]`) | 0/1 |
| `scripts/privacy_cleanup.php` | `php live_app/scripts/privacy_cleanup.php [report\|cleanup]` | DSGVO-Bereinigung (Legacy-Metadaten, Bahn-Retention; `cleanup` mit DDL-Rechten als `cd_migrator`) | 0/1 |
| `scripts/lc_bridge.php` | `php live_app/scripts/lc_bridge.php` | Brücke einmalig ausführen (idempotent); im Cron jede Minute mit `flock` | 0/1 |
| `scripts/devops.php` | `php live_app/scripts/devops.php <modus> [--param=wert …]` | Dev-Ops-Orchestrator (siehe 5.4.1) | 0/1/2 |
| `seed_test_data.php` | `php live_app/seed_test_data.php [--participants=300] [--teams=20] [--paid-ratio=0.8] [--truncate]` | Testdaten (nur `APP_ENV=development`) | 0/1 |

Hinweise: CLI-Skripte sind gegen HTTP-Aufruf abgesichert (`backup.php`/`diagnose.php`/`seed_test_data.php` → 404, `scripts/lc_bridge.php` → 403, `scripts/devops.php` → 404). Sensible Eingaben kommen über STDIN, nie über Argumente. `migrate.php` setzt bei Aufruf aus der Web-Anwendung ein Auto-Run; die CLI deaktiviert dies (`APP_MIGRATION_AUTORUN_DISABLED`). Der Cron übergibt die abweichenden DB-Benutzer (`cd_backup`, `cd_migrator`) inline — der `.env`-Loader überschreibt bereits gesetzte Umgebungsvariablen bewusst nicht.

#### 5.4.1 Dev-Ops-Orchestrator (`scripts/devops.php`)

Aufruf: `php live_app/scripts/devops.php <modus> [--param=wert …]`. Exit-Codes: `0` Erfolg, `1` Fehler, `2` Guard/Setup (unbekannter Modus bzw. inaktivem Entwicklungsmodus). `help` (bzw. kein Modus) funktioniert auch ohne Datenbank. Alle Modi außer `report` verlangen `APP_ENV=development/dev/local` (Fail-Closed, sonst Exit 2).

| Modus | Parameter | Zweck |
|---|---|---|
| `reset-users` | `--user` (Default `admin`), `--role` (Default `admin`); Passwort aus `DEVOPS_DEFAULT_ADMIN_PASS` (`.env`), sonst interaktiv per STDIN – bewusst **kein** CLI-Argument (SEC-02, Shell-History-Schutz) | Alle `users` zurücksetzen und einen Standard-Admin anlegen |
| `wipe` | `--backup` (Default 1; `0` = ohne Backup), `--with-users` (0/1), `--then-reset-users` (0/1) | Kill-Switch: optional Backup, dann FK-sicheres Leeren; Fail-Closed (kein Wipe ohne erfolgreiches Backup) |
| `seed` | `--participants` (Default 300), `--teams` (Default 20), `--paid-ratio` (Default 0.8), `--truncate` (Default 1) | Übungsdaten über `seed_test_data.php` erzeugen |
| `simulate` | `--lanes`, `--clicks-per-min`, `--duration-h`, `--speed`, `--participants` (0 = kein Seed davor), `--swimmers-per-counter` (Default 4) | 24h-Event in Echtzeit/Zeitraffer über `tests/lane_counter/03_event_day_simulation.php` simulieren |
| `backup` | `--tag` (Default `manual`) | SQL-Backup ohne Datenänderung |
| `report` | `--since=YYYY-MM-DD` | Auswertungsbericht (Stats/Konsistenz/Journal) auf STDOUT; Exit 1 bei kritischen Inkonsistenzen |

**Zeitmodell Simulation:** `interval_ms = max(50, 60000 / (clicks-per-min × speed))`, `clicks_per_counter = duration_h × 60 × clicks-per-min`. `speed = 1` = Echtzeit, `speed > 1` = zeitgerafft. Es wird eine Profildatei `storage/logs/sim_profile_<ts>.json` geschrieben und als Umgebungsvariable `TH_LC_SIM_PROFILES_FILE` an das Harness übergeben (STAB-22: leerer/fehlgeschlagener Profil-Write bricht ab). Prozessaufrufe erfolgen ohne Shell als Argument-Array (`proc_open`, SEC-05).

### 5.5 Aufbewahrung, Backup & Logs

- Backups: `live_app/storage/backups/`, Dateiname `{DB_NAME}_{YYYY-MM-DD_His}.sql`, Rechte `0640`, Rotation 7 Tage (kein zusätzlicher 14-Tage-Lauf nötig).
- Logs: `live_app/storage/logs/app-error.log` sowie Cron-Logs `cron-lc_bridge.log`, `cron-backup.log`, `cron-privacy.log` (Rotation siehe 5.1).
- **Dev-Ops-Artefakte:** Backups `storage/backups/{DB_NAME}_{YYYY-MM-DD_His}_{tag}.sql` (Rechte `0640`); PII-armes JSONL-Journal `storage/logs/devops_{YYYY-MM-DD}.jsonl` (Zeilen `{ts, mode, host, actor ∈ {cli,web}, event}`); Job-Logs `storage/logs/devops_job_{tag}_{Ymd_His}.log`; Simulationsprofil `storage/logs/sim_profile_{Ymd_His}.json`. Der Bericht aggregiert Journal-Einträge (`total`, `by_mode`, `errors`) und markiert kritische Konsistenzverletzungen.
- Schema-Marker: `live_app/storage/.schema_v5.migrated`; Brücken-Marker/-Lock: `storage/.lc_bridge.last` / `storage/.lc_bridge.lock`; Live-Cache: `storage/.live_overview.cache.json`.
- `.gitignore` hält `.env`, `.htpasswd`, `storage/`, Backups (`*.sql` außer `setup.sql` und `deploy/vps/*.sql`), Logs, `lane_counter/` u. a. aus dem Repo.

### 5.6 Rechte-Matrix (`auth_role_permissions()`)

| Rolle | Berechtigungen |
|---|---|
| `admin` | `*` (alle) |
| `cashier` | `participants.read`, `payments.mark`, `numbers.assign`, `numbers.read` |
| `orga` | `participants.read`, `participants.create`, `participants.edit`, `exports.participants`, `numbers.read`, `numbers.reserve`, `numbers.assign`, `numbers.unassign`, `teams.manage` |
| `numbers` | `participants.read`, `participants.create`, `participants.edit`, `exports.participants`, `numbers.read`, `numbers.reserve`, `numbers.assign`, `numbers.unassign` |
| `viewer` | `participants.read`, `numbers.read` |

**Abgeleitete Bereichszugriffe:** Zeitfenster (`timeframes.manage`) → nur `admin`. Audit-Log und Benutzerverwaltung (`users.manage`) → nur `admin`. Teilnehmer löschen → nur `admin` (harter Rollencheck). Brücke (`participants.edit`) → `orga`/`admin`. Export (`exports.participants`) → `orga`/`admin`. Dev-Ops-Konsole (`devops.php`) → nur `admin` **und** aktiver Entwicklungsmodus (`devops_is_enabled()`), sonst Fail-Closed.

### 5.7 Offene Doku-Lücken

> Beim Doku-Lauf gefundene Abweichungen zwischen Code, Kommentaren, Schema und Deploy-Artefakten. Keine Fehlerkorrektur vorgenommen (read-only Doku-Lauf).

1. **Rolle `numbers` ohne DB-Enum:** `auth_role_permissions()` definiert fünf Rollen inkl. `numbers`, das Datenbank-Enum in `users.role` (`setup.sql` & `migrate.php`) kennt jedoch nur `admin`, `cashier`, `orga`, `viewer`. Für `numbers` gibt es keine wählbare Rolle im Benutzerformular → Widerspruch zwischen Code-Matrix und Schema. `db_connect.php` bildet `numbers` im Audit-Kontext auf `orga` ab.
2. **`admin.js` ohne `@doc-function`-Tags:** Die zentrale Kassen-/Scan-Logik (u. a. Bezahl-/Zuweisungsdialog, QR-Scan) ist nicht mit `@doc-function`/`@doc-purpose` ausgezeichnet; Abläufe mussten aus dem Code rekonstruiert werden.
3. **`app.js` – unvollständige JSDoc:** Interne Helfer (`normalizeSearchText`, `wordMatchesTerm`) haben keine `@doc-function`-Tags.
4. **`config/event.php` `@doc-file`-ID:** vorhanden, aber `@doc-kind`/`@doc-entry` beschreiben die Einbindung nur indirekt.
5. **`bridge.php`/`numbers.php` – HTML-Fehlertexte vs. JSON:** Fachliche Meldungen (z. B. „Startnummer konnte nicht zugewiesen werden. Bitte Nummer prüfen.") existieren teils redundant in PHP-Templates und JS; eine kanonische Quelle fehlt (Konsistenzrisiko bei Textänderungen).
6. **`seed_test_data.php` – Beispiel-Zugangsdaten:** Dokumentation verweist auf Testbenutzer mit Beispielpasswörtern; diese dürfen nie in Produktion verwendet werden (nur `APP_ENV=development`).
7. **`@doc-ui-*`-Tags nur teilweise vorhanden:** Für die Kassen-/Reservierungs-/Kiosk-/Brücken-Abläufe fehlen weiterhin durchgängig `@doc-ui-flow`/`@doc-ui-step`/`@doc-ui-target`/`@doc-ui-result`-Blöcke; die Ablaufdoku in `docs/BENUTZERHANDBUCH.html` wurde daher aus Template- und JS-Logik abgeleitet. **Neu:** Der Dev-Ops-Kill-Switch besitzt in `devops.js` als einziger Ablauf einen vollständigen `@doc-ui-flow devops-killswitch`-Block; auf der PHP-Template-Ebene (`live_app/devops.php`) fehlt eine korrespondierende UI-Beschreibung.
8. **Zeitfenster-Datumsplatzhalter:** Die Beispiel-Fenster (`2000-01-01/02`) sind absichtlich gesetzt, müssen aber vor jeder Veranstaltung manuell in `timeframes.php` gesetzt werden — kein Automatismus im Code.
9. **LaneCounter `init_db()` im Requestpfad:** Solange der LaneCounter `init_db()` bei jedem Request aufruft, protokolliert er mit `lc_app` (bewusst **ohne** `CREATE`) pro Aufruf einen harmlosen Rechte-Fehler, weil die Tabellen auf dem VPS bereits über `lanecounter_schema.sql` vorab angelegt wurden. Empfehlung an LaneCounter: automatische Schema-Anlage im Requestpfad abschalten.
10. **LaneCounter `erstellt_von_client_id`:** `insertOrUpdateSchwimmer()` in `php/db.php` verwendet `(int)($kwargs['erstellt_von_client_id'] ?? 0)`; der Wert `0` verletzt den Fremdschlüssel auf `clients(id)`. Empfehlung: bei fehlendem Client `NULL` statt `0` schreiben. Die Brücke selbst übergibt für ihre Zeilen bereits explizit `NULL`.
11. **Dev-Ops Antwortformen (Job vs. synchron):** `devops_backup`/`devops_wipe` liefern je nach Server (proc_open verfügbar oder gesperrt) unterschiedliche JSON-Formen (`{job,pid,log}` vs. `{file,bytes,sync}` bzw. `{cleared[],backup_file,…}`). Frontend und die `@doc-*`-Blöcke dokumentieren die Job-Variante; die synchrone Fallback-Form ist nicht explizit per `@doc-return` beschrieben (Konsistenzrisiko bei künftigen Änderungen).

---

*Ende der Technischen Referenz. Diese Datei wurde ausschließlich aus dem vorhandenen Quellcode abgeleitet; es wurden keine Quelldateien verändert.*
