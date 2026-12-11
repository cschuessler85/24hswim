# Audit-Umsetzungsplan — TODO-Liste (Security & DSGVO)

Lebendes Arbeitsdokument. Speist sich aus den Trae-Audit-Durchgängen.

| | |
|---|---|
| **Projekt** | `24h-Schwimmen` (Check Deck – Eventmanager) |
| **Quelle Durchgang 1** | `Durchgang 1: SECURITY_DSGVO_AUDIT.md` — 19 Funde, SEC-01…SEC-19 |
| **Status** | Durchgang 1/3 **komplett abgeschlossen 2026-11-25** — Phase 1 (Blocker) und Phase 2 (Härtung & Hygiene) vollständig umgesetzt; **SEC-12 Teil 2 per SSH bestätigt (PHP 8.5)**; offen nur noch die **manuelle Phase 0: SEC-01 (Corbi)** · Durchgang 2/3 **abgeschlossen 2026-11-26** (ARCH-01…ARCH-17) · finale Abnahme-Nachzügler **N-01…N-06 erledigt 2026-11-26** · **Dev-Ops-/Kill-Switch-Delta (Durchgang 4) abgeschlossen 2026-12-08** (SEC-01…05, DSGVO-01, STAB-18…23, PERF-18/19, ARCH-18…22, DOC-18…20) |
| **Stand** | 2026-12-08 |
| **Abgrenzung** | `lane_counter/` gemäß Projekt-Hard-Constraint ausgenommen |

> Hinweis: Die im Repo vorhandene `SECURITY_DSGVO_AUDIT.md` (Datum 2026-10-22, 16 Funde, alte Nummerierung) ist durch diese 19er-Nummerierung inhaltlich überholt und wird nach Abschluss aller Durchgänge neu generiert.

---

## 0. Offene Entscheidungen (blockierend)

| ID | Entscheidung | Betrifft | Status |
|---|---|---|---|
| D-01 | Kanonische Produktiv-Domain: **entschieden `dlrg.corbinianschuessler.de`** — setzt `APP_ORIGIN` + `WEBAUTHN_RP_ID` | SEC-03, SEC-05, SEC-16 | **entschieden** |
| D-02 | Kanonischer Codepfad: `live_app/` bzw. `live_web/` vs. Parallelkopien (z. B. `live_web/admin.php`) | alle | offen |
| D-03 | Reale Strato-PHP-Version: **per SSH bestätigt: PHP 8.5** — Code-Target entsprechend gesetzt | SEC-12 | **bestätigt (8.5)** |

---

## 1. Abhängigkeiten & Reihenfolge

- **Gemeinsames Fundament:** `live_app/includes/security_bootstrap.php` bedient **SEC-06, SEC-07 und SEC-09** → einmal anlegen, als Erstes in `db_connect.php` einbinden.
- **Harte Kopplung:** SEC-02 (QR lokal) **muss vor** SEC-05 (Zero-CDN-CSP `script-src 'self'`) — sonst bricht die QR-Kasse.
- **Aufschub in Durchgang 2:** `'unsafe-inline'` in der CSP bleibt in SEC-05 temporär, bis SEC-08 (Inline-`onclick`/`onchange` ausgelagert) erledigt ist.
- **Phase 1.0 (neu):** Vor jedem Fix Fundstellen gegen den aktuellen Code verifizieren (Zeilennummern/Datei-Kanonik).

---

## 2. TODO-Liste

### Phase 0 — Sofort, manuell (Corbi)

- [ ] **SEC-01** Strato-DB-Passwort neu generieren; in `live_app/config/.env` **und** LaneCounter `config.json` eintragen; geleaktes Passwort mit `git filter-repo` aus der Historie tilgen.
- [x] **SEC-01 (Trae-Anteil)** `live_app/DEPLOY-TEST-PLAN.md` Z. 196/199/206–207 auf Platzhalter gesetzt (`CHANGE_ME_DB_USER`, `CHANGE_ME_STRONG_PASSWORD`, `<STRATO_DB_HOST>`, `<STRATO_DB_NAME>`, `<STRATO_DB_PASS>`, `<DEFAULT_ADMIN_USER>`, `<DEFAULT_ADMIN_PASS>`).
- [x] **SEC-12 (Teil 2)** Auf Strato per SSH bestätigt: **PHP 8.5**. `composer.json`: `config.platform.php = "8.5.0"` (Produktions-Target), `require.php = ">=8.2"` (Kompatibilitäts-Untergrenze); `composer.lock` via `composer update --lock` synchronisiert (`content-hash` + `platform-overrides`).

### Phase 1.0 — Verifikation (vor Umsetzung)

- [x] Alle in Durchgang 1 genannten Fundstellen gegen den aktuellen Code prüfen (Existenz, Zeilennummer, kanonische Datei nach D-02).
- [x] Ergebnis je Fund: „bestätigt / verschoben / obsolet" — als Spalte in Abschnitt 3 (alle 19 Funde bestätigt, 2 mit Teilabweichung).

### Phase 1 — Blocker vor Event-Einsatz (Trae)

**SEC-02 — Externes CDN entfernen** ✅ erledigt
- [x] `html5-qrcode@2.3.8` lokal nach `live_web/static/html5-qrcode.min.js` (SHA-384 gegen vorhandenen SRI-Hash geprüft, identisch).
- [x] `live_app/admin.php` auf lokalen Pfad + `app_asset_version()` umgestellt; Einbindung nur `if ($is_logged_in && $can_pay)`.

**SEC-05 — Webserver-Härtung** ✅ erledigt
- [x] `live_web/.htaccess`: `Options -Indexes -MultiViews`, HTTPS-Redirect, Security-Header, Zero-CDN-CSP (`unsafe-inline` temporär bis SEC-08).
- [x] `Options -Indexes -MultiViews` in `live_app/.htaccess` und `live_web/dashboard/.htaccess` ergänzt.

**SEC-06 / SEC-07 / SEC-09 — Fundament `security_bootstrap.php`** ✅ erledigt
- [x] Neue Datei `live_app/includes/security_bootstrap.php`: `app_log_error()`, `app_register_error_handlers()`, `app_enforce_request_guards()`, `app_session_enforce_timeouts()`, `app_csv_safe()`.
- [x] **SEC-06:** `db_connect.php` Session-Ordner `0700`, kein `/tmp`-Fallback (fail-closed); `strict_mode`/`only_cookies`/`trans_sid`/`sid_length`; Idle- (1800 s) + Absolut-Timeout (43200 s) + Regen alle 15 min; `admin_logout()` (`functions.php`) mit `samesite=Strict` + `session_status()`-Guard.
- [x] **SEC-07:** Error-/Exception-/Shutdown-Handler **immer** registrieren; Shutdown nur bei echten Fatal-Typen; `display_errors` dev-abhängig; Exception-Leaks in `bridge.php` (4 Stellen) und `functions.php` (`live_load_overview`) durch generische Meldung + `app_log_error()`.
- [x] **SEC-09:** `admin_audit_endpoints.php` POST-Guard (405), CSRF-Fehler → 403 (nicht 200); `export_csv_safe()` (`export.php`) auf `app_csv_safe()` delegieren; `nosniff`/`no-store` beim CSV-Download.

**SEC-03 — WebAuthn härten** ✅ erledigt
- [x] Schema: `sign_count INT UNSIGNED NOT NULL DEFAULT 0` in `setup.sql` + `scripts/migrate.php` (CREATE + idempotente `ALTER`-Nachrüstung in `app_migration_ensure_columns`). Bestandsinstallationen einmalig: `php scripts/migrate.php --force`.
- [x] `.env.example`: enthält nur noch Platzhalter (`CHANGE_ME_CHECKDECK_DOMAIN`); die echte Domain (`APP_ORIGIN`/`WEBAUTHN_RP_ID`/`BUG_REPORT_EMAIL`) trägt `deploy/vps/prepare-config.sh` bzw. die `.env` ein (D-01).
- [x] `functions.php`: `webauthn_rp_id()` konfigurationsbasiert; `webauthn_expected_origin()` neu; `webauthn_cbor_decode()` mit Bounds-/Größen-/Tiefenlimit; Origin-`hash_equals`, Längen-Checks (`>= 37`, `>= 55 + credIdLen`, `credIdLen 1…1023`), signCount-Prüfung + Write-back.
- [x] `admin.php`: Challenge an `user_id` + TTL 120 s gebunden; signCount-Auslese und -Fortschreibung bei Login, `sign_count` beim Insert.

**SEC-04 — Seed-Skript sichern** ✅ erledigt
- [x] `seed_test_data.php`: `PHP_SAPI !== 'cli'` → 404; `!app_security_is_dev()` → Abbruch. Deployment-Ausschluss bereits in `docs/CHECK_DECK_ERSTINBETRIEBNAHME.md` (B5) dokumentiert.

**SEC-10 — Login-Throttling** ✅ erledigt
- [x] `functions.php`: `auth_login_mutate()` mit `fopen('c+')` + `flock(LOCK_EX)` (atomares Lesen–Ändern–Schreiben).
- [x] Gehashte Schlüssel: `pair:<sha256(ip|user)>` (5/15 min) + `ip:<sha256(ip)>` (25/15 min); **kein** globaler `user:`-Lockout.
- [x] Dummy-`password_verify()` bei unbekanntem User (Timing-/Enumeration-Schutz).
- [x] `admin.php`: Recovery-Login über `auth_login_is_locked`/`auth_login_record_failure` (eigener Schlüssel `__setup_recovery__`) abgesichert.

**SEC-11 — DSGVO**
- [x] `functions.php` `push_notify_new_registration()`: parameterlos, keine Klartext-Namen/Team mehr; ntfy.sh-Default entfernt (Versand nur bei explizit gesetzter `NTFY_TOPIC` **und** `NTFY_URL`).
- [x] `index.php` Datenschutztext (`modal_dsgvo`) + `modal_security` auf realen Code umgeschrieben (DLRG St. Augustin, Datenkategorien, Empfänger STRATO/AVV, Löschfrist 4 Wochen, Session-Cookie).
- [x] Foto-Checkbox entkoppelt (optional, kein Teilnahme-Ausschluss; Validierung + `modal_bildton` konsistent angepasst).
- [x] Kiosk-Overfetching: `toplists.*_full` in `dashboard/json_live.php` nur noch bedarfsgesteuert (`?full=1`); Standard-Ausgabe enthält nur Top-10/-25.
- [x] Zusatz: `index.php` Erfolgsseite (Name + Bezahl-Code) mit `Cache-Control: no-store` geschützt.

### Phase 2 — Härtung & Hygiene (Trae) ✅ abgeschlossen 2026-11-25

**SEC-08 — XSS**
- [x] `assets/app.js` `setMsg()` (Teilnehmer- und Teamverwaltung) auf DOM-API umgestellt (`replaceChildren` + `textContent`); `CSS.escape(id)` im Zeilenselektor. In **beiden** Kopien angewendet: `live_app/assets/app.js` **und** das tatsächlich ausgelieferte `live_web/assets/app.js` (siehe D-02).
- [x] `numbers.php`: dynamisches Inline-`onclick` der Nummernfelder entfernt → `data-status`/`data-info`/`data-info-raw`/`data-num` + Event-Delegation über `#numbersGrid` (nur bei `$numbers_interactive`, sonst `readonly`).
- [x] `HTTP_HOST`-Injection in `functions.php` (`bug_report_fab()`) → Basis-URL aus `APP_ORIGIN` (`webauthn_expected_origin()`), Query auf den Pfad gestrippt.
- @doc-note Rest-Kandidat für Durchgang 2: die rein **statischen** Inline-Handler (`switchTab()`, `applyFilter()`, `confirm(...)`, Modal-Schließen) in `numbers.php`, `admin.php`, `export.php`, `bridge.php`, `timeframes.php` wurden bewusst nicht ausgelagert; `'unsafe-inline'` bleibt daher vorerst in der CSP (SEC-05) erhalten.

**SEC-13 / SEC-14**
- [x] `auth_password_hash()` (bevorzugt ARGON2ID, Fallback `PASSWORD_DEFAULT`); `create_admin.php` auf interaktiven STDIN-Prompt umgestellt (nutzt `auth_password_hash()`), Passwort nicht mehr per argv (Prozessliste/History). Nutzungshinweise in `admin.php`, `SERVER-SETUP.md`, `DEPLOY-TEST-PLAN.md`, `docs/CHECK_DECK_ERSTINBETRIEBNAHME.md` angepasst.
- [x] Zugriffstokens: Widerruf-Button je Zeile + Aktion `revoke_token` (`UPDATE access_tokens SET revoked = 1 WHERE id = ? AND revoked = 0`), CSRF- und Rollenprüfung.
- [x] `admin.php` profile-update: Session-/Cache-Angleichung erst nach erfolgreichem Commit (`if ($profile_error === '')`); Rollen-SELECT und Admin-Zählung mit `FOR UPDATE` serialisiert.
- [x] DB-Namen-Validierung in `backup.php`; Tabellennamen-Whitelist + Backtick-Escaping (`SHOW CREATE TABLE`/`SELECT`/`INSERT`).
- [x] `db_escape_like()` (`functions.php`); angewendet in `admin.php` (2×) und `admin_audit_endpoints.php` (2×).

**SEC-15 / SEC-16 / SEC-17 / SEC-18 / SEC-19**
- [x] `.gitignore` + `live_app/.gitignore` ergänzt: `.schema_v*.*`, `.lc_bridge.*`, `*_AUDIT.md`, `.env` (bzw. `/config/.env`), `login_attempts.json`.
- [x] `audit_clear_all` auditiert den Löschvorgang selbst; `bug_report_fab()` auf striktes Opt-in (`BUG_REPORT_ENABLED`) umgestellt, Query gestrippt. Das frühere `APP_ENV`-Dev-only-Gate wurde entfernt, damit der temporäre Melde-Button auch auf dem VPS (`APP_ENV=production`) per Flag aktivierbar ist.
- [x] `escape()` zentralisiert (`ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5`); `export_html()`/`tf_escape()`/`json_live_html()` delegieren dorthin.
- [x] `auth_current_user(PDO $pdo, bool $refresh = false)` + `auth_current_user_cache_state()`; Cache-Reset in `auth_set_session()`/`auth_clear_session()`.
- [x] Hinweistext „App zurücksetzen" korrigiert (löscht nur lokale Browser-Daten; die serverseitige Anmeldung bleibt bestehen).

**SEC-12 (Teil 2, Code-Anteil)**
- [x] `live_app/composer.json`: `require.php = ">=8.2"`, `config.platform.php = "8.5.0"` (per SSH bestätigtes Produktions-Target). `composer.lock` synchronisiert (`composer update --lock`): `platform.php = ">=8.2"`, `platform-overrides.php = "8.5.0"`, neuer `content-hash`.

---

## 3. Fundstellen-Register (Verifikationsstand)

| ID | Schwere | Fundstelle (laut Durchgang 1) | Prüfkriterium | Verifiziert |
|---|---|---|---|---|
| SEC-01 | 🔴 | `DEPLOY-TEST-PLAN.md:196,199,206-207` | Kein Klartext-Passwort im Repo | ⚠️ Code-Anteil umgesetzt; Rotation/History-Tilgung manuell offen |
| SEC-02 | 🔴 | `admin.php:1422` | Kein unpkg.com-`<script>` | ✅ bestätigt |
| SEC-03 | 🔴 | `functions.php:2466-2670`, `admin.php:143-214`, `setup.sql:144-157` | Origin-/signCount-Doku + CBOR-Bounds | ✅ bestätigt |
| SEC-04 | 🔴 | `seed_test_data.php:14-16,446-455` | CLI-Guard vorhanden | ✅ bestätigt |
| SEC-05 | 🔴 | `live_web/.htaccess:1-48`, `dashboard/.htaccess:1-11` | Header/`-Indexes` vorhanden | ✅ bestätigt |
| SEC-06 | 🟠 | `db_connect.php:64,88-91,135-156`, `functions.php:182-190` | Session 0700 + Timeouts | ⚠️ bestätigt (Teil) |
| SEC-07 | 🟠 | `db_connect.php:217-246`, `bridge.php:45,75,82,91`, `functions.php:2406` | Handler immer aktiv | ✅ bestätigt |
| SEC-08 | 🟠 | `app.js:617-620,670,676`, `numbers.php:660-663`, `functions.php:2713-2730` | Kein innerHTML/onclick | ✅ umgesetzt |
| SEC-09 | 🟠 | `admin_audit_endpoints.php:170-173`, `admin.php:115-269`, `export.php:527-534` | 403/405 + `app_csv_safe()` | ✅ bestätigt |
| SEC-10 | 🟠 | `functions.php:534-674,776-784`, `admin.php:94-101` | flock + gehashte Keys | ✅ bestätigt |
| SEC-11 | 🟠 | `index.php:70,260-267,326-485`, `functions.php:929-985`, `event_live.php:833` | DSGVO-Text + entkoppelte Checkbox | ✅ umgesetzt |
| SEC-12 | 🟡 | `composer.json:5,9`, `composer.lock:478` | Platform ≥ 8.2 | ✅ umgesetzt (`require >=8.2` / `platform 8.5.0`); SSH bestätigt PHP 8.5 |
| SEC-13 | 🟡 | `admin.php:3560-3618`, `create_admin.php:23,46`, `functions.php:209,718-739` | ARGON2ID + Widerruf | ✅ umgesetzt |
| SEC-14 | 🟡 | `admin.php:895,937,1066-1091`, `db_connect.php:341`, `backup.php:50-62`, `export.php:197` | Session-Desync + Escaping | ✅ umgesetzt |
| SEC-15 | 🟡 | `.gitignore:44-45`, `live_app/.gitignore:1-3` | Ignore-Einträge vorhanden | ✅ umgesetzt |
| SEC-16 | 🟡 | `admin_audit_endpoints.php:207-218`, `functions.php:2690-2731` | Audit + Opt-in-FAB | ✅ umgesetzt |
| SEC-17 | 🔵 | `functions.php:40`, `export.php:515`, `timeframes.php:160`, `json_live.php:50` | Einheitliches `escape()` | ✅ umgesetzt |
| SEC-18 | 🔵 | `functions.php:417` | `$refresh`-Parameter | ✅ umgesetzt |
| SEC-19 | 🔵 | `admin.php:3512,4380-4384` | Korrekter Hinweistext | ✅ umgesetzt |

Legende: ✅ = Fund bestätigt, ⚠️ = bestätigt mit Abweichung.

### 3.1 Abweichungen & Präzisierungen (Phase 1.0, 2026-11-25)

- **Kein Git-Repository vorhanden.** `d:\Coding\DLRG\24h` und alle Elternordner enthalten kein `.git`. Die SEC-01-Schritte „Passwort aus Git-Historie tilgen" und die SEC-15-Relevanz („verhindert Leaks über Git") sind daher aktuell **nicht ausführbar bzw. hypothetisch**. Der Klartext-Secret-Leak besteht trotzdem real im Arbeitsverzeichnis (siehe SEC-01-Zusatz).
- **SEC-01 — zweites Secret:** `DEPLOY-TEST-PLAN.md:199` enthält zusätzlich das LaneCounter-**Default-Admin-Passwort** (`admin` / `swim24`). Von Durchgang 1 mit erfasst (Fundstelle stimmt), beim Fix aber mit zu bereinigen.
- **SEC-02 — Zieldatei fehlt noch:** `live_web/static/` enthält nur `qrcode.min.js` und `webfonts/`; `html5-qrcode.min.js` ist noch **nicht** lokal vorhanden → muss erst beschafft werden. Die CDN-Einbindung in `admin.php:1422` ist **nicht** durch `$is_logged_in && $can_pay` gegated (lädt auch auf der Login-Seite).
- **SEC-06 — Teilabweichung:** Der Session-Cookie wird in `db_connect.php:144-153` **bereits** mit `samesite => 'Strict'`, `httponly=true` und `secure` gesetzt. Offen sind tatsächlich nur: `mkdir 0775` (soll 0700), der `/tmp`-Fallback, fehlendes `use_strict_mode`/`use_only_cookies`/`use_trans_sid`/`sid_length`, Idle-/Absolut-Timeout/Regeneration sowie der `admin_logout()`-Cookie ohne `samesite` (Z. 187).
- **SEC-11 — Präzisierung:** `push_notify_new_registration()` sendet **nur**, wenn `NTFY_TOPIC` gesetzt ist (Z. 931-934); die Default-URL ist dann aber `https://ntfy.sh` (Z. 938). Die Formulierung „standardmäßig" ist insofern leicht überzeichnet, die Datenkategorie (Klartext-Vor-/Nachname + Team) stimmt.
- **D-02 (Pfad-Kanonik) — siehe Abschnitt 0:** Die Audit-Fundstellen im Backend (`live_app/*.php`) sind korrekt kanonisch. Bei **Frontend-Assets** (`app.js`, `style.css`) liegt jedoch eine Doppelkopie vor: ausgeliefert wird `live_web/assets/app.js` (DocumentRoot), versioniert/gehasht wird via `app_asset_candidate_paths()` zuerst `live_app/assets/app.js`. Der zitierte Bereich (`app.js:617-620/670/676`) ist in beiden Kopien identisch; zukünftige Fixes müssen trotzdem beide Kopien (oder einen definierten Kanon) treffen.
- **SEC-04 vs. create_admin.php:** `scripts/create_admin.php:14-18` **besitzt** bereits den `PHP_SAPI !== 'cli'`-Guard (Durchgang 1 behauptet das dort auch nicht); `seed_test_data.php` besitzt ihn nicht — Unterschied beachtet.

---

## 4. Durchgang 2/3 — ARCHITECTURE_QUALITY_AUDIT.md (ARCH-01…ARCH-17)

| | |
|---|---|
| **Quelle** | `Durchgang 2: ARCHITECTURE_QUALITY_AUDIT.md & project_rules.md` (Bausteine 1 & 6) — 17 Funde |
| **Regeln** | ab Durchgang 2 verbindlich: `.trae/rules/project_rules.md` (PHP 8.2+, `declare(strict_types=1)`, PSR-12, Zero-CDN, `@doc-*`/PHPDoc/JSDoc, `appFetchJson()`, 200 ms Debounce) |
| **Status** | Durchgang 2/3 **abgeschlossen** — **Block 2A** (Datenintegrität, Bugs, Performance, 24h-Dauerbetrieb) und **Block 2B** (Architektur & Hygiene: ARCH-01, 07, 08, 09, 11) umgesetzt und validiert |
| **Abgrenzung** | `lane_counter/` gemäß Projekt-Hard-Constraint ausgenommen (nur lesend konsultiert) |

### 4.1 Fundstellen-Register (Zeilenabgleich Stand nach Durchgang 1)

| ID | Schwere | Fundstelle (Audit) | Fundstelle (verifiziert, aktuell) | Status |
|---|---|---|---|---|
| ARCH-01 | 🔴 | `admin.php` 5.941 Z., `functions.php` 2.733 Z., `app.js` 2.475 Z. | `functions.php` → Kopf + Delegation; Themenmodule `includes/{auth,webauthn,registration,live_analytics}.php`; Endpunkt-Module `includes/admin_*_endpoints.php`; keine Inline-`<style>`/`<script>`/`on*` | ✅ erledigt |
| ARCH-02 | 🔴 | `functions.php:1543-1587` | [functions.php:1649-1693](file:///d:/Coding/DLRG/24h/live_app/includes/functions.php#L1649-L1693) | ✅ erledigt |
| ARCH-03 | 🟠 | `admin.php:5523,5566,5599-5618,5849,5899`, `event_live.php:1486-1504`, `json_live.php:1074-1088`, `app.js` | `admin.php:5708-5726` (Kassensuche), `event_live.php:1446,1486`, `json_live.php:1074-1088` | ✅ erledigt |
| ARCH-04 | 🟠 | `admin.php:4756-5235` vs. `app.js:1464-1636` | `admin.php:4867,5320-5345` vs. `live_web/assets/app.js` | ✅ erledigt |
| ARCH-05 | 🟠 | `event_live.php:1596-1603`, `seed_test_data.php:278,347` | `event_live.php:1601`, `seed_test_data.php` | ✅ erledigt |
| ARCH-06 | 🟠 | `admin.php:339-342`, `setup.sql:32-56,102-111`, `lc_bridge.php:384-386`, `db_connect.php:443` | `admin.php:364-391`, `setup.sql:53-54,111`, `lc_bridge.php:387`, `db_connect.php:417-427` | ✅ erledigt |
| ARCH-07 | 🟠 | `assets/*` doppelt, Inline-Theme/Resize in 5 PHP-Dateien | `live_app/assets/` entfernt; Assets nur unter `live_web/assets/` + `live_web/static/` | ✅ erledigt |
| ARCH-08 | 🟡 | `functions.php:2020-2021`, `index.php`, `impressum.php`, `admin.php` | `live_app/config/event.php` (`EVENT_NAME`, `ORG_NAME`, `POOL_LENGTH_M=100`, `LANE_COUNT=3`) | ✅ erledigt |
| ARCH-09 | 🟡 | `index.php`, `admin.php`, `numbers.php`, `db_connect.php`, `functions.php:2040-2143,2265-2267` | `registration.php::registration_create_participant()`; Aufruf aus `index.php`, `admin.php` | ✅ erledigt |
| ARCH-10 | 🟡 | `admin.php:115-844`, `admin_audit_endpoints.php:48-53` | `admin.php:115-844` (86 `app_json_response()`), `admin_audit_endpoints.php` | ✅ erledigt |
| ARCH-11 | 🔵 | `docs/doc_parser.py:80-88`, `live_web/bridge.php:6-7`, `app.js` | `doc_parser.py` (`<!--`-Kommentarzeilen), `bridge.php`-Kopf korrigiert, `app.js`/`admin.js` mit `@doc-ui-flow` | ✅ erledigt |
| ARCH-12 | 🔴 | `lc_bridge.php` Nummernwechsel-Zweig (Datenverlust `liveCount`) | [lc_bridge.php:488-503](file:///d:/Coding/DLRG/24h/live_app/includes/lc_bridge.php#L488-L503) | ✅ erledigt |
| ARCH-13 | 🟠 | `scripts/privacy_cleanup.php` DDL in Transaktion (MySQL Implicit Commit) | [privacy_cleanup.php](file:///d:/Coding/DLRG/24h/live_app/scripts/privacy_cleanup.php) | ✅ erledigt |
| ARCH-14 | 🟠 | Frontend: fehlender Double-Submit-/In-Flight-Schutz (`mark_paid`, `change_startnummer`, WebAuthn, Feedback) | `admin.php`, `live_web/assets/app.js` | ✅ erledigt |
| ARCH-15 | 🟠 | Verwaiste Teams durch `team_get_or_create_id()` vor Validierung | `index.php`, `admin.php:603-627,753-761,1216-1263`, `numbers.php` | ✅ erledigt |
| ARCH-16 | 🟡 | Kiosk-/Dashboard-Dauerbetrieb: `renderSettings()` im 15s-Poll, `scrollTop`-Verlust, `location.reload()` offline | `event_live.php`, `json_live.php`, `dashboard.php` | ✅ erledigt |
| ARCH-17 | 🟡 | Globale Event-Listener nicht konsolidiert (`setupResizableTable`, `alertObserver`) | `live_web/assets/app.js` | ✅ erledigt |

Legende: ✅ = umgesetzt/verifiziert · offen = Folgeblöcke (Block 2C bzw. Durchgang 3).

> Block 2A **abgeschlossen 2026-11-25**: ARCH-02, ARCH-03, ARCH-04, ARCH-05, ARCH-06, ARCH-10, ARCH-12, ARCH-13, ARCH-14, ARCH-15, ARCH-16, ARCH-17.
>
> Block 2B **abgeschlossen 2026-11-26**: ARCH-01, ARCH-07, ARCH-08, ARCH-09, ARCH-11. Damit ist **Durchgang 2/3 vollständig** abgearbeitet (alle 17 ARCH-Funde umgesetzt/verifiziert).

> Hinweis: ARCH-12…ARCH-17 sind in der rekonstruierten Audit-Textfassung nicht namentlich ausgewiesen und wurden aus dem Arbeitsauftrag (Block 2A) abgeleitet und inhaltlich geschärft.

### 4.2 Block 2A — Arbeitsliste (Datenintegrität, Bugs, Performance, 24h-Dauerbetrieb)

- [x] **ARCH-12** `lc_bridge.php`: Bahnenstand des Vorgängers (`altTid`) im Nummernwechsel-Zweig in Ledger + Writebacks sichern (analog Freigabe-Zweig).
- [x] **ARCH-13** `scripts/privacy_cleanup.php`: DDL (`ALTER TABLE … DROP COLUMN`) aus der Transaktion gezogen; Transaktion nur um `DELETE FROM bahn_ereignisse`, `commit()` nur bei `inTransaction()`.
- [x] **ARCH-05** `event_live.php` (`toggleEndless` → `renderCurrentSlide()`), `seed_test_data.php` (`'Maennlich'` → `'Männlich'`).
- [x] **ARCH-15** `team_get_or_create_id()` erst nach vollständiger Validierung/Dublettenprüfung (`index.php`, `admin.php`, `numbers.php`).
- [x] **ARCH-06** Indizes (`idx_teilnehmer_name`, `idx_teilnehmer_registriert_am`, `idx_users_role`) in `setup.sql` + idempotent `migrate.php`; N+1 in `admin.php` (`ajax_action=search`) aufgelöst; `lc_bridge`-Ledger `WHERE geschwommene_bahnen > 0`; `lc_bridge_maybe_run()` nicht mehr im öffentlichen Request.
- [x] **ARCH-02** `live_mysql_read_payload()`/`json_live_build_overview()`: kein Full-Table-Scan auf `actions`; Top-Listen aus `schwimmer`; 5m/15m + `last_add_at` per SQL-Aggregat; Zeitfenster über `bahn_ereignisse`; File-Cache `storage/.live_overview.cache.json` (TTL 7 s).
- [x] **ARCH-10** `app_json_response()` durchgesetzt — `admin.php` (86 Stellen), `admin_audit_endpoints.php`; einheitliche HTTP-Statuscodes 400/403/404/405/429/500; rohe `$e->getMessage()` durch generische Meldung + `app_log_error()` ersetzt (Fail-Closed; `admin.php`, `numbers.php`).
- [x] **ARCH-03** `appFetchJson()` (AbortController-Timeout) in `live_web/assets/app.js`; Kassensuche 200 ms Debounce + Request-Abbruch; In-Flight-Guards für 15s-Polls (`event_live.php`, `json_live.php`).
- [x] **ARCH-04** doppelte Admin-Navigations-Listener (`live_web/assets/app.js`) + `MutationObserver` (`admin.php`) entfernt.
- [x] **ARCH-14** globaler Double-Submit-Schutz für `form[method="post"]` + In-Flight-Guards (`mark_paid`, `change_startnummer`, WebAuthn, 15s-Polls).
- [x] **ARCH-16** Kiosk-Dauerbetrieb (`renderSettings()` nicht im Poll, `scrollTop` erhalten, Timer-Cleanup bei `beforeunload`/`visibilitychange`) + `dashboard.php` Auto-Refresh offline-resistent (Erreichbarkeitsprüfung + In-Flight-Guard statt hartem `location.reload()`).
- [x] **ARCH-17** `setupResizableTable`-Listener konsolidiert (Bind erst bei `pointerdown`, Entfernen bei `pointerup`); `alertObserver` auf `document.body`.
- [x] **Abschluss 2A** `php -l` auf alle geänderten PHP-Dateien (14 Dateien, fehlerfrei); Plan aktualisiert.

### 4.3 Block 2B — Arbeitsliste (Architektur & Hygiene)

- [x] **ARCH-01** `functions.php` in Themenmodule aufgeteilt: Kern (`escape`, `db_escape_like`, Asset-/CSRF-/Login-Grundfunktionen, `bug_report_fab()`) + per `require_once` gebündelte Module `includes/auth.php` (CSRF, Rollen, Login-Drossel, Passwort), `includes/webauthn.php`, `includes/registration.php` (Notifications, Codes, `registration_create_participant()`, Teams, Startnummern), `includes/live_analytics.php` (Live-JSON/Overview). Verbindlicher Delegationsblock hält bestehende `require functions.php`-Aufrufe abwärtskompatibel. Endpunkt-Logik liegt in `includes/admin_{audit,cashier,participant,team,webauthn}_endpoints.php`. Alle Inline-`<style>`/`<script>`/`on*`-Handler aus den Seiten entfernt (letzter Kandidat `bug_report_fab()` → eigenes Asset).
- [x] **ARCH-01 (CSP-Härtung)** `live_web/.htaccess`: `script-src 'self'` **ohne** `'unsafe-inline'`; `style-src` behält `'unsafe-inline'` (weiterhin `style=`-Attribute im Markup).
- [x] **ARCH-07** `live_app/assets/` vollständig entfernt; CSS/JS/Bilder liegen ausschließlich unter `live_web/assets/` und `live_web/static/` (Single Source of Truth). `declare(strict_types=1);` in allen `live_app`- und `live_web`-PHP-Dateien vorhanden.
- [x] **ARCH-08** Zentrale White-Label-Konfiguration `live_app/config/event.php`: `EVENT_NAME`, `ORG_NAME`, `POOL_LENGTH_M` (Default 100), `LANE_COUNT` (Default 3) aus `config/.env` mit DLRG-St.-Augustin-Rückfall; `defined()`-Guards, Ganzzahl-Validierung.
- [x] **ARCH-09** Teilnehmer-Erstellung aus `index.php` und `admin.php` in `registration_create_participant()` zusammengeführt (DRY); Aufrufer angepasst.
- [x] **ARCH-11** Doku-Pipeline: `docs/doc_parser.py` erkennt HTML-Kommentarzeilen (`<!--`); `live_web/bridge.php`-Kopf (`@doc-purpose`/`@doc-entry`) korrigiert; `live_app/backup.php`/`diagnose.php` als `@doc-kind cli-script` präzisiert; fehlende JSDoc (`escapeHtml`, `appBack`) und `@doc-ui-flow`-Blöcke in `app.js`/`admin.js` ergänzt.
- [x] **ARCH-17 (Rest)** `for`/`id`-Paare und semantische Tabellenköpfe (`data-col-key`) in `admin.php`/`style.css` konsolidiert; `setupResizableTable` als geteilter `window.appSetupResizableTable` (`app.js`) — keine Zweitimplementierung in `admin.js`.
- [x] **Abschluss 2B** `php -l` über alle `live_app`- und `live_web`-PHP-Dateien (0 Fehler), `node --check` über alle `live_web/assets/*.js` (0 Fehler), `py docs/build.py` fehlerfrei (62 Module); Plan aktualisiert.

### 4.4 Durchgang 3/3

- [x] Durchgang 3/3 als fokussiertes **Dev-Ops-/Kill-Switch-Delta** eingearbeitet — siehe Abschnitt 6 (SEC-01…05, DSGVO-01, STAB-18…23, PERF-18/19, ARCH-18…22, DOC-18…20).
- [x] Abschließend `SECURITY_DSGVO_AUDIT.md` als Voll-Audit über den gesamten Workspace neu generieren — erledigt 2026-12-08 (siehe Abschnitt 7).

---

## 5. Finaler Abnahme-Check — Nachzügler (N-01…N-06) ✅ abgeschlossen 2026-11-26

Quelle: Nachzügler-Liste aus dem finalen Abnahme-Check (unmittelbar nach Block 2B/Durchgang 2).

- [x] **N-01** `live_app/includes/db_connect.php`: `require_once __DIR__ . '/../config/event.php';` aus dem Dateikopf hinter den `.env`-Ladeblock verschoben, damit `EVENT_NAME`, `ORG_NAME`, `POOL_LENGTH_M` und `LANE_COUNT` aus `config/.env` tatsächlich greifen.
- [x] **N-02** `live_web/assets/event_live.js` (`fetchLatest()` Z. 702) und `json_live.js` (`fetchLatest()` Z. 329): lokaler `AbortController` mit 10 s Timeout (`setTimeout(() => controller.abort(), 10000)` + `clearTimeout` im `finally`) — `refreshInFlight` blockiert bei hängendem WLAN nicht mehr dauerhaft.
- [x] **N-03** `live_app/admin.php`: die 3 `password_hash(..., PASSWORD_DEFAULT)` auf `auth_password_hash()` umgestellt; `update_role` und `delete_user` analog zu `update_profile` in Transaktion + `FOR UPDATE` abgesichert (der letzte Admin kann nicht parallel von zwei Transaktionen entfernt werden).
- [x] **N-04** `live_app/export.php`: 3× `db_escape_like($value)` für die Suchfilter; `live_app/scripts/create_admin.php`: `auth_password_validate($password)` vor dem Insert; `live_app/includes/security_bootstrap.php::app_enforce_request_guards()`: POST-Payload-Limit (`CONTENT_LENGTH > 262144` → 413) und `Sec-Fetch-Site`-Prüfung (erlaubt `same-origin`/`same-site`/`none`; **fehlender Header blockiert bewusst nicht** – CSRF-Token + `SameSite=Strict` bleiben tragend, Kompatibilität mit älteren Browsern/Proxies).
- [x] **N-05** `live_web/assets/style.css` (Mobile-Ansicht `#participants_list`): `participant_laps` → `order: 8` ergänzt; `registered_at` → 9, `id` → 10, `paid` → 11, `actions` → 12 nachgezogen.
- [x] **N-06** `live_web/bridge.php:9`: `@doc-output` korrigiert; in `admin_{cashier,participant,team,webauthn}_endpoints.php` bei schreibenden Actions `app_require_post()` vor der CSRF-Prüfung ergänzt (8 Stellen) und die doppelten `header('Content-Type: application/json')` entfernt (lesende `search`-Actions bleiben GET-fähig und behalten kein `app_require_post()`).
- [x] **Abschluss** `php -l` über die 10 geänderten PHP-Dateien (0 Fehler), `node --check` für `event_live.js`/`json_live.js` (0 Fehler), `py docs/build.py` fehlerfrei; Plan aktualisiert.

---

## 6. Dev-Ops-/Kill-Switch-Delta (Durchgang 4) ✅ abgeschlossen 2026-12-08

Quellen: `SECURITY_DSGVO_AUDIT.md` (Delta 2026-12-08: SEC-01…SEC-05, DSGVO-01, HINWEIS-01…03) und `ARCHITECTURE_QUALITY_AUDIT.md` Teil II (STAB-18…STAB-23, PERF-18/19, ARCH-18…ARCH-22, DOC-18…DOC-20). Kein 🔴-KRITISCH-Fund. Alle Findings umgesetzt; HINWEISE bewusst dokumentiert.

### 6.1 Security & DSGVO

- [x] **SEC-01 / STAB-18** `devops_lib.php::devops_reset_users()`: `TRUNCATE` (DDL) aus der Transaktion gezogen; die Transaktion schützt nur noch den `INSERT`-Writeback (kein impliziter Commit). `@doc-note STAB-18/SEC-01`.
- [x] **SEC-02 / STAB-19** Klartext-Konstante `DEVOPS_DEFAULT_ADMIN_PASS` entfernt; `devops_default_admin_pass()` liest nur noch aus `.env` (`DEVOPS_DEFAULT_ADMIN_PASS`) bzw. interaktiv (CLI/Formular). Keine Passwortanzeige mehr in UI/CLI (`devops.php`, `scripts/devops.php`).
- [x] **SEC-03** `seed_test_data.php`: `auth_password_hash()` (ARGON2ID) statt `password_hash(..., PASSWORD_DEFAULT)`; Klartext-Testzugangsdaten nur noch mit explizitem `--show-credentials`.
- [x] **SEC-04** `admin_devops_endpoints.php`: `devops_job_tail` aus der GET-Readonly-Liste entfernt (`$readOnly = ['devops_status','devops_report']`); Logabruf jetzt POST + CSRF (`$_POST['log']`); `devops.js::watchJob()` entsprechend auf POST umgestellt.
- [x] **SEC-05** `scripts/devops.php::devops_run_php()`: Shell-String/`escapeshellarg`/`passthru` durch die Array-Form von `proc_open` ersetzt (kein Shell).
- [x] **DSGVO-01** `devops_lib.php`: `devops_pseudonym()` (SHA-256/`DEVOPS_LOG_PEPPER`, 12 Hex); Journal speichert `user_ref` statt Benutzername (`reset-users` in Web + CLI); `devops_journal()` entfernt defensiv `user`/`username`/`password`. Neu `devops_backups_prune()` (Retention via `DEVOPS_BACKUP_KEEP_DAYS`, Default 14), aufgerufen am Ende von `devops_backup_database()`.

### 6.2 Architektur / Stabilität / Performance

- [x] **STAB-20** Alle Dev-Ops-Formulare `method="post"` + JS-`preventDefault` (kein Passwort in URL/History).
- [x] **STAB-21** `security_bootstrap.php::app_timezone_apply()` (liest `APP_TIMEZONE`, Default `Europe/Berlin`), aufgerufen in `db_connect.php`.
- [x] **STAB-22** `scripts/devops.php`: Return-Check von `file_put_contents()` (Profil-Abbruch bei Fehler); `devops_run_php()` nutzt die `proc_open`-**Env-Array**-Form → kein `putenv`-Leck mehr.
- [x] **STAB-23** `devops_run_cli_background()`: `$pipes = []` vor `proc_open`; das bewusste Nicht-Schließen (entkoppelter Job) ist dokumentiert.
- [x] **PERF-18** Backup/Wipe laufen bevorzugt als Hintergrundjob (`devops_run_cli_background`, Status/Log via `devops_job_tail`); synchroner Fallback nur, wenn `proc_open` gesperrt ist.
- [x] **PERF-19** `seed_test_data.php`: `$dupCheck`/`$codeCheck`/`$stCheck` einmalig vor der Teilnehmer-Schleife vorbereitet; neue Teilnehmer-ID über `lastInsertId()` statt `SELECT id … WHERE code =`.
- [x] **ARCH-18** `live_app/backup.php` delegiert vollständig an `devops_backup_database()` (Single Source, inkl. Retention) — keine driftende Zweitimplementierung mehr.
- [x] **ARCH-19** Neues Modul `live_app/includes/cli_args.php` (`cli_parse_args`/`cli_parse_opts`); `scripts/devops.php::devops_parse_args()` und `seed_test_data.php::seed_parse_opts()` delegieren dorthin.
- [x] **ARCH-20** Sidebar-Link in `admin.php` auf `devops.php?standalone=1`; `devops.php` behandelt `$is_standalone` (`page-shell-standalone`).
- [x] **ARCH-21** Semantische Design-Tokens in `style.css` (`--surface-muted`, `--surface-code`, `--code-bg/-text`, `--success-bg/-text`, `--danger-bg`); `devops.css` referenziert sie inkl. Dark-Mode-Override.
- [x] **ARCH-22** `admin_devops_json_response()` bewusst modul-lokal belassen; `@doc-note` verweist auf die bewusste Duplikation zu `admin_audit_json_response()`.
- [x] **DOC-18** `@doc-param`/`@doc-return` in allen zuvor lückenhaften Funktionsblöcken (`devops_lib.php`, `scripts/devops.php`, `admin_devops_endpoints.php`, `seed_test_data.php`) ergänzt; doppelte `@param`/`@return` bereinigt.
- [x] **DOC-19** `@doc-kind` korrigiert: `devops.css` → `style`, `devops.js` → `frontend-controller`, `seed_test_data.php` → `script`.
- [x] **DOC-20** `devops.js`: `@doc-ui-flow devops-killswitch` mit `@doc-ui-step` 1–4 (Backup → Wipe → Reset → Status/Job-Watch).
- [x] **Abschluss** `php -l` über alle geänderten PHP-Dateien (0 Fehler), `node --check live_web/assets/devops.js` (0 Fehler); `docs/TECH_REFERENCE.md` auf das neue `devops_job_tail`-Verhalten (POST) korrigiert.

### 6.3 Bewusst nicht umgesetzt (Hinweise)

- **HINWEIS-01** `proc_open`-Handle: entkoppelter Hintergrundjob wird bewusst nicht geschlossen; korrektes GC-/Plattformverhalten im Zielbetrieb zu beobachten (STAB-23 dokumentiert).
- **HINWEIS-02** Backup ohne Snapshot: bei ruhendem Betrieb gedacht; Hinweis ausreichend.
- **HINWEIS-03** Rate-Limit auf destruktive Endpunkte: Rolle + CSRF + Dev-Modus gelten als ausreichend; optionaler Throttle bleibt Backlog.

---

## 7. Voll-Audit (Security & DSGVO) 2026-12-08 ✅ abgeschlossen

Voll-Audit über den gesamten Workspace (`lane_counter/` per Hard-Constraint ausgenommen); Ergebnis-Dokument `SECURITY_DSGVO_AUDIT.md` neu generiert.

**Gesamtnote 🟢 GUT — release-tauglich.** Keine 🔴-/🟠-Funde.

| Prio | Anzahl | IDs |
| --- | --- | --- |
| 🟡 MITTEL | 1 | SEC-01 |
| 🔵 NIEDRIG | 4 | SEC-02, SEC-03, DSGVO-01, DSGVO-02 |
| ℹ️ HINWEIS | 4 | HINWEIS-01…04 |

- [x] **SEC-01** (MITTEL) Globales `.gitignore`-Whitelist `!config.json` entfernt — es hob den `*.json`-Schutz auf und machte jedes beliebige `config.json` (z. B. mit DB-Passwort) versionierbar. LaneCounters `config.json` wird über dessen eigenes Sub-Repo verwaltet.
- [ ] **SEC-02 / SEC-03 / DSGVO-01 / DSGVO-02** und **HINWEIS-01…04**: dokumentierte NIEDRIG-/Hinweis-Funde; Umsetzung nach Priorisierung durch Corbi (kein Release-Blocker).
- [x] Das behobene Dev-Ops-Delta (siehe Abschnitt 6) ist im Audit als „bestätigt/erledigt" referenziert, nicht erneut gemeldet.
