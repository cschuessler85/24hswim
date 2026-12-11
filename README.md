# Check Deck & LaneCounter

Teilnehmerverwaltung und Live-Tracking für ein **24-Stunden-Schwimmen**
(DLRG Ortsgruppe St. Augustin e.V.).

Das Gesamtsystem besteht aus zwei eigenständigen Anwendungen, die über eine
gemeinsame Datenbank zusammenarbeiten:

| Komponente | Rolle | Technik | Repository |
| --- | --- | --- | --- |
| **Check Deck** | Teilnehmerverwaltung, Anmeldung, Kasse, Startnummern, Zeitfenster, Auswertung, Kiosk-Dashboard | PHP 8.2+, MySQL/MariaDB, Vanilla JS | dieses Repo |
| **LaneCounter** | Zählung der geschwommenen Bahnen am Beckenrand (Tablet/Smartphone) | Flask (Python) + PHP-Variante | [PeterScholl/24h-Schwimmen](https://github.com/PeterScholl/24h-Schwimmen) (als Submodul) |

---

## Was macht das System?

Bei einem 24-Stunden-Schwimmen erfassen Helfer an mehreren Geräten die
zurückgelegten Bahnen der Schwimmer. Check Deck verwaltet die Teilnehmer,
ordnet Startnummern zu und wertet den Wettkampf aus; der LaneCounter nimmt die
Bahn-Zählungen am Becken auf. Beide teilen sich dieselbe Datenbank, ein
Brückenskript gleicht das Soll (bezahlte Teilnehmer) mit dem Ist (gezählte
Bahnen) ab.

### Check Deck – Kernfunktionen

- Teilnehmer- und Teamverwaltung mit Anmeldung inkl. Einwilligungstexten
- Startnummernvergabe und Zeitfensterverwaltung
- Kassen-Funktion (Teilnahme bezahlt / nicht bezahlt)
- Admin-Cockpit, Live-Dashboard und Kiosk-Ansicht
- Live-Daten-API und Export (CSV/PDF)
- Login mit Login-Throttling; passwortloser Zugang über WebAuthn möglich

### LaneCounter – Kernfunktionen

- Bahnerfassung pro Schwimmer über Startnummer – touch-optimiert für Tablets
- Ausfallsicherer Betrieb: nicht übertragene Aktionen werden im Browser
  zwischengespeichert und später nachgesendet
- Ergebnis- und View-Seiten, QR-Code für die Client-Anmeldung
- CSV-Export, JSON-Backup und SQL-Backup

---

## Architektur

**Split-Webroot:** Nur `live_web/` ist öffentliches DocumentRoot. Sämtliche
private Logik, Konfiguration und Laufzeitdaten liegen in `live_app/` (ein
Geschwisterordner mit `Require all denied`). Öffentliche Einstiegspunkte in
`live_web/` sind dünne Proxy-Dateien, die über `_bootstrap.php` den privaten
Code laden.

**Integration:** Zwischen den Anwendungen gibt es **keine** HTTP-Schnittstelle.
Der Datenaustausch läuft ausschließlich über die gemeinsame Datenbank. Das
Brückenskript `live_app/scripts/lc_bridge.php` (per Cron jede Minute) schreibt
bezahlte Teilnehmer als „Soll" in die LaneCounter-Tabelle `schwimmer` und
spiegelt deren Bahn-Ereignisse (`actions`) personenbezogen zurück nach Check
Deck (`bahn_ereignisse`, `teilnehmer.geschwommene_bahnen`). Details:
[docs/SCHNITTSTELLE_LANECOUNTER.md](docs/SCHNITTSTELLE_LANECOUNTER.md).

---

## Verzeichnisstruktur

```
24h/
├── live_web/          Öffentlicher Webroot (Proxies + Assets)
│   ├── assets/        CSS, JS, Logos
│   ├── static/        Lokale Bibliotheken (z. B. qrcode.min.js)
│   └── dashboard/     Proxies für Live-/Kiosk-Seiten
├── live_app/          Private Anwendung (nicht im Webroot)
│   ├── config/        event.php, .env.example
│   ├── includes/      Kernbootstrap, Auth, LC-Brücke, Endpunkte
│   ├── dashboard/     Live-Ansicht, Kiosk, json_live-API
│   ├── scripts/       migrate.php, create_admin.php, lc_bridge.php, …
│   ├── setup.sql      Referenzschema (inkl. Kerntabelle teilnehmer)
│   └── storage/       Sessions, Backups, Logs (beschreibbar halten)
├── lane_counter/      LaneCounter (Git-Submodul → eigenes Repo von Peter)
├── deploy/vps/        nginx/php-fpm/MariaDB-Konfig, Deploy- & Cron-Skripte
├── docs/              Technik- und Anwenderdokumentation
└── tests/             Test-Harness (Functional, Security, Load, Stress, Infra)
```

> Der LaneCounter wird in einem **eigenen Repository** (Verantwortung: Peter)
> geführt und ist als **Git-Submodul** unter `lane_counter/` eingebunden
> (siehe [.gitmodules](.gitmodules)). Er teilt sich mit Check Deck nur die
> Datenbank, nicht den Code.
>
> **Klonen inkl. LaneCounter:** `git clone --recurse-submodules <repo-url>` –
> in einem bestehenden Checkout nachträglich via
> `git submodule update --init --recursive`.

---

## Tech-Stack

- **PHP 8.2+** (`declare(strict_types=1)`, PSR-12), MySQL/MariaDB via PDO
  (Prepared Statements)
- **Vanilla HTML5/CSS3/JS** – kein Framework
- **Zero-CDN:** keine externen Fonts, Skripte oder Tracker; Bibliotheken lokal
  unter `live_web/static/`
- Sicherheit: Argon2id-Passwörter, CSRF-Schutz, strikte Security-Header/CSP,
  WebAuthn
- Zielbetrieb: Strato Linux VPS (Debian 12), ohne Docker

---

## Schnellstart (Check Deck)

1. **Webroot trennen:** `live_web/` ist das DocumentRoot der Domain,
   `live_app/` liegt als Geschwisterordner außerhalb des Webroots.
2. **Schema einspielen:** `live_app/setup.sql` in eine leere Datenbank laden
   (legt u. a. `teilnehmer` an – Voraussetzung für die Migration).
3. **Konfiguration:** `live_app/config/.env.example` → `live_app/config/.env`
   kopieren und mit den Zugangsdaten füllen (`DB_HOST`, `DB_NAME`, `DB_USER`,
   `DB_PASS`, optional `LC_DB_*`, `APP_ENV`). In Produktion `APP_DEBUG=0`.
4. **Schreibrechte:** `live_app/storage/` inkl. `sessions/`, `backups/`,
   `logs/` für den Webserver beschreibbar machen.
5. **Admin anlegen:** `php live_app/scripts/create_admin.php` (interaktive
   Eingabe – ohne Admin ist der Login gesperrt).
6. **Migration:** läuft automatisch beim ersten Request oder manuell über
   `php live_app/scripts/migrate.php`.
7. **Verifikation:** `php live_app/scripts/diagnose.php` und Startseite aufrufen.

Eine vollständige Inventur inkl. Pflichtdateien:
[docs/CHECK_DECK_ERSTINBETRIEBNAHME.md](docs/CHECK_DECK_ERSTINBETRIEBNAHME.md).

---

## Konfiguration

Veranstaltungsspezifische Werte sind zentral und über die `.env` überschreibbar
(Qualitätsparameter in [live_app/config/event.php](live_app/config/event.php)):

| Variable | Bedeutung | Standard |
| --- | --- | --- |
| `EVENT_NAME` | Name der Veranstaltung | `DLRG 24-Stunden-Schwimmen` |
| `ORG_NAME` | Ausrichter | `DLRG Ortsgruppe St. Augustin e.V.` |
| `POOL_LENGTH_M` | Bahnlänge in Metern | `100` |
| `LANE_COUNT` | Anzahl der Bahnen | `3` |

> `.env` enthält Zugangsdaten und wird **nicht** versioniert. Alle Angaben in
> dieser Datei sind Platzhalter – niemals echte Secrets/Hosts eintragen.

---

## Dokumentation

- [docs/TECH_REFERENCE.md](docs/TECH_REFERENCE.md) – technische Referenz
  (Module, Funktionen, Abläufe)
- [docs/BEDIENUNGSANLEITUNG.md](docs/BEDIENUNGSANLEITUNG.md) – Anwender-Anleitung
- [docs/BENUTZERHANDBUCH.html](docs/BENUTZERHANDBUCH.html) – offline-fähiges
  Helfer-Handbuch
- [docs/funktionsdiagramm.html](docs/funktionsdiagramm.html) – interaktive
  Architektur-Visualisierung
- [docs/SERVER_STRUKTUR.html](docs/SERVER_STRUKTUR.html) – Server-Struktur &
  Rechtekonzept (Verzeichnisbaum, chmod/chown)
- [docs/WISSENSTEST.html](docs/WISSENSTEST.html) – interaktiver Wissenstest
  (Check Deck, LaneCounter, MariaDB)
- [docs/SCHNITTSTELLE_LANECOUNTER.md](docs/SCHNITTSTELLE_LANECOUNTER.md) –
  Datenbank-Schnittstelle Check Deck ↔ LaneCounter
- [deploy/vps/DEPLOYMENT_CHECKLIST.md](deploy/vps/DEPLOYMENT_CHECKLIST.md) –
  Deployment auf dem VPS

> Alle Whitelist-Dokumente sind zusätzlich login-geschützt über
> `dokumentation.php` im Admin-Bereich abrufbar.

---

## Tests

Unter `tests/` liegt ein Test-Harness (Functional, Security, Load, Stress,
Infra, LaneCounter) mit zentralem Runner:

```bash
php tests/run-all.php        # alle Suiten
# bzw. tests/run-all.sh (Linux) / tests/run-all.ps1 (Windows)
```

> Tests laufen ausschließlich gegen eine isolierte Staging-Instanz mit
> separater Datenbank (siehe `tests/.env.test.example`).

---

## Betrieb & Deployment

Die VPS-Konfiguration wird über
[deploy/vps/prepare-config.sh](deploy/vps/prepare-config.sh) erzeugt
(nginx-Vhosts, php-fpm-Tuning, `.env`-Vorlagen). Cron-Skripte und
Logrotation werden mit `chmod 0600` und `root`-Besitz abgelegt. Das
Brückenskript `live_app/scripts/lc_bridge.php` läuft per Cron jede Minute.

---

## Rechtliches

Der [LaneCounter](https://github.com/PeterScholl/24h-Schwimmen) ist ein separat
betreutes Projekt (eigenes Repository, Verantwortung: Peter) mit eigener Lizenz
und hier als Submodul eingebunden. Check Deck dient dem Betrieb der
Veranstaltung durch die DLRG Ortsgruppe St. Augustin e.V.; Impressumsangaben
finden sich in der Anwendung unter `impressum.php`.
