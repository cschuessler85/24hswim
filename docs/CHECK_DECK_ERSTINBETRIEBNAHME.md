# CheckDeck – Erstinbetriebnahme-Analyse

Stand: 2026-11-24
Umfang: vollständige Inventur des CheckDeck-Pakets (`live_app/` + `live_web/`) im Repo `24h-Schwimmen`.

Ziel: Liste aller **zwingend erforderlichen** Dateien für den Erststart auf einem neuen, unkonfigurierten System
sowie eine vollständige Verzeichnisdarstellung mit explizit markierten, **nicht erforderlichen** Inhalten und Begründung.

Legende:

| Marker | Bedeutung |
| --- | --- |
| ✅ | Zwingend erforderlich für Installation, Konfiguration, Abhängigkeitsauflösung oder Start |
| 🟡 | Bedingt/optional erforderlich – nur für bestimmte Funktionen oder als Redundanz/Fallback |
| ❌ | Für die Erstinbetriebnahme nicht erforderlich (mit Begründung) |

---

## 1. Architektur-Kurzfassung (Grundlage der Einstufung)

- **Split-Verzeichnis:** `live_web/` ist der öffentliche DocumentRoot (Webroot). `live_app/` enthält die private Logik,
  Config und Storage und **muss ein Geschwisterordner** von `live_web/` sein.
- **Öffentliche Routen** sind dünne Proxy-Dateien in `live_web/`, die über `_bootstrap.php` den privaten Code laden.
- **Stack:** PHP ≥ 8.0 (Multi-Page), MySQL/MariaDB via `pdo_mysql`, Vanilla JS, `.env`, `.htaccess`. SQLite wurde entfernt.
- **Erststart-Kette:** `db_connect.php` lädt `.env` → verbindet PDO → prüft Marker `storage/.schema_v5.migrated` →
  führt bei Fehlen einmalig `scripts/migrate.php` aus → betreibt gedrosselt die LC-Brücke.
- **Kritisch:** `scripts/migrate.php` legt die Kerntabelle `teilnehmer` **bewusst nicht** an. Diese muss aus
  `setup.sql` stammen. Ohne `setup.sql` (bzw. vorab angelegter `teilnehmer`-Tabelle) bricht der Frischstart hart ab.

---

## 2. Laufzeit-Voraussetzungen (Serverumgebung)

Pflicht:

- PHP **≥ 8.0** mit Extensions: `pdo_mysql`, `mbstring`, `json`, `session` (weitere im Code genutzte Kernfunktionen: `random_bytes`)
- MySQL/MariaDB-Datenbank + Zugang (wird in `live_app/config/.env` hinterlegt)
- Apache mit `mod_rewrite` (HTTPS-Redirect) und `mod_authz_core` bzw. `mod_access_compat` (Deny-Regeln)
- Schreibrechte für `live_app/storage/` und Unterordner `sessions/`, `backups/`, `logs/` (CHMOD 755/775)
- DocumentRoot der Domain **muss** auf `live_web/` zeigen

Optional (nur für die jeweilige Funktion):

- Composer wird **nicht benötigt**: `live_app/composer.json` deklariert außer der PHP-Plattform keine Pakete, es gibt keine externen Bibliotheken und kein `vendor/`.
- CLI-PHP für Wartungsskripte (`create_admin.php`, `backup.php`, `diagnose.php`, `privacy_cleanup.php`, `lc_bridge.php`).

---

## 3. Minimal-Paket – zwingend erforderliche Dateien

### 3.1 Öffentlicher Webroot – `live_web/`

| Pfad | Zweck |
| --- | --- |
| `live_web/.htaccess` | HTTPS-Redirect, DirectoryIndex, Sperre für Dotfiles und sensible Dateiendungen |
| `live_web/_bootstrap.php` | Lokalisiert `live_app/` und lädt private Zielrouten sicher |
| `live_web/index.php` | Proxy → `live_app/index.php` (Teilnehmer-Anmeldung) |
| `live_web/admin.php` | Proxy → `live_app/admin.php` |
| `live_web/numbers.php` | Proxy → `live_app/numbers.php` |
| `live_web/timeframes.php` | Proxy → `live_app/timeframes.php` |
| `live_web/export.php` | Proxy → `live_app/export.php` |
| `live_web/impressum.php` | Proxy → `live_app/impressum.php` |
| `live_web/bridge.php` | Proxy → `live_app/bridge.php` (LaneCounter-Abgleich-UI) |
| `live_web/eventlifkiosk.php` | Stabile Kiosk-Kurz-URL → `dashboard/eventlifkiosk.php` |
| `live_web/assets/app.js` | Frontend-JavaScript (von allen Seiten geladen) |
| `live_web/assets/style.css` | Zentrales Stylesheet |
| `live_web/assets/logo.png` | DLRG-Vereinslogo (Startseiten-Header) |
| `live_web/assets/check_deck_logo.jpg` | CheckDeck-Logo (Footer/Fallback) |
| `live_web/assets/check_deck_logo.webp` | CheckDeck-Logo (Source-Set) |
| `live_web/assets/check_deck_logo_dark.webp` | Dunkles Logo, referenziert in `style.css` (`content:url`) |
| `live_web/static/qrcode.min.js` | QR-Code-Erzeugung, referenziert in `live_app/index.php` |
| `live_web/dashboard/.htaccess` | Dotfile-Sperre im Unterordner |
| `live_web/dashboard/dashboard.php` | Proxy → `live_app/dashboard/dashboard.php` |
| `live_web/dashboard/eventlifkiosk.php` | Proxy → private Kioskseite |
| `live_web/dashboard/json_live.php` | Proxy → private Live-JSON-API |

### 3.2 Private Anwendung – `live_app/`

| Pfad | Zweck |
| --- | --- |
| `live_app/.htaccess` | `Require all denied` – schützt die gesamte private App |
| `live_app/setup.sql` | **Pflicht:** Referenzschema inkl. Kerntabelle `teilnehmer`; Voraussetzung für `migrate.php` |
| `live_app/composer.json` | Manifest ohne Paket-Abhängigkeiten (nur PHP-Plattform-Pin) |
| `live_app/composer.lock` | Lockfile (leer, keine Pakete) |
| `live_app/config/.env.example` | Vorlage zur Erstellung der Laufzeit-Config |
| `live_app/config/.env` | **Pflicht zur Laufzeit** (aus `.env.example` erzeugen): `DB_*`, `LC_DB_*`, `APP_ENV`, `APP_DEBUG`, … |
| `live_app/includes/db_connect.php` | Kernbootstrap: Session, `.env`-Laden, PDO, Audit-Kontext, Migrations-Trigger, Bridge |
| `live_app/includes/functions.php` | Zentrale Hilfs-/Fachfunktionen (Auth, CSRF, Teams, Auswertungen) |
| `live_app/includes/lc_bridge.php` | LaneCounter-Synchronisation |
| `live_app/includes/admin_audit_endpoints.php` | Audit-Endpunkte des Admin-Bereichs (in `admin.php` eingebunden) |
| `live_app/index.php` | Implementierung der Anmeldeseite |
| `live_app/admin.php` | Implementierung des Admin-Cockpits |
| `live_app/numbers.php` | Startnummernverwaltung |
| `live_app/timeframes.php` | Zeitfensterverwaltung |
| `live_app/export.php` | Export |
| `live_app/impressum.php` | Impressum |
| `live_app/bridge.php` | UI/Status der LaneCounter-Brücke |
| `live_app/backup.php` | Implementierung Backup (CLI) – wird von `scripts/backup.php` eingebunden |
| `live_app/diagnose.php` | Implementierung Diagnose – wird von `scripts/diagnose.php` eingebunden |
| `live_app/dashboard/dashboard.php` | Private Dashboard-Implementierung |
| `live_app/dashboard/event_live.php` | Private Live-Ansicht (von Kiosk eingebunden) |
| `live_app/dashboard/eventlifkiosk.php` | Private Kioskseite (bindet `event_live.php` ein) |
| `live_app/dashboard/json_live.php` | Private Live-JSON-API |
| `live_app/scripts/migrate.php` | Idempotente Schema-Migration (Auto-Run im ersten Request) |
| `live_app/scripts/create_admin.php` | Anlage des ersten Admins (Pflicht, da Login ohne Nutzer gesperrt) |
| `live_app/scripts/lc_bridge.php` | Manueller Bridge-Lauf (CLI/Cron-Alternative) |
| `live_app/scripts/privacy_cleanup.php` | DSGVO-Bereinigung (report/cleanup) |
| `live_app/scripts/backup.php` | CLI-Backup (bindet `../backup.php` ein) |
| `live_app/scripts/diagnose.php` | CLI-Diagnose (bindet `../diagnose.php` ein) |
| `live_app/storage/` | Laufzeitverzeichnis; **Unterordner `sessions/`, `backups/`, `logs/` müssen existieren und beschreibbar sein** |

---

## 4. Vollständige Verzeichnisdarstellung mit Markierung

```
24h-Schwimmen/                              (Repo-Wurzel – NICHT als Ganzes deployen)
│
├── live_web/                               ✅ ÖFFENTLICHER WEBROOT (DocumentRoot MUSS hierhin zeigen)
│   ├── .htaccess                           ✅ HTTPS-Redirect, Dotfile-/Endungssperre
│   ├── _bootstrap.php                      ✅ Privatcode-Loader
│   ├── index.php                           ✅ Proxy Anmeldung
│   ├── admin.php                           ✅ Proxy Admin
│   ├── numbers.php                         ✅ Proxy Startnummern
│   ├── timeframes.php                      ✅ Proxy Zeitfenster
│   ├── export.php                          ✅ Proxy Export
│   ├── impressum.php                       ✅ Proxy Impressum
│   ├── bridge.php                          ✅ Proxy LC-Brücke
│   ├── eventlifkiosk.php                   ✅ Proxy Kiosk-Kurz-URL
│   ├── assets/
│   │   ├── app.js                          ✅
│   │   ├── style.css                       ✅
│   │   ├── logo.png                        ✅
│   │   ├── check_deck_logo.jpg             ✅
│   │   ├── check_deck_logo.webp            ✅
│   │   └── check_deck_logo_dark.webp       ✅
│   ├── static/
│   │   ├── qrcode.min.js                   ✅ Referenziert in live_app/index.php
│   │   └── webfonts/                       ❌ Siehe Begründung B1
│   │       ├── fa-brands-400.ttf/.woff2    ❌
│   │       ├── fa-regular-400.ttf/.woff2   ❌
│   │       ├── fa-solid-900.ttf/.woff2     ❌
│   │       └── fa-v4compatibility.ttf/.woff2 ❌
│   └── dashboard/
│       ├── .htaccess                       ✅
│       ├── dashboard.php                   ✅ Proxy
│       ├── eventlifkiosk.php               ✅ Proxy
│       └── json_live.php                   ✅ Proxy
│
├── live_app/                               ✅ PRIVATE ANWENDUNG (Deny All, Geschwister von live_web)
│   ├── .htaccess                           ✅ Require all denied
│   ├── .traecontext                        ❌ B11
│   ├── .gitignore                          ❌ B10
│   ├── SERVER-SETUP.md                     ❌ B6
│   ├── DEPLOY-TEST-PLAN.md                 ❌ B6
│   ├── REMAINING-ROADMAP.md                ❌ B6
│   ├── setup.sql                           ✅ Referenzschema inkl. teilnehmer
│   ├── composer.json                       ✅ Abhängigkeitsmanifest
│   ├── composer.lock                       ✅ Lockfile
│   ├── index.php                           ✅
│   ├── admin.php                           ✅
│   ├── numbers.php                         ✅
│   ├── timeframes.php                      ✅
│   ├── export.php                          ✅
│   ├── impressum.php                       ✅
│   ├── bridge.php                          ✅
│   ├── backup.php                          ✅ CLI-Implementierung (von scripts/backup.php genutzt)
│   ├── diagnose.php                        ✅ CLI-Implementierung (von scripts/diagnose.php genutzt)
│   ├── seed_test_data.php                  ❌ B5
│   ├── config/
│   │   ├── .env.example                    ✅ Vorlage
│   │   ├── .env                            ✅ Laufzeit-Config (muss erstellt/gepflegt werden)
│   │   └── http/
│   │       └── .htpasswd                   🟡 Bedingt – nur bei aktiviertem Basic-Auth (siehe B12)
│   ├── includes/
│   │   ├── db_connect.php                  ✅ Kernbootstrap
│   │   ├── functions.php                   ✅ Helferbibliothek
│   │   ├── lc_bridge.php                   ✅ LC-Synchronisation
│   │   └── admin_audit_endpoints.php       ✅ Audit-Endpunkte
│   ├── scripts/
│   │   ├── migrate.php                     ✅ Schema-Migration
│   │   ├── create_admin.php                ✅ Erst-Admin
│   │   ├── lc_bridge.php                   ✅ Bridge-CLI
│   │   ├── privacy_cleanup.php             ✅ DSGVO-Cleanup
│   │   ├── backup.php                      ✅ CLI-Wrapper
│   │   ├── diagnose.php                    ✅ CLI-Wrapper
│   │   └── merge_schwimmerdaten.py         ❌ B4
│   ├── dashboard/
│   │   ├── dashboard.php                   ✅
│   │   ├── event_live.php                  ✅
│   │   ├── eventlifkiosk.php               ✅
│   │   └── json_live.php                   ✅
│   ├── assets/                             🟡 B2 – Duplikat von live_web/assets
│   │   ├── app.js                          🟡
│   │   ├── style.css                       🟡
│   │   ├── logo.png                        🟡
│   │   ├── check_deck_logo.jpg             🟡
│   │   ├── check_deck_logo.webp            🟡
│   │   ├── check_deck_logo_dark.webp       🟡
│   │   └── check_deck_logo_dark.jpg        ❌ B3
│   └── storage/
│       ├── backups/.gitkeep                ❌ B9 (Verzeichnis selbst muss existieren)
│       └── logs/.gitkeep                   ❌ B9 (Verzeichnis selbst muss existieren)
│
├── docs/                                   ❌ B7 – gesamte Dokumentation und Generatoren
│   ├── BEDIENUNGSANLEITUNG.md              ❌
│   ├── DOKUMENTATION.html                  ❌
│   ├── SOFTWARE-DOKU.md                    ❌
│   ├── docs.py                             ❌
│   ├── gem.py                              ❌
│   └── CHECK_DECK_ERSTINBETRIEBNAHME.md    (dieses Dokument)
│
├── lane_counter/                           ❌ B8 – separates Fremdprojekt (LaneCounter), per .gitignore ausgeschlossen
│   └── 24h-Schwimmen-main/                 ❌ inkl. data.sqlite, __pycache__/, data/serverlog.log, testfiles/, .vscode/
│
├── COMMENTING-STANDARD.md                  ❌ B13 – Entwickler-Konvention
├── MACHBARKEIT-PAYPAL.md                   ❌ B13 – Konzept-/Machbarkeitsnotiz
├── SECURITY_DSGVO_AUDIT.md                 ❌ B13 – Audit-Dokumentation
├── LICENSE                                 ❌ B14 – Lizenztext (nicht laufzeitrelevant)
├── 24hschwimmen.json                       ❌ B15 – Legacy-Datensnapshot (per .gitignore ausgeschlossen)
├── .gitignore                              ❌ B10 – VCS-Konfiguration
├── .screenshots/.tmp                       ❌ B16 – temporäres Artefakt
└── .git/                                   ❌ B17 – VCS-Metadaten
```

---

## 5. Begründungen für nicht erforderliche Dateien/Ordner

| Nr. | Pfad | Einstufung | Begründung |
| --- | --- | --- | --- |
| B1 | `live_web/static/webfonts/*` (FontAwesome) | ❌ | Kein Referenzfund: weder `style.css`, `app.js` noch PHP-Dateien laden eine FontAwesome-CSS oder verwenden `fa-*`-Klassen; Icons sind als Inline-SVG-Data-URIs umgesetzt. Verwaiste Assets aus dem LaneCounter-Umfeld. |
| B2 | `live_app/assets/*` | 🟡 | Redundantes Duplikat der im Webroot ausgelieferten `live_web/assets/*`. Hash-Vergleich bestätigt Dateidentität der gemeinsamen Dateien. `app_asset_*` sucht zuerst in `live_app/`, fällt sonst identisch auf `live_web/` zurück – für den Start nicht zwingend. |
| B3 | `live_app/assets/check_deck_logo_dark.jpg` | ❌ | Weder im HTML noch im CSS referenziert (es wird ausschließlich `check_deck_logo_dark.webp` genutzt). Zusätzlich ~2 MB Ballast. |
| B4 | `live_app/scripts/merge_schwimmerdaten.py` | ❌ | Reines Entwickler-/Betriebs-Hilfsskript (CSV/JSON-Zusammenführung). Kein Laufzeitbestandteil des Webs. |
| B5 | `live_app/seed_test_data.php` | ❌ | Erzeugt ausschließlich Testdaten für Entwicklungs-/Testumgebungen. In Produktion bewusst nicht erwünscht (Projekt-Guideline: Deploy-Paket ohne Testdaten-Skripte). |
| B6 | `live_app/SERVER-SETUP.md`, `live_app/DEPLOY-TEST-PLAN.md`, `live_app/REMAINING-ROADMAP.md` | ❌ | Rein dokumentarische Projektdateien ohne Funktionsbezug zur Laufzeit. |
| B7 | `docs/` (`docs.py`, `gem.py`, `DOKUMENTATION.html`, `SOFTWARE-DOKU.md`, `BEDIENUNGSANLEITUNG.md`) | ❌ | Python-Generatoren und daraus erzeugte Dokumentation. Nicht Teil der PHP-Laufzeit und nicht im Webroot. |
| B8 | `lane_counter/` (inkl. `data.sqlite`, `__pycache__/`, `data/serverlog.log`, `testfiles/`, `.vscode/`) | ❌ | Separates Fremdprojekt (LaneCounter, Flask/PHP), per `.gitignore` (`lane_counter/`) ausgeschlossen. Enthält Laufzeitartefakte (SQLite, Logs, `__pycache__`) und Testdaten – für CheckDeck-Erststart irrelevant. |
| B9 | `live_app/storage/{backups,logs}/.gitkeep` | ❌ | Reine Platzhalterdateien zur Versionierung leerer Ordner. Funktion erforderlich ist nur, dass die **Verzeichnisse** existieren und beschreibbar sind. |
| B10 | `.gitignore` (root), `live_app/.gitignore` | ❌ | Versionskontroll-Konfiguration, ohne Laufzeitfunktion. |
| B11 | `live_app/.traecontext` | ❌ | IDE-/KI-Agent-Artefakt (Verhaltensregeln). Per `.gitignore` ausgeschlossen, kein Anwendungsbestandteil. |
| B12 | `live_app/config/http/.htpasswd` | 🟡 | Nur erforderlich, wenn HTTP-Basic-Auth aktiviert wird. Der zugehörige Block in `live_web/.htaccess` ist derzeit **auskommentiert**, daher im Standardbetrieb inaktiv. |
| B13 | `COMMENTING-STANDARD.md`, `MACHBARKEIT-PAYPAL.md`, `SECURITY_DSGVO_AUDIT.md` | ❌ | Projekt-Dokumentation/Konzeptnotizen (Kommentarstandard, PayPal-Machbarkeit, Audit-Bericht) ohne Laufzeitbezug. |
| B14 | `LICENSE` | ❌ | Lizenztext. Nicht laufzeitrelevant; aus rechtlichen Gründen im Repository belassen, für den Start aber entbehrlich. |
| B15 | `24hschwimmen.json` | ❌ | Legacy-Datensnapshot (Schwimmer-Stand des LaneCounters). Per `.gitignore` ausgeschlossen; keine Anwendungsressource. |
| B16 | `.screenshots/.tmp` | ❌ | Temporäres Artefakt (Screenshot-Ordner). Kein Funktionsbestandteil. |
| B17 | `.git/` | ❌ | Versionskontroll-Metadaten; niemals in ein Deploy-Paket aufzunehmen. |

---

## 6. Erstinbetriebnahme – empfohlene Reihenfolge

1. **Dateien platzieren:** `live_web/`-Inhalt nach `…/public` (DocumentRoot), restliches Projekt (nicht-öffentliche
   Teile) in einen Geschwisterordner (`…/live_app`). `live_app/` bleibt außerhalb des Webroots und ist per `.htaccess` gesperrt.
2. **Datenbank vorbereiten:** `live_app/setup.sql` in eine leere Datenbank einspielen (legt u. a. `teilnehmer` an).
   Die ergänzenden Strukturen (u. a. `access_tokens`, `webauthn_credentials`, Audit-Trigger) erzeugt `migrate.php` beim ersten Lauf.
3. **Config:** `live_app/config/.env.example` → `live_app/config/.env` kopieren und `DB_HOST/DB_NAME/DB_USER/DB_PASS`
   (sowie optional `LC_DB_*`) mit Produktionswerten füllen. In Produktion `APP_DEBUG=0`, `ALLOW_SETUP_PASSWORD=0`,
   `AUDIT_INCLUDE_REQUEST_HASHES=0`.
4. **Abhängigkeiten:** keine — es gibt keine externen Bibliotheken, `vendor/` ist nicht erforderlich.
5. **Schreibrechte:** `live_app/storage/` inkl. `sessions/`, `backups/`, `logs/` beschreibbar setzen.
6. **Erst-Admin:** `php live_app/scripts/create_admin.php <benutzer> admin` (Passwort wird interaktiv abgefragt).
7. **Migration:** erfolgt automatisch beim ersten Request (Marker `storage/.schema_v5.migrated`) oder manuell via
   `php live_app/scripts/migrate.php`.
8. **Verifikation:** `php live_app/scripts/diagnose.php` und Aufruf der Startseite.

---

## 7. Hinweise & Risiken

- **`setup.sql` ist für den Frischstart kritisch:** Da `migrate.php` `teilnehmer` nicht anlegt, würde ein Start ohne
  eingespieltes `setup.sql` an den Fremdschlüsseln (`startnummern`, `bahn_ereignisse`) hart scheitern.
- **`live_app/backup.php` und `live_app/diagnose.php` sind keine Reste:** Sie sind die eigentliche Implementierung,
  die von `scripts/backup.php` bzw. `scripts/diagnose.php` eingebunden wird – sie dürfen nicht entfernt werden.
- **Kein `vendor/` nötig:** Das Projekt hat keine Composer-Pakete; der Code läuft ohne `vendor/`.
- **`config/.env` enthält Zugangsdaten** und wird nicht versioniert; sie ist pro Zielumgebung neu zu befüllen.
