# Check Deck – Test-, Last-, Stress- und Resilienz-Bericht

- **Projekt:** 24h-Schwimmen / Check Deck (inkl. LaneCounter-Brücke und VPS-Infrastruktur)
- **Stand:** 2026-11-30
- **Erstellt von:** Test-/Prüfsuite (`tests/`), gegengeprüft durch `Security-DSGVO-Auditor` und `Architektur-QA-Auditor`
- **Status:** Suite vollständig erstellt und lauffähig; **Messwerte ausstehend**, da noch kein Test-/Staging-Ziel konfiguriert ist (siehe Abschnitt 8).

---

## 1. Zweck und Scope

Ziel ist eine reproduzierbare Test- und Prüfsuite, die **Funktionalität, Last, Belastung (Stress) und Resilienz/Sicherheit** von Check Deck, LaneCounter und der VPS-Infrastruktur abdeckt und daraus priorisierte Handlungsempfehlungen ableitet.

**Testobjekte:**

1. **Check Deck** (`live_app/` privat, `live_web/` öffentlich): Login/Registrierung, Admin-Oberfläche, `numbers.php`, `export.php` (CSV/PDF), Dashboard/Kiosk, `dashboard/json_live.php`, `bridge.php`.
2. **LaneCounter** (PHP-Variante `lane_counter/24h-Schwimmen-main/php/`, Python/Flask-Legacy): Routen `/login`, `/admin`, `/action`, `/v1`, `/v2`, `/view`, `/view2`, `/show_qr`, `/api/ips`; DB-Objekte `benutzer`, `clients`, `schwimmer`, `actions`.
3. **Brücke** `live_app/includes/lc_bridge.php`: E2E `actions` → `bahn_ereignisse` → `geschwommene_bahnen`, Wasserzeichen/Idempotenz, Nummernwechsel, Retry.
4. **Infrastruktur:** Nginx-Header/CSP, PHP-FPM-Pool, MariaDB-Limits, Logrotate, 1 GB RAM / 10 GB SSD, Cron/`flock`.

**Nicht Teil dieser Suite:** Auto-Scaling, Multi-Node-Cluster, Angriffe gegen Dritte, echte Produktivlast.

---

## 2. Guardrails (Schutz vor Produktivtests)

Die Suite darf **niemals** versehentlich gegen ein Produktivsystem laufen. Durchgesetzt in `tests/lib/harness.php`:

- `th_host_looks_like_test()` erkennt Test-/Staging-Hinweise (`test`, `staging`, `stage`, `dev`, `local`, `localhost`, `127.0.0.1`, `sandbox`, `qa`) in `TH_BASE_URL`/`TH_DB_NAME`.
- `th_guard_environment()` bricht mit **Exit 2 (SETUP)** und Klartextmeldung auf STDERR ab, wenn ein Ziel keinen Test-Hinweis trägt.
- Ausnahme nur bewusst über `TH_ALLOW_PRODUCTION=1` (erzeugt eine Warnung).
- `tests/reset_test_data.php` prüft zusätzlich den tatsächlichen DB-Namen (`SELECT DATABASE()`) und verweigert das Leeren einer Nicht-Test-DB.
- **LaneCounter-Regel:** Lesen/Testen/Diagnostizieren frei; jede Änderung (Code, Schema, Config, `parameter`, `config.json`) ist **freigabepflichtig** und wird hier nur als Vorschlag mit Begründung/Risiko ausgewiesen.

---

## 3. Tooling und Aufbau

Bewusst **portable Eigen-Harness** ohne Framework (Vanilla PHP-CLI + cURL), damit sie auf dem VPS wie lokal läuft.

```
tests/
├─ lib/
│  ├─ harness.php   # Boot, Guardrails, Checks/Metriken/Findings, Resilience, JSON-Ergebnis, Exit-Codes
│  ├─ http.php      # th_http() / th_http_multi() (curl_multi) mit Zeitmessung, Cookie-Session, CSRF/Login-Helfer
│  ├─ db.php        # PDO-Testverbindung, Fixtures (Teilnehmer/Code/freie Nummer), Teardown
│  └─ metrics.php   # Perzentile (p50/p90/p95/p99), RAM/Load/CPU/Disk, Durchsatz/Fehlerrate
├─ functional/      # 01–10   Funktionsnachweise
├─ security/        # sec1–sec9  Sicherheit/DSGVO
├─ load/            # l1–l3   Last-/Durchsatzprüfungen
├─ stress/          # s1–s3   Belastung, Nebenläufigkeit, Dauerlauf
├─ infra/           # i1–i6   Infrastruktur/Header/DB-Limits/Budgets
├─ lane_counter/    # 01–04   LaneCounter-Last (01/02), Veranstaltungstag-Simulation (03), Resilienz/Offline (04)
├─ run-all.php/.sh/.ps1   # Orchestrierung aller Suiten
├─ reset_test_data.php    # --mode=truncate|seed|verify
└─ .env.test.example      # Konfigurationsvorlage
```

**Exit-Codes:** `0` = OK, `1` = FAIL, `2` = SETUP/Guard-Fehler, `3` = SKIP (Voraussetzung fehlt).

**Ergebnisformat:** Jede Suite schreibt `tests/_results/<suite>.json` (Meta, Checks, Metriken, Findings, Resilience, Zusammenfassung). Der Runner aggregiert zu `tests/_results/aggregate.json`.

**Findings:** `th_check()` erzeugt bei FAIL automatisch ein Finding mit Schweregrad (`kritisch|hoch|mittel|niedrig|info`) und Empfehlung; `owner` unterscheidet `check_deck` und `lane_counter`.

---

## 4. Testkatalog (35 Suiten)

### 4.1 Funktional (`tests/functional/`)

| ID | Suite | Prüft |
|---|---|---|
| 01 | `01_auth_login_throttle` | Login, CSRF am Login, Brute-Force/Throttling |
| 02 | `02_participant_team` | Teilnehmer-/Teamsuche, Bearbeiten, Rechte, CSRF |
| 03 | `03_numbers_reserve_free` | Startnummern reservieren/freigeben (inkl. Fehlfall, Rechte) |
| 04 | `04_cashier_mark_paid` | Bezahltmarkierung, Nummernvergabe, „bereits bezahlt", Nummernwechsel |
| 05 | `05_registration_consent` | Öffentliche Registrierung, Pflichtfelder, Einwilligung |
| 06 | `06_export_csv_pdf` | CSV-Export (BOM, Trenner), Formula-Injection-Schutz, PDF |
| 07 | `07_kiosk_json_live` | Kiosk/JSON, Datensparsamkeit, Poll-Stabilität |
| 08 | `08_timeframes` | Zeitfenster speichern/togglen/löschen, Rollen |
| 09 | `09_bridge_e2e` | Brücke E2E, Wasserzeichen/Idempotenz |
| 10 | `10_lanecounter_php` | LaneCounter PHP: Routen lesend (Smoke) |

### 4.2 Sicherheit/DSGVO (`tests/security/`)

| ID | Suite | Prüft |
|---|---|---|
| sec1 | `sec1_headers_csp` | XFO/CSP/nosniff, `no-store` auf sensiblen Endpunkten |
| sec2 | `sec2_csrf_methods` | CSRF fehlend/falsch, Methode (GET auf Schreibendpunkte) |
| sec3 | `sec3_authz_roles` | Rollen „Deny by Default" inkl. DB-Gegenprobe |
| sec4 | `sec4_sqli_input` | SQL-Injection-Payloads, keine Fehlerfragmente/5xx |
| sec5 | `sec5_xss_output` | Reflektiertes/gespeichertes XSS, Content-Type |
| sec6 | `sec6_session` | Cookie-Attribute, Session-Rotation, Logout |
| sec7 | `sec7_payload_limits` | 413-Limit (OOM-Schutz), große Parameter |
| sec8 | `sec8_datenschutz_dsgvo` | Datensparsamkeit, Zugriffsschranken, `no-store` |
| sec9 | `sec9_tls_cookies` | HSTS, `X-Powered-By`-Leak, Directory-Listing |

### 4.3 Last/Stress (`tests/load/`, `tests/stress/`)

| ID | Suite | Prüft |
|---|---|---|
| l1 | `l1_read_mix` | Lese-Mix öffentlicher Seiten, p50/p90/p95/p99, RPS |
| l2 | `l2_login_flow` | Login/Logout-Zyklus unter Wiederholung |
| l3 | `l3_json_live` | Angemeldetes Polling von `json_live.php` |
| s1 | `s1_ramp_concurrency` | Konkurrenz-Rampe mit Host-Schutz und Abort |
| s2 | `s2_burst_numbers` | Parallele Nummernoperationen, Duplikat-Gegenprobe |
| s3 | `s3_soak` | Dauerlauf, RAM-Wachstum (Leak-Indikator) |

### 4.4 Infrastruktur (`tests/infra/`)

| ID | Suite | Prüft |
|---|---|---|
| i1 | `i1_nginx_headers` | Server-Versions-Leak, Header-Hygiene, kein Directory-Listing |
| i2 | `i2_php_fpm` | Exponierte Dateien (`.env`, `.git`, `phpinfo`), PHP-Disclosure |
| i3 | `i3_mariadb_limits` | `max_connections`, `innodb_buffer_pool_size`, Engines |
| i4 | `i4_logrotate` | Log-/Storage-Hygiene, nicht öffentlich erreichbar |
| i5 | `i5_disk_budget` | Disk-/RAM-Budgets, DB-Gesamtgröße, Top-Tabellen |
| i6 | `i6_lanecounter_infra` | LaneCounter: Login/admin-Schutz, `no-store` |

### 4.5 LaneCounter (`tests/lane_counter/`)

| ID | Suite | Prüft |
|---|---|---|
| 01 | `01_action_load` | Aktionsroute unter Nebenläufigkeit, p95/Fehlerrate |
| 02 | `02_action_burst` | Paralleler ADD-Burst, Idempotenz/Duplikate |
| 03 | `03_event_day_simulation` | Veranstaltungstag-Simulation (16 Zähler, Profile, Lost-Update) |
| 04 | `04_resilience_outage` | Offline-Puffer/Reconnect, Mehrfach-Flush, Uhrenversatz, optionaler App-Neustart |

---

## 5. Konfiguration und Ausführung

1. Vorlage kopieren: `tests/.env.test.example` → `tests/.env.test` (ist in `.gitignore`).
2. Ziel auf eine **Test-/Staging-Instanz** mit **separater Test-DB** setzen (`TH_BASE_URL`, `TH_DB_*`, `TH_LC_URL`, Testkonten `TH_USER_*`/`TH_PASS_*`).
3. Testdaten einspielen: `php tests/reset_test_data.php --mode=seed` (nutzt `live_app/seed_test_data.php --truncate`).
4. Läufe:
   - Alle: `php tests/run-all.php`
   - Kategorie: `php tests/run-all.php --category=security`
   - Einzeln: `php tests/functional/01_auth_login_throttle.php`
   - CI-Modus (`SKIP` = Fehler): `php tests/run-all.php --strict`
5. Rollback/Verifikation: `php tests/reset_test_data.php --mode=verify` (Referenzintegrität), optional `--mode=truncate`.

**Rollback-Garantie:** Alle schreibenden Prüfungen nutzen deterministische Fixtures/Reservierungen und räumen im `finally` auf (`th_fixture_remove_participant()`, freigegebene Nummernbereiche, gelöschte Testteams). Ein vollständiger Reset ist jederzeit über `reset_test_data.php` möglich.

### Relevante Konfigurationsschlüssel

`TH_BASE_URL`, `TH_LC_URL`, `TH_LC_PY_URL`, `TH_DB_HOST/NAME/USER/PASS`, `TH_USER_ADMIN/CASHIER/ORGA/VIEWER` + `TH_PASS_*`, `TH_HTTP_TIMEOUT`, `TH_LOAD_CONCURRENCY`, `TH_LOAD_REQUESTS`, `TH_STRESS_MAX_CONCURRENCY`, `TH_STRESS_MAX_SECONDS`, `TH_SOAK_SECONDS`, `TH_ABORT_RAM_PERCENT`, `TH_ABORT_LOAD`, `TH_ABORT_DISK_PERCENT`, `TH_ALLOW_PRODUCTION`.

---

## 6. Messmethodik

- **Latenz:** `th_percentiles()` liefert `min/max/mean/p50/p90/p95/p99` je Anfrage in Millisekunden.
- **Durchsatz/Fehler:** `th_throughput()` liefert `rps`, `error_rate` (%), Anzahl Anfragen, Dauer.
- **Nebenläufigkeit:** `th_http_multi()` (curl_multi) mit begrenzter Parallelität; Konkurrenz stets aus `th_cfg()`.
- **Ressourcen (Linux-VPS):** `th_ram_percent()`, `th_load1()`, `th_cpu_percent()`, `th_disk_free_mb()`/`th_disk_used_percent()` aus `/proc` bzw. Dateisystem; auf Windows portabel als `null` (SKIP).
- **Abort-Kriterien (Host-Schutz):** Stress-/Dauerläufe brechen sauber ab, wenn `TH_ABORT_RAM_PERCENT`, `TH_ABORT_LOAD` oder `TH_ABORT_DISK_PERCENT` überschritten werden.
- **Resilienz:** je Suite `th_resilience(score 0–4)` → Ampel (`0–1` rot, `2` gelb, `3–4` grün).

---

## 7. Findings (aus Audits)

Zwei unabhängige, **strikt read-only** Audits gegen den realen Quellcode gegengeprüft.

### 7.1 Security/DSGVO (Gesamtlage: stark gehärtet)

**0 kritische, 0 hohe** Funde auf den untersuchten Pfaden. Bestätigt sauber: Session-Härtung (`use_strict_mode`, `use_only_cookies`, HttpOnly, SameSite=Strict, `session_regenerate_id(true)`), atomares Login-Throttling (5/IP+User, 25/IP, 900 s, `flock`), CSRF + `app_require_post()` + `Sec-Fetch-Site`, Prepared Statements (`EMULATE_PREPARES=false`), zentrales `escape()` und `app_csv_safe()`, Datensparsamkeit, freiwillige Einwilligungstexte, `.gitignore`-Leak-Schutz.

| ID | Schwere | Betroffene Stelle | Empfehlung | Owner |
|---|---|---|---|---|
| DA-DSGVO-01 | mittel | `live_app/dashboard/json_live.php:35-41` | `?full=1` (Volllisten) an eigenes Recht binden (z. B. `participants.read_full`) — **erledigt**: Recht in `includes/auth.php` (`orga`/`numbers`), Gate in `json_live.php` + `event_live.php` | check_deck |
| DA-SEC-01 | mittel | `live_web/.htaccess:23` | `'unsafe-inline'` aus `style-src` entfernen (nach Auslagern der `style`-Attribute) — **erledigt**: alle Inline-`style`-Attribute ausgelagert, `style-src 'self'` in `.htaccess` + nginx | check_deck |
| DA-SEC-02 | mittel | `live_web/.htaccess:18-29` | `Header always unset X-Powered-By` bzw. `expose_php=Off` — **erledigt**: Apache (`.htaccess`) + nginx (`fastcgi_hide_header`) | check_deck |
| DA-SEC-03 | niedrig | `live_app/bridge.php:55-59` | `app_require_post()` im Schreibpfad ergänzen | check_deck |
| DA-SEC-04 | niedrig | `live_app/includes/security_bootstrap.php:337-347` | `post_max_size`/nginx `client_max_body_size` festschreiben (Chunked-Bypass) | check_deck |
| DA-SEC-05 | niedrig | `live_web/.htaccess:28` | HSTS optional um `includeSubDomains` erweitern | check_deck |
| DA-DSGVO-02 | niedrig | `live_web/assets/numbers.js:56,223` | Freitextsuche nicht in `sessionStorage` persistieren | check_deck |
| DA-INFRA-01 | Hinweis | Infrastruktur | PHP-Patchpflicht (CVE-2026-129289/109618/109619) | Betreiber |

### 7.2 Architektur/Performance

**Kritisch (nur LaneCounter – freigabepflichtig):**

| ID | Schwere | Stelle | Befund | Empfehlung (freigabepflichtig) |
|---|---|---|---|---|
| LC-01 | kritisch | `lane_counter/.../php/index.php:100` | `ensure_admin_user()` **loggt das Admin-Passwort im Klartext** (`Logger::info(... Passwort: $passwort)`) | Log-Ausgabe ohne Passwort; Passwort nur einmalig anzeigen |
| LC-02 | kritisch | `lane_counter/.../php/index.php:2` | `session_start()` ohne Härtung (kein `use_strict_mode`, SameSite, HttpOnly) | Session-INI-Härtung analog Check Deck |

**Hoch/Mittel:**

| ID | Schwere | Stelle | Befund | Owner |
|---|---|---|---|---|
| LC-03 | hoch | `lane_counter/.../php/db.php` (`init_db`) | DDL (`CREATE TABLE IF NOT EXISTS`) potenziell in jedem Request | lane_counter |
| PERF-01 | hoch | LaneCounter `actions` | fehlende Indizes → Lastrisiko | lane_counter |
| PERF-02 | hoch | `live_app` Zeitfenster-Auswertung (`json_live_load_lane_timeframes()`) | **N+1-Query** in Kiosk-Pfad → Latenz | check_deck |
| PERF-03 | mittel | Schwimmer-Auswahl LaneCounter | `SELECT` ohne Limit | lane_counter |
| ARCH-01 | mittel | `live_app/numbers.php` | Inline-CSS (Projektregel: kein neues Inline-CSS) — **erledigt**: Inline-Styles in CSS-Klassen ausgelagert | check_deck |
| ARCH-02 | mittel | `live_web/assets/event_live.js` | `innerHTML`-Nutzung (Regel: DOM-API) | check_deck |
| PERF-04 | mittel | LaneCounter | `JSON_EXTRACT`-Full-Scan | lane_counter |
| ARCH-04 | niedrig | `setup.sql` vs `scripts/migrate.php` | Schema-Drift | check_deck |

**Bestätigt sauber:** kein DDL-in-Transaktion-Bruch, `FOR UPDATE`/Rollbacks korrekt, Bridge (Chunking/`flock`/Wasserzeichen) solide, Dateicache atomar.

---

## 8. Ausführungsstatus

**Aktueller Lauf (ohne konfiguriertes Ziel):** `php tests/run-all.php` → Suiten entdeckt und fehlerfrei ausgeführt, Exit **3**; die zielgebundenen Suiten melden SKIP.

- Nahezu alle Suiten → SKIP, weil `TH_BASE_URL`/`TH_DB_*`/`TH_LC_URL` nicht gesetzt sind (kein Test zugestartet, kein Produktivrisiko).
- `infra/i5_disk_budget` → PASS (lokale Disk-Budgets lokal prüfbar, RAM/DB als SKIP).

**Interpretation:** Das Fehlen von PASS/FAIL in den zielgebundenen Suiten ist **kein Defekt**, sondern die korrekte Guardrail-Reaktion. Sobald ein Test-/Staging-Ziel konfiguriert ist (Abschnitt 5), liefern die Suiten Latenz-/Durchsatz-/Ressourcen-Messwerte und Findings.

**Validierung der Suite selbst:**

- `php -l` über alle PHP-Dateien unter `tests/`: **keine Syntaxfehler**.
- Vollständiger Runner-Durchlauf: sauber, keine Parse-/Fatalfehler, Exit-Code-Logik korrekt.

---

## 9. Priorisierte Handlungsempfehlungen

### Check Deck (Umsetzung durch Builder freigegeben nach „Go")

1. **[mittel] DA-DSGVO-01** – `?full=1` an eigenes Recht binden (Volllisten nicht für jede Rolle mit `participants.read`).
2. **[mittel] DA-SEC-02** – `X-Powered-By` unterdrücken (`expose_php=Off` / `Header unset`).
3. **[mittel] PERF-02** – N+1 der Zeitfenster-Auswertung auf eine Aggregat-Abfrage umstellen (Kiosk-Latenz).
4. **[mittel] DA-SEC-01 / ARCH-01 / ARCH-02** – Inline-CSS/-Style-Attribute schrittweise auslagern, dann `'unsafe-inline'` aus `style-src` entfernen; `innerHTML` durch DOM-API ersetzen.
5. **[niedrig] DA-SEC-03/04/05, DA-DSGVO-02, ARCH-04** – Defense-in-Depth und Hygiene.

### LaneCounter (nur **freigabepflichtige Vorschläge**, kein autonomer Umbau)

1. **[kritisch] LC-01** – Passwort nicht mehr im Klartext loggen (sofort empfehlenswert).
2. **[kritisch] LC-02** – Session-Härtung einführen.
3. **[hoch] LC-03 / PERF-01** – DDL aus dem Requestpfad entfernen; Indizes auf `actions` ergänzen.
4. **[mittel] PERF-03 / PERF-04** – Limit/Index-Optimierung.

> Jede LaneCounter-Änderung wird erst nach explizitem „Go" umgesetzt; bei Schema-/Format-Änderungen zusätzlich Sync mit `deploy/vps/lanecounter_schema.sql` und `docs/SCHNITTSTELLE_LANECOUNTER.md`.

---

## 10. Resilienz-Ampel

| Bereich | Ampel | Bemerkung |
|---|---|---|
| Check Deck – Funktionalität | 🟢 | Endpunkte, Rechte, CSRF, Export konsistent |
| Check Deck – Sicherheit/DSGVO | 🟢 | keine kritischen/hohen Funde; Restpunkte mittel/niedrig |
| Check Deck – Architektur/Performance | 🟢 | Modularität gut; Nachweis unter Last offen |
| Check Deck – Stabilität/Nachweis | 🟠 | Messevidenz fehlt bis Staging-Ziel konfiguriert ist |
| LaneCounter – Sicherheit | 🔴 | LC-01/LC-02 (freigabepflichtig) |
| LaneCounter – Performance/DB | 🟡 | LC-03, PERF-01/03/04 (freigabepflichtig) |

---

## 11. Offene Punkte / Testlücken (Beobachtungen der Auditoren)

- **DOM-XSS** der JS-Renderer (nur server-gerenderte Pfade getestet).
- **CSV-Formula-Injection** (`app_csv_safe`) wird von `functional/06` adressiert, aber noch nicht gegen ein Ziel verifiziert.
- **WebAuthn**-Flows (`signCount`, Challenge) ungetestet.
- **`Sec-Fetch-Site`**-Block- und **Idle-/Absolut-Timeout**-Verhalten ungetestet.
- **Chunked-Encoding-Bypass** des 413-Limits (siehe DA-SEC-04).
- **Path Traversal / Open Redirect / SSRF / BOLA/IDOR** nur punktuell geprüft.
- **Bridge-Funktionalität** ist jetzt über `functional/09_bridge_e2e.php` abgedeckt (Übernahme,
  Spiegelung, Wasserzeichen-Idempotenz, Nicht-Vererbung); **Bridge- und Kassen-Last** sowie
  **EXPLAIN/Index-Checks** bleiben als Lastsuite offen.
- **Offline-/Ausfallszenarien der Zählgeräte** (Puffer nach Verbindungsabbruch, Reconnect-Idempotenz,
  Uhrenversatz) sind über `lane_counter/04_resilience_outage.php` abgedeckt; ein realer App-Neustart
  (Szenario E) bleibt freigabepflichtig.

Diese Lücken sind Kandidaten für eine Erweiterung, sobald echte Messwerte vorliegen.

---

## 12. Reproduktion

```powershell
# 1. Konfiguration
Copy-Item tests\.env.test.example tests\.env.test   # Werte der Staging-Instanz eintragen

# 2. Seed
php tests\reset_test_data.php --mode=seed

# 3. Alle Suiten
php tests\run-all.php

# 4. Einzelkategorien
php tests\run-all.php --category=functional
php tests\run-all.php --category=security
php tests\run-all.php --category=load
php tests\run-all.php --category=stress
php tests\run-all.php --category=infra

# 5. Verifikation/Rollback
php tests\reset_test_data.php --mode=verify
usage: Aggregate-Ergebnis liegt in tests\_results\aggregate.json
```

*Ergebnisse je Suite: `tests/_results/<kategorie>_<suite>.json`.*
