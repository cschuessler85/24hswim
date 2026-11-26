# Check Deck – Technische Referenz (`TECH_REFERENCE.md`)

**Projekt:** Check Deck – Eventmanager (24-Stunden-Schwimmen)  
**Zielgruppe:** Entwicklung, Betrieb & technische Einsatzleitung  
**Laufzeit-Stack:** PHP ≥ 8.2 (Strato-Produktivziel: PHP 8.5), MySQL/MariaDB (`pdo_mysql`, InnoDB, `utf8mb4`), Apache (`mod_rewrite`, `mod_headers`), HTML5, CSS3, Vanilla JavaScript (Zero-CDN)

---

## 1. Architektur & Verzeichnisstruktur

Check Deck nutzt eine strikte **Split-Webroot-Architektur**:

* **`live_web/` (DocumentRoot):** Enthält ausschließlich dünne HTTP-Proxy-Wrapper, `.htaccess`-Regeln sowie statische Assets (`assets/`, `static/`). Alle Frontend-Assets haben hier ihre **Single Source of Truth**.
* **`live_app/` (Geschwisterordner, per `Require all denied` gesperrt):** Enthält sämtliche Geschäftslogik, Datenbankverbindungen, Konfiguration (`config/.env`, `config/event.php`), Migrationen, CLI-Skripte und Laufzeitdaten (`storage/`).

### 1.1 Öffentliche Routen (`live_web/`)

Alle öffentlichen PHP-Dateien laden `live_web/_bootstrap.php` und delegieren über `app_require_private(...)` an ihr privates Gegenstück in `live_app/`. Die private Wurzel wird über `APP_PRIVATE_ROOT` oder die Kandidaten `..`, `../live_app`, `../testing_app`, `../app` aufgelöst.

| Öffentliche Route | Privates Ziel | Auth / Berechtigung | Zweck |
| :--- | :--- | :--- | :--- |
| `/index.php` | `live_app/index.php` | Öffentlich | Teilnehmer-Voranmeldung & QR-Erfolgsseite |
| `/impressum.php` | `live_app/impressum.php` | Öffentlich | Rechtliche Hinweise / Impressum |
| `/admin.php` | `live_app/admin.php` | Session / WebAuthn | Admin-Cockpit, Kasse, Teams, Nutzer, Audit, AJAX-API |
| `/numbers.php` | `live_app/numbers.php` | `numbers.read` (+ Write-Rechte) | Startnummern-Pool 001–999 (Reservieren, Zuweisen, Freigeben) |
| `/timeframes.php` | `live_app/timeframes.php` | `timeframes.manage` | Zeitfenster-Pflege (HTML & `?format=json`) |
| `/export.php` | `live_app/export.php` | `exports.participants` | Gefilterte Vorschau (50 Zeilen) & CSV-Download |
| `/bridge.php` | `live_app/bridge.php` | `participants.edit` | Status, Sofort-Sync & Aufräumen der LaneCounter-Brücke |
| `/dashboard/dashboard.php` | `live_app/dashboard/dashboard.php` | `participants.read` | Kompaktes internes Live-Dashboard (anonymisierte Historie) |
| `/dashboard/eventlifkiosk.php` & `/eventlifkiosk.php` | `live_app/dashboard/event_live.php` | `participants.read` | Rotierendes Vollbild-Kiosk-Dashboard (`?standalone=1`, `?format=json`) |
| `/dashboard/json_live.php` | `live_app/dashboard/json_live.php` | `participants.read` | Animierte Live-Übersicht & JSON-API (`?format=json`, optional `?full=1`) |

### 1.2 Backend-Module (`live_app/includes/` & `live_app/config/`)

| Datei | Rolle & Kernfunktionen |
| :--- | :--- |
| `config/event.php` | White-Label-Konstanten `EVENT_NAME`, `ORG_NAME`, `POOL_LENGTH_M` (Default `100`), `LANE_COUNT` (Default `3`) aus `.env` |
| `includes/security_bootstrap.php` | Zentrales Sicherheitsfundament: `app_security_env()`, `app_security_is_dev()`, `app_log_error()`, `app_register_error_handlers()`, `app_session_harden_ini()`, `app_session_enforce_timeouts()`, `app_enforce_request_guards()`, `app_require_post()`, `app_csv_safe()`, `app_json_response()` |
| `includes/db_connect.php` | Kernbootstrap: gehärtete Session (`storage/sessions`, `0700`), `.env`-Loader, PDO-Verbindung (`utf8mb4`, `EMULATE_PREPARES=false`, Timeout 5 s), SQL-Audit-Variablen (`@audit_user_id`, `@audit_username`, `@audit_role`), einmaliger Migrations-Trigger (`.schema_v5.migrated`), gedrosselter Bridge-Lauf im authentifizierten Kontext |
| `includes/functions.php` | Einstiegsfassade: `escape()`, `db_escape_like()`, `app_asset_version()`, `bug_report_fab()` (Opt-in & Dev-only) sowie abwärtskompatible `require_once`-Einbindung der vier Fachmodule |
| `includes/auth.php` | CSRF (`csrf_token_get/verify`), Passwort-Policy (≥ 12 Zeichen, Klein/Groß/Zahl) & `auth_password_hash()` (`ARGON2ID`), RBAC (`auth_role_permissions()`, `auth_can()`), atomares Login-Throttling (`flock`, gehashte Schlüssel in `storage/logs/login_attempts.json`), Access-Tokens (`auth_verify_token()`), HTTP-Logout-Cookie |
| `includes/webauthn.php` | Biometrie-Login (FIDO2/WebAuthn): Base64URL, bounds- und tiefenbegrenzter CBOR-Decoder (max. Tiefe 8, max. 64 Elemente), COSE-EC2-P256→PEM, Origin-, RP-ID- und `signCount`-Prüfung |
| `includes/registration.php` | Einheitliche Teilnehmeranlage (`registration_create_participant()`), Luhn-Mod-N-Codes (Alphabet ohne `0/O/1/I`, 9+1 Zeichen), Team-Normalisierung, atomare Startnummernvergabe (`assign_startnummer()` mit `FOR UPDATE`), anonymisierte ntfy-Benachrichtigung |
| `includes/lc_bridge.php` | Synchronisation CheckDeck ↔ LaneCounter: Ereignis-Spiegel (`actions` → `bahn_ereignisse`, UTC → `Europe/Berlin`), Bindungsabgleich (`teilnehmer` → `schwimmer`, `lc_bindung`), Bahnen-Übertrag (`teilnehmer.geschwommene_bahnen`), gedrosselter Lauf (60 s, `.lc_bridge.lock`) |
| `includes/live_analytics.php` | Live-Kennzahlen aus `schwimmer`, SQL-Aggregat auf `actions` (5m/15m-Takt, letzter Klick), Zeitfenster-Aggregation aus `bahn_ereignisse` (`json_live_load_lane_timeframes()`, `participant_lane_windows()`), atomarer File-Cache (`storage/.live_overview.cache.json`, TTL 7 s) |
| `includes/admin_audit_endpoints.php` | AJAX-Handler für `audit_log`, `audit_delete`, `audit_clear_table`, `audit_clear_all` |
| `includes/admin_cashier_endpoints.php` | AJAX-Handler für `search`, `mark_paid`, `change_startnummer` |
| `includes/admin_participant_endpoints.php` | AJAX-Handler für `participant_search`, `participant_lane_windows`, `update_participant`, `delete_participant` |
| `includes/admin_team_endpoints.php` | AJAX-Handler für `team_members`, `unassigned_participants`, `team_set_member`, `team_rename`, `team_delete` |
| `includes/admin_webauthn_endpoints.php` | AJAX-Handler für `login_challenge`, `login`, `register_challenge`, `register` |

### 1.3 Frontend-Assets (`live_web/assets/` & `live_web/static/`)

* **Gemeinsame Basis:** `style.css`, `theme-init.js` (synchron im `<head>` gegen Theme-Flackern), `theme-toggle.js`, `app.js` (inkl. `window.appFetchJson`, `window.appSetupResizableTable`, Tabellen-Live-Suche, Modale, globalem Double-Submit-Schutz, `data-confirm` & `data-num-step`).
* **Seitenspezifische Paare:** `admin.css`/`admin.js`/`admin-sidebar-init.js`, `numbers.css`/`numbers.js`, `export.css`/`export.js`, `timeframes.css`/`timeframes.js`, `bridge.css`, `dashboard.css`/`dashboard.js`, `event_live.css`/`event_live.js`, `json_live.css`/`json_live.js`, `registration_qr.js`, `bug-report.css`.
* **Lokale Drittbibliotheken (Zero-CDN):** `live_web/static/qrcode.min.js` (QR-Erzeugung auf `index.php`) und `live_web/static/html5-qrcode.min.js` (QR-Scanner in `admin.php`, nur geladen bei `$is_logged_in && $can_pay`).

---

## 2. Datenbankschema & Integritätsregeln

Referenzdatei für Neuinstallationen ist **`live_app/setup.sql`**; Bestandsinstallationen werden idempotent über **`live_app/scripts/migrate.php`** nachgezogen (Marker `storage/.schema_v5.migrated`).

### 2.1 CheckDeck-Tabellen

| Tabelle | Primärschlüssel | Wichtige Spalten, Indizes & Fremdschlüssel | Zweck |
| :--- | :--- | :--- | :--- |
| `teams` | `id` | `UNIQUE(name)` | Normalisierte Teamnamen |
| `teilnehmer` | `id` | `UNIQUE(code)`, `UNIQUE(startnummer)`, `KEY(bezahlt)`, `KEY(team_id)`, `KEY(vorname, nachname)`, `KEY(registriert_am)`, `FK(team_id) → teams.id ON DELETE SET NULL`, `geschwommene_bahnen INT NOT NULL DEFAULT 0` | Stammdaten, Einwilligungen, Bezahlstatus, Bahnen-Übertrag |
| `startnummern` | `nummer` (1–999) | `status ENUM('frei','reserviert','vergeben')`, `KEY(status)`, `KEY(team_id)`, `KEY(teilnehmer_id)`, `FK(team_id) → teams.id`, `FK(teilnehmer_id) → teilnehmer.id` (je `ON DELETE SET NULL`) | Startnummern-Pool & Team-Blockreservierungen |
| `lc_bindung` | `nummer` | `teilnehmer_id`, `zeitpunkt`, `letzte_action_id` (Wasserzeichen) | Eindeutige Bindung zwischen Startnummer und Teilnehmer für die LaneCounter-Brücke |
| `bahn_ereignisse` | `id` | `UNIQUE(quelle_action_id)`, `KEY(teilnehmer_id, zeitstempel)`, `KEY(nummer)`, `FK(teilnehmer_id) → teilnehmer.id ON DELETE CASCADE` | Dauerhafter, personenbezogener Spiegel der LaneCounter-`ADD`-Ereignisse in Lokalzeit (`Europe/Berlin`) |
| `lane_timeframes` | `id` | `name`, `start_at`, `end_at` (immer `:59`), `active`, `sort_order`, `KEY(active, sort_order, start_at, end_at)` | Zeitfenster für Urkunden- und Kiosk-Auswertung |
| `users` | `id` | `UNIQUE(username)`, `password_hash`, `role ENUM('admin','cashier','orga','viewer')`, `KEY(role)` | Benutzerkonten |
| `access_tokens` | `id` | `UNIQUE(token_hash)` (SHA-256), `description`, `created_by`, `expires_at`, `last_used_at`, `revoked`, `FK(created_by) → users.id ON DELETE CASCADE` | API-Zugriffstokens (widerrufbar) |
| `webauthn_credentials` | `id` | `UNIQUE(credential_id)`, `user_id`, `public_key` (PEM), `name`, `sign_count INT UNSIGNED`, `FK(user_id) → users.id ON DELETE CASCADE` | Registrierte Biometrie-Schlüssel |
| `audit_log` | `id` (BIGINT) | `occurred_at`, `table_name`, `action`, `row_pk`, `user_id`, `username`, `role`, `old_data`, `new_data` | Änderungsprotokoll ohne Klartext-IP/User-Agent |

**Audit-Trigger (nur via `migrate.php`):** Neun `AFTER INSERT/UPDATE/DELETE`-Trigger (`audit_{teilnehmer,startnummern,users}_{ai,au,ad}`) schreiben JSON-Diffs fachlicher Kernfelder samt `@audit_user_id`/`@audit_username`/`@audit_role` in `audit_log`.

### 2.2 Gemeinsame Datenbank mit LaneCounter

CheckDeck und LaneCounter teilen sich auf Strato **eine** MySQL-Datenbank und **denselben** Datenbankbenutzer (`LC_DB_USER = DB_USER`, `LC_DB_PASS = DB_PASS`).

**Datenfluss der LaneCounter-Brücke (`lc_bridge_sync()`):**
1. **Ereignis-Spiegel (zuerst!):** Alle neuen `actions`-Einträge (`kommando = 'ADD'`) oberhalb von `lc_bindung.letzte_action_id` werden von UTC nach `Europe/Berlin` konvertiert und über `INSERT ... ON DUPLICATE KEY UPDATE` (Eindeutigkeit `quelle_action_id`) personenbezogen in `bahn_ereignisse` gespiegelt. Anschließend rückt `letzte_action_id` auf `MAX(actions.id)` vor.
2. **Bindungsabgleich (`teilnehmer` → `schwimmer`):**
   * **Soll-Menge:** Alle Zeilen aus `teilnehmer` mit `bezahlt = 1 AND startnummer > 0`.
   * **Freigabe / Zahlung entzogen:** Bisheriger `bahnanzahl`-Stand wird in `teilnehmer.geschwommene_bahnen` gesichert; Zeile wird aus `schwimmer` und `lc_bindung` entfernt.
   * **Nummernwechsel (neuer Inhaber auf bestehender Nummer):** Bisheriger Stand des Vorgängers wird gesichert; die `schwimmer`-Zeile wird hart zurückgesetzt (`bahnanzahl = Übertrag des neuen Inhabers`, `strecke = 0`, `auf_bahn = 0`, `aktiv = 0`), damit nie fremde Bahnen geerbt werden.
   * **Neuzugang / Übernahme:** Neue Zeile startet mit dem eventuellen Übertrag aus `teilnehmer.geschwommene_bahnen`; eine bereits vom Zähler angelegte ungebundene Zeile wird übernommen und addiert ihren Stand zum Übertrag.
   * **Auslöser:** Sofort nach Commit in `assign_startnummer()`, nach Freigabe (`numbers.php`) und Löschen (`delete_participant`), gedrosselt alle 60 s im authentifizierten Web-Request oder explizit über `bridge.php` / `php scripts/lc_bridge.php`.

---

## 3. Rollen-, Berechtigungs- & API-Matrix

### 3.1 Rollenmodell (`includes/auth.php`)

| Berechtigung | `admin` | `orga` | `cashier` | `viewer` |
| :--- | :---: | :---: | :---: | :---: |
| `participants.read` (Liste, Dashboard, Kiosk, Bahnen je Zeitfenster) | ✅ | ✅ | ✅ | ✅ |
| `numbers.read` (Startnummern-Übersicht) | ✅ | ✅ | ✅ | ✅ |
| `payments.mark` & `numbers.assign` (Kasse, QR-Scan, Nummer ändern) | ✅ | ✅ (nur `assign`) | ✅ | ❌ |
| `participants.create` & `participants.edit` (inkl. `bridge.php`) | ✅ | ✅ | ❌ | ❌ |
| `numbers.reserve` & `numbers.unassign` | ✅ | ✅ | ❌ | ❌ |
| `teams.manage` & `exports.participants` | ✅ | ✅ | ❌ | ❌ |
| `timeframes.manage`, `users.manage`, `delete_participant`, `audit_*` | ✅ | ❌ | ❌ | ❌ |

*(Die historische Rolle `numbers` wird automatisch auf `orga` normalisiert.)*

### 3.2 AJAX- & JSON-Endpunkte

Alle Admin-AJAX-Endpunkte laufen über `/admin.php` und liefern JSON über `app_json_response()` mit `Cache-Control: no-store` und `X-Content-Type-Options: nosniff` (Statuscodes: `200` OK, `400` Validierung, `403` Auth/CSRF, `404` Nicht gefunden, `405` Falsche Methode, `429` Gesperrt, `500` Serverfehler).

| Parameter / Route | Methode | Berechtigung | Beschreibung |
| :--- | :---: | :--- | :--- |
| `ajax_action=search&code=...` | GET | `participants.read` | Code-Präfixsuche (max. 10 Treffer inkl. `suggested_startnummer`) |
| `ajax_action=mark_paid` | POST + CSRF | `payments.mark` + `numbers.assign` | Markiert bezahlt & vergibt Startnummer atomar |
| `ajax_action=change_startnummer` | POST + CSRF | `numbers.assign` | Hängt Startnummer atomar um & gibt alte Nummer frei |
| `ajax_action=participant_search&q=...` | GET | `teams.manage` | Teilnehmersuche (max. 25 Treffer) |
| `ajax_action=participant_lane_windows&id=...` | GET | `participants.read` | Bahnen je Zeitfenster (Urkundengrundlage) |
| `ajax_action=update_participant` | POST + CSRF | `participants.edit` | Stammdaten & Team aktualisieren |
| `ajax_action=delete_participant` | POST + CSRF | `admin` | Teilnehmer löschen, Nummer freigeben, Brücke anstoßen |
| `ajax_action=team_members` / `unassigned_participants` | GET | `teams.manage` | Teammitglieder bzw. Teilnehmer ohne Team laden |
| `ajax_action=team_set_member` / `team_rename` / `team_delete` | POST + CSRF | `teams.manage` | Zuordnung, Umbenennung (inkl. Reservierungen) & Löschung |
| `ajax_action=audit_log` | GET | `admin` | Gefiltertes Audit-Log (Keyset-Pagination via `before_id`) |
| `ajax_action=audit_delete` / `audit_clear_table` / `audit_clear_all` | POST + CSRF | `admin` | Audit-Einträge löschen (`clear_all` schreibt Selbst-Audit-Satz) |
| `webauthn_action=login_challenge` / `login` | POST + CSRF | Öffentlich (ausgeloggt) | Biometrie-Login inkl. Throttling, Origin & `signCount` |
| `webauthn_action=register_challenge` / `register` | POST + CSRF | Eingeloggt (DB-User) | Biometrie-Schlüssel registrieren (Challenge-TTL 120 s) |
| `/timeframes.php?format=json[&active=0]` | GET | `timeframes.manage` | Export der Zeitfenster als JSON |
| `/dashboard/json_live.php?format=json[&full=1]` | GET | `participants.read` | Live-Kennzahlen (Standard ohne `*_full`-Listen) |
| `/dashboard/eventlifkiosk.php?format=json` | GET | `participants.read` | Kiosk-Gesamtpayload inkl. Zeitfenstern & Funfacts |

---

## 4. Konfiguration (`live_app/config/.env`)

Vorlage: `live_app/config/.env.example`. Niemals ins Repository aufnehmen.

| Schlüssel | Beispiel / Default | Zweck |
| :--- | :--- | :--- |
| `APP_ENV` / `APP_DEBUG` | `production` / `0` | Steuert Fehleranzeige (Fail-Closed in Produktion) & Dev-Tools |
| `APP_ORIGIN` | `https://dlrg.corbinianschuessler.de` | Kanonische Origin für WebAuthn-Prüfung (ohne `/`) |
| `WEBAUTHN_RP_ID` | `dlrg.corbinianschuessler.de` | Relying-Party-ID für WebAuthn (kein `HTTP_HOST`-Vertrauen) |
| `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` | Strato-Zugangsdaten | Verbindung zur CheckDeck-MySQL-Datenbank |
| `LC_DB_USER`, `LC_DB_PASS` | Identisch zu `DB_USER`/`DB_PASS` | Aktiviert LaneCounter-Brücke & Live-Auswertungen (leer = inaktiv) |
| `EVENT_NAME`, `ORG_NAME` | `DLRG 24-Stunden-Schwimmen` / `DLRG Ortsgruppe St. Augustin e.V.` | White-Label-Titel und Fußzeile |
| `POOL_LENGTH_M`, `LANE_COUNT` | `100` / `3` | Becken-/Bahnenlänge (Meter) und Bahnanzahl für Live-Kilometer |
| `APP_SESSION_IDLE` / `APP_SESSION_ABSOLUTE` / `APP_SESSION_REGEN` | `1800` / `43200` / `900` | Session-Timeouts & ID-Rotation in Sekunden |
| `ALLOW_SETUP_PASSWORD`, `ADMIN_SETUP_PASSWORD` | `0` / leer | Notfall-Recovery (in Produktion zwingend `0`) |
| `PRIVACY_BAHN_RETENTION_DATUM` | leer (`YYYY-MM-DD`) | Sicherheitsnetz für altersbasierte Löschung in `privacy_cleanup.php` |
| `NTFY_TOPIC`, `NTFY_URL`, `NTFY_TOKEN` | leer | Optionaler anonymisierter Push (sendet nur wenn Topic **und** URL gesetzt) |
| `BUG_REPORT_ENABLED`, `BUG_REPORT_EMAIL` | `0` / Mailadresse | Schwebender Melde-Button (Opt-in, nur aktiv bei `APP_ENV=development/dev/local`) |

---

## 5. Sicherheits- & Datenschutzarchitektur

* **Webserver-Härtung (`live_web/.htaccess`):** `Options -Indexes -MultiViews`, HTTPS-301-Redirect, Dotfile- und Endungssperren, Security-Header (`X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`, `Permissions-Policy: camera=(self), microphone=(), geolocation=()`, `HSTS`) sowie strikte Zero-CDN-CSP (`script-src 'self'` ohne `'unsafe-inline'`, `object-src 'none'`).
* **Sessions:** Privater Speicherpfad `live_app/storage/sessions` (`0700`, kein `/tmp`-Fallback), `use_strict_mode=1`, `use_only_cookies=1`, `sid_length=48`, Cookie `HttpOnly`, `Secure` (HTTPS), `SameSite=Strict`, Idle-/Absolut-Timeout & periodische ID-Regeneration.
* **Brute-Force-Schutz:** Gehashte Schlüssel pro `(IP, User)` (5 Versuche / 15 Min) und pro `IP` (25 Versuche / 15 Min) mit `flock(LOCK_EX)` – bewusst kein globaler Username-Lockout (DoS-Schutz) und Dummy-`password_verify()` gegen User-Enumeration.
* **XSS & CSV:** Zentrales `escape()` (`ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5`), DOM-API im JS, `app_csv_safe()` neutralisiert `=`, `+`, `-`, `@`, `\t`, `\r`, `\n` auch nach führenden Leerzeichen.
* **DSGVO:** Datensparsame Erfassung (keine E-Mail/Telefon/Adresse/Klartext-IP), entkoppelte optionale Foto-Checkbox (Art. 7 Abs. 4 DSGVO), `Cache-Control: no-store` auf Erfolgsseite & JSON-APIs, Kiosk-Listen standardmäßig ohne `*_full`-Overfetching, Löschfrist 4 Wochen nach Veranstaltungsende.

---

## 6. CLI-Wartung, Erstinbetriebnahme & Doku-Generator

Alle Wartungsskripte sind per `PHP_SAPI !== 'cli'` gegen Webzugriff gesperrt (HTTP 404/403).

| Befehl (aus `live_app/`) | Zweck |
| :--- | :--- |
| `php scripts/migrate.php [--force] [--force-triggers]` | Legt Tabellen/Indizes/Trigger idempotent an und schreibt `.schema_v5.migrated` |
| `php scripts/create_admin.php <benutzer> [rolle]` | Legt Benutzer an; Passwort wird interaktiv ohne Echo über STDIN eingelesen |
| `php scripts/diagnose.php` | Prüft PDO, Tabellen, `.env`, `storage/`, LC-Brücke & verwaiste `schwimmer`-Zeilen |
| `php scripts/backup.php` | Schreibt SQL-Dump nach `storage/backups/` (`0640`), rotiert nach 7 Tagen |
| `php scripts/lc_bridge.php` | Manueller / Cron-gesteuerter Lauf der LaneCounter-Brücke |
| `php scripts/privacy_cleanup.php [report\|cleanup]` | Zeigt Altspalten/Bestand bzw. bereinigt Altspalten & alte `bahn_ereignisse` |
| `php seed_test_data.php [--truncate]` | Nur lokal (`APP_ENV=development`) – niemals produktiv deployen! |
| `python doku/build.py` (aus Projektwurzel) | Erzeugt automatisch `doku/DOKUMENTATION.html`, `SOFTWARE-DOKU.md` & `BEDIENUNGSANLEITUNG.md` |

### Checkliste Erstinbetriebnahme (Produktion)
1. `live_web/` als DocumentRoot deployen, `live_app/` als Geschwisterordner (ohne `seed_test_data.php`, `doku/`, `*.md`).
2. `live_app/setup.sql` in leere MySQL-DB importieren (erforderlich für Kerntabelle `teilnehmer`).
3. `live_app/config/.env` aus `.env.example` erstellen (`APP_ENV=production`, `APP_DEBUG=0`, `ALLOW_SETUP_PASSWORD=0`, echte DB- & Domain-Werte).
4. Schreibrechte für `live_app/storage/` inkl. `sessions/`, `backups/`, `logs/` sicherstellen.
5. `php scripts/migrate.php --force`, danach ersten Admin via `php scripts/create_admin.php <name> admin` anlegen.
6. Verifikation mit `php scripts/diagnose.php`, Aufruf der Startseite und Funktionstest (Registrierung, Kasse mit QR-Scan, Startnummern, Brücke, Kiosk).