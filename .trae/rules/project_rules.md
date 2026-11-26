# Check Deck – Projekt- & Code-Richtlinien (Trae Rules)

Verbindliche Standards für alle Änderungen am Projekt `24h-Schwimmen` (Check Deck – Eventmanager).

## 1. Kommunikation & Arbeitsweise
- Sprich den Nutzer mit „Corbi“ in der Du-Form an.
- Antworte kurz, direkt, ehrlich und ohne Floskeln.
- Wiederhole bei Änderungen niemals ganze Dateien – liefere gezielte Diffs oder nur die betroffenen Funktionen.
- Wenn Kontext (Tabellen, Dateien) fehlt, frage gezielt nach statt zu raten.
- Sicherheits- und Qualitäts-Audit-Fortschritt wird zentral in `AUDIT-TODO-PLAN.md` gepflegt.

## 2. Architektur, Struktur & Deployment-Hygiene
- **Split-Webroot:** Öffentliche Proxy-Wrapper und statische Assets liegen ausschließlich in `live_web/`. Private Logik, Includes, Config, Migrationen und Storage liegen in `live_app/`.
- **Single Source of Truth für Assets:** CSS, JS und Bilder liegen nur in `live_web/assets/` und `live_web/static/` (keine Kopien in `live_app/assets/`).
- **Zero-CDN (strikt):** Keine externen Fonts, Skripte, Stylesheets, Bilder oder Tracker. Alle Bibliotheken liegen lokal unter `live_web/static/`.
- **Modularität:** Keine neuen Monolithen. Neue AJAX-Endpunkte gehören modular in `live_app/includes/admin_*_endpoints.php` (`declare(strict_types=1)`, vollständiger `@doc-file`-Kopf, `require_once` in der Hauptdatei, Handler gibt `bool` zurück). Kein neues Inline-JS (`<script>`, `on*`-Handler) und kein neues Inline-CSS (`<style>`).
- **Konfiguration:** Event-spezifische Werte (`EVENT_NAME`, `ORG_NAME`, `POOL_LENGTH_M`, `LANE_COUNT`) zentral über `.env` und `live_app/config/event.php` beziehen, nicht hardcoden.
- **Keine Secrets / Leak-Schutz:** Niemals Klartext-Passwörter, DB-Zugangsdaten oder echte Hosts in Code oder Doku (`DEPLOY-TEST-PLAN.md` etc.) schreiben – nur eindeutige Platzhalter. `.env`, `.htpasswd`, Logs (`*.log`, `login_attempts.json`), Backups (`*.sql`, `*.bak`), Sessions und Audit-Berichte (`*_AUDIT.md`) bleiben strikt in `.gitignore` und werden niemals öffentlich deployed.

## 3. PHP-Standards (PHP 8.2+)
- Mindestversion `PHP >= 8.2` (Produktion stets auf aktuellem Patchstand gegen CVE-2026-129289, CVE-2026-109618, CVE-2026-109619).
- Jede PHP-Datei beginnt mit `declare(strict_types=1);`.
- Formatierung strikt nach **PSR-12**.
- Explizite Parameter-, Rückgabe- und Property-Typen; strikte Vergleiche (`===`, `!==`, `in_array(..., true)`).
- Keine deprecated Features, keine Debug-Reste (`var_dump`, `print_r`, `error_log` mit Secrets).
- Keine Cross-Request-Zustände in `$GLOBALS` oder unresetbaren `static`-Caches.
- Administrative CLI-Skripte (z. B. `create_admin.php`) lesen sensible Eingaben interaktiv über `STDIN`, nie über Kommandozeilen-Argumente (Shell-History-Schutz).

## 4. Sicherheit & Datenbank (OWASP Top 10:2025 & DSGVO)
- **Zentrales Fundament:** Jede private PHP-Route bindet `includes/db_connect.php` ein (welches `includes/security_bootstrap.php` lädt). JSON-API-Antworten zentral über `app_json_response(array $payload, int $status = 200): never`.
- **Fail-Closed & Fehlermeldungen:** In Produktion (`APP_ENV=production`) niemals `display_errors`, Stacktraces, SQL-Fehler oder rohe `$e->getMessage()` an Browser/JSON ausgeben; Fehler über `app_log_error()` protokollieren. Der Shutdown-Handler fängt nur fatale Fehlerklassen ab. Fachliche Validierungshinweise für Helfer (z. B. „Startnummer bereits vergeben“) sind erlaubt, technische Systemdetails niemals.
- **Sessions & Auth:** `session.use_strict_mode=1`, `session.use_only_cookies=1`, `HttpOnly`, `Secure` (bei HTTPS), `SameSite=Strict`, Idle-/Absolut-Timeout, `session_regenerate_id(true)` bei Login/Rechtewechsel, Session-Verzeichnis mit `0700`-Rechten, sauberes Cookie-Löschen inkl. `samesite` beim Logout. Passwörter nur mit `PASSWORD_ARGON2ID` (Fallback `PASSWORD_BCRYPT`) und `auth_password_validate()`.
- **Login-Throttling & WebAuthn:** Brute-Force-Schutz mit atomarer Sperre und pseudonymisierten IP-Hashes ohne globalen Account-Lockout-DoS (IP+User kombiniert sperren). WebAuthn-RP-ID und Origin ausschließlich aus `.env` lesen (nie `HTTP_HOST`) und `signCount` prüfen.
- **CSRF, HTTP-Methoden & Limits:** Jeder schreibende Endpunkt prüft strikt `REQUEST_METHOD === 'POST'`, `csrf_token_verify()`, `Sec-Fetch-Site` (same-origin/none), Payload-Größenlimits (OOM-Schutz) und Berechtigung via `auth_can()` („Deny by Default“).
- **Security-Header & CSP:** Sensible Endpunkte senden `Cache-Control: no-store`. `X-Frame-Options: SAMEORIGIN` / `frame-ancestors 'self'` wegen Admin-Iframes. `'unsafe-inline'` erst aus `script-src`/`style-src` entfernen, wenn alle Inline-Skripte, Inline-Styles und `on*`-Handler vollständig ausgelagert sind.
- **MySQL/MariaDB & Transaktionen:** Ausschließlich PDO Prepared Statements (`ATTR_EMULATE_PREPARES => false`, `ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`). Variable Tabellen-/Spaltennamen nur über harte Allowlists + Backtick-Escaping. `LIKE`-Parameter über `db_escape_like()` maskieren. Kritische DML-Vorgänge (Startnummern, Rollenwechsel) atomar in InnoDB-Transaktionen mit `FOR UPDATE` – **niemals MySQL-DDL (`ALTER TABLE` etc.) innerhalb von Transaktionen** (Implicit Commit!). N+1-Queries durch Batch-Queries (`IN (...) GROUP BY`) vermeiden.
- **XSS & CSV-Export:** HTML-Ausgaben zentral über `escape()` (`ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5`, UTF-8). Im JS niemals `innerHTML` mit Nutz- oder Serverdaten – immer DOM-API (`textContent`, `createElement`, `replaceChildren`) und `CSS.escape()`. CSV-Zellen über `app_csv_safe()` gegen Formula-Injection (`=`, `+`, `-`, `@`, `\t`, `\r` inkl. führender Leerzeichen) absichern.
- **DSGVO (Art. 5 & 17):**
  - Datensparsamkeit: `json_live.php` liefert `toplists.*_full` standardmäßig nicht aus (nur Top-10/25, Vollliste nur bei berechtigtem `?full=1`).
  - Einwilligungstexte (z. B. `index.php`) müssen freiwillig sein und dürfen keine Nachteile bei Ablehnung suggerieren.
  - Keine Klartext-PII an externe Dienste oder in Logs; keine Personendaten in `localStorage`/`sessionStorage` oder URL-Parametern.

## 5. Frontend & Laufzeit-Performance (HTML5, CSS3, Vanilla JS)
- Kein Framework-Ballast, kein `console.log` im Produktivcode.
- Alle `fetch()`-Aufrufe laufen über `window.appFetchJson(url, options, timeoutMs)` mit `AbortController`-Timeout, Prüfung auf `response.ok` und klarem Helfer-Feedback bei Netzwerkfehlern.
- Double-Submit-Schutz für alle `form[method="post"]` und In-Flight-Guards für kritische AJAX-Aktionen; Suchfelder mit mind. 200 ms Debounce + Request-Abbruch.
- **Kiosk-/Dashboard-Dauerbetrieb (`event_live.php`):** Keine Full-Page-Refreshes oder teuren Komplett-Rerenderings in Polls, `scrollTop` erhalten, Timer/Listener sauber aufräumen.
- `lc_bridge_maybe_run()` nur im authentifizierten Admin-/Dashboard-Kontext ausführen, niemals bei öffentlichen Seitenaufrufen.

## 6. Dokumentationsstandard (`@doc-*` + PHPDoc + JSDoc)
Jede neue oder geänderte Datei und Funktion trägt maschinenlesbare Kommentare für die `doku/`-Pipeline und den `Doku-Generator`. Bei jeder Code-Änderung den DocBlock direkt mitaktualisieren.

### PHP-Dateikopf
```php
<?php
/**
 * @doc-file
 * @doc-id live_app.<pfad_mit_punkten>
 * @doc-kind page-controller|helper-module|library|script|entrypoint-proxy
 * @doc-purpose Kurze fachliche Beschreibung des Moduls.
 * @doc-entry Einstiegspunkt (HTTP-Route, Include oder CLI).
 * @doc-input Erwartete Eingaben (Session, DB, Parameter).
 * @doc-output Ausgabeformat (HTML, JSON, CSV, Exit-Code).
 * @doc-side-effects Datenbank-, Dateisystem- oder Session-Aenderungen.
 */
declare(strict_types=1);
```

### PHP-Funktion
```php
/**
 * Kurze, verständliche Beschreibung des fachlichen Zwecks in einem Satz.
 *
 * @doc-function live_app.<modul>.<funktionsname>
 * @doc-purpose Fachlicher Zweck in einem Satz (Basis fuer Technik- und Helfer-Doku).
 * @doc-param <typ> $<name> Beschreibung.
 * @doc-return <typ> Beschreibung.
 * @doc-throws <Exception> Wann und warum (falls zutreffend).
 *
 * @param <typ> $<name> Beschreibung.
 * @return <typ> Beschreibung.
 */
```

### JS-Funktion & UI-Abläufe
```javascript
/**
 * Kurze Beschreibung der Frontend-Aktion.
 *
 * @doc-function live_web.assets.<modul>.<name>
 * @doc-purpose Fachlicher Zweck der Funktion.
 * @param {string} value Beschreibung.
 * @returns {void}
 */
```
Für wichtige Helfer-Abläufe `@doc-ui-flow`, `@doc-ui-step`, `@doc-ui-target` und `@doc-ui-result` in `//`- oder `/** */`-Kommentaren pflegen.

## 7. Verbindlicher Audit- & Doku-Workflow
- **Laufende Entwicklung:** Builder-Agent hält Abschnitte 1–6 dauerhaft ein.
- **Nach kritischen Änderungen (Auth, DB-Schema, API, Exporte):** Delta-Audit via `Security-DSGVO-Auditor` und `Architektur-QA-Auditor` (beide strikt read-only auf Quellcode).
- **Vor Release / Live-Deployment:** Voll-Audit durch beide Audit-Agenten → Behebung aller kritischen/hohen Funde durch den Builder → Neuer Lauf des `Doku-Generator` für `docs/TECH_REFERENCE.md` und `docs/BENUTZERHANDBUCH.html` → Prüfung in `AUDIT-TODO-PLAN.md` abhaken.