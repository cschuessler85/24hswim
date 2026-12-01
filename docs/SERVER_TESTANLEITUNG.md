# Server-Testanleitung – Check Deck + LaneCounter vollständig prüfen

Schritt-für-Schritt-Anleitung, um **beide Anwendungen** (Check Deck und LaneCounter) mit der
erarbeiteten Testsuite auf einem Server vollständig zu testen: Vorbereitung, Abhängigkeitsprüfung,
Startsequenzen, Testkriterien, Validierungspunkte, Nachkontrollen und Fehlerbehebung.

> **Rahmen:** Alle Kommandos nutzen ausschließlich Platzhalter (`CHANGE_ME_*`) – niemals echte Hosts
> oder Passwörter in Dateien, Tickets oder Git. Die Suite schützt sich selbst gegen versehentliche
> Produktivtests (siehe Abschnitt 2). Tiefergehende Server-Einrichtung: `deploy/vps/DEPLOYMENT_CHECKLIST.md`.

**Zielstruktur auf dem Server (eine DB, ein PHP-FPM-Socket):**

| Anwendung   | Pfad                    | Öffentlicher Webroot            |
| ----------- | ----------------------- | ------------------------------- |
| Check Deck  | `/var/www/checkdeck/`   | `/var/www/checkdeck/live_web`   |
| LaneCounter | `/var/www/lanecounter/` | `/var/www/lanecounter/php`      |
| Testsuite   | `/var/www/checkdeck/tests/` | (nicht öffentlich)          |

---

## 1. Überblick und Testobjekte

Die Suite (`tests/`) prüft in sechs Kategorien:

| Kategorie      | Inhalt                                                            | Ziel-Anwendung |
| -------------- | ----------------------------------------------------------------- | -------------- |
| `functional`   | Auth/Throttling, Teilnehmer/Teams, Startnummern, Kasse, Registrierung, Export, Kiosk/JSON, Zeitfenster, Bridge-E2E, LaneCounter-Anbindung | Check Deck |
| `security`     | Header/CSP, CSRF/Methoden, Rollen (`auth_can`), SQLi, XSS, Sessions, Payload-Limits, DSGVO, TLS/Cookies | Check Deck |
| `load`         | Read-Mix, Login-Flow, `json_live` (Kiosk)                         | Check Deck |
| `stress`       | Concurrency-Rampe, Startnummern-Burst, Dauerlauf (Soak)           | Check Deck |
| `infra`        | nginx-Header, PHP-FPM, MariaDB-Limits, Logrotate, Disk-Budget, LaneCounter-Infra | Infrastruktur |
| `lane_counter` | Aktionsroute-Last, paralleler ADD-Burst, **Veranstaltungstag-Simulation** (`03_event_day_simulation.php`) | LaneCounter |

**Ergebnisformat:** Jede Suite schreibt `tests/_results/<suite>.json`; der Runner aggregiert zu
`tests/_results/aggregate.json`.

**Exit-Codes:** `0` = OK, `1` = FAIL, `2` = SETUP/Guard-Fehler, `3` = SKIP (Voraussetzung fehlt).

---

## 2. Guardrails verstehen (bevor du startest)

Die Suite darf **niemals** versehentlich gegen Produktion laufen. Durchgesetzt in `tests/lib/harness.php`:

- `th_host_looks_like_test()` erkennt Test-/Staging-Hinweise (`test`, `staging`, `stage`, `dev`,
  `local`, `localhost`, `127.0.0.1`, `sandbox`, `qa`) in `TH_BASE_URL` und `TH_DB_NAME`.
- `th_guard_environment()` bricht mit **Exit 2** und Klartextmeldung auf STDERR ab, wenn ein Ziel
  keinen Test-Hinweis trägt.
- Ausnahme nur bewusst mit `TH_ALLOW_PRODUCTION=1` (erzeugt eine Warnung).
- `tests/reset_test_data.php` prüft zusätzlich den tatsächlichen DB-Namen und verweigert das Leeren
  einer Nicht-Test-DB.

**Zwei Betriebsarten für den Server-Test – bewusst wählen:**

- **A) Staging/Test-Instanz (empfohlen).** Eigene Test-Domain (`staging.…`) und/oder Test-DB
  (`dlrg_schwimmen_test`). Die Guardrails greifen automatisch, alle Kategorien sind ohne Sonderregeln
  lauffähig. Schreibt nur in die Test-DB.
- **B) Test direkt gegen die Server-Instanz.** Nur wenn kein separates Staging existiert. Erfordert
  `TH_ALLOW_PRODUCTION=1`; die schreibenden Suiten legen eigene Testdaten in einem reservierten
  hohen Nummernband an (`TH_LC_NUMBER_BASE`, `TH_LC_SIM_NUMBER_BASE`, z. B. `900000`) und räumen im
  Teardown wieder auf. Empfehlung: außerhalb der Veranstaltungszeit / im Wartungsfenster ausführen.

---

## 3. Voraussetzungen auf dem Server (Abhängigkeitsprüfung)

Alle Befehle als `root`/mit `sudo`. `PHPVER` einmalig setzen (siehe `DEPLOYMENT_CHECKLIST.md`).

```bash
export PHPVER="8.4"   # an die Server-PHP-Version anpassen
```

### 3.1 PHP-CLI und Erweiterungen

```bash
php -v                                   # erwartet: PHP >= 8.2
php -r 'exit(version_compare(PHP_VERSION,"8.2.0",">=")?0:1);' && echo "PHP OK"
php -m | grep -iE '^(curl|mbstring|xml|pdo_mysql|json)$'   # alle fünf erwartet
```

Fehlt etwas (z. B. `curl` nur im FPM, nicht in der CLI):

```bash
apt-get install -y php${PHPVER}-cli php${PHPVER}-curl php${PHPVER}-mbstring \
                   php${PHPVER}-xml php${PHPVER}-mysql
php -m | grep -i curl                    # Kontrolle
```

### 3.2 Dienste und Erreichbarkeit

```bash
systemctl is-active nginx mariadb php${PHPVER}-fpm
curl -sSI https://<CHANGE_ME_CHECKDECK_DOMAIN>   | head -n 5   # HTTP/2 200/302
curl -sSI https://<CHANGE_ME_LANECOUNTER_DOMAIN> | head -n 5
```

### 3.3 Datenbank und Testbenutzer

```bash
# Test-DB erreichbar und Tabellen vorhanden (A) Test-DB oder (B) Haupt-DB):
mariadb -u cd_app -p -h 127.0.0.1 dlrg_schwimmen_test -e "SHOW TABLES;"
# Erwartet u. a.: teilnehmer, teams, startnummern, bahn_ereignisse, audit_log,
#                 benutzer, clients, schwimmer, actions

# Testkonten vorhanden (aus seed_test_data.php bzw. create_admin.php):
#   admin_root (Admin), kasse_max (Kasse), orga_lisa (Orga), viewer_tim (Viewer)
```

### 3.4 Ressourcen-Reserve (Abbruchschwellen)

Die Suite bricht selbst ab, wenn der Host an die Grenzen kommt. Auf dem 1-GB-VPS bewusst konservativ:

| Variable                  | Default | Wirkung                                   |
| ------------------------- | ------- | ----------------------------------------- |
| `TH_ABORT_RAM_PERCENT`    | `85`    | Abbruch ab 85 % RAM-Belegung              |
| `TH_ABORT_LOAD`           | `8.0`   | Abbruch ab Load 8.0                        |
| `TH_ABORT_DISK_PERCENT`   | `90`    | Abbruch ab 90 % Disk-Belegung             |

```bash
free -m ; uptime ; df -h /     # genügend RAM/Load/Disk frei? Sonst Lastprofil reduzieren.
```

---

## 4. Testsuite auf den Server bringen

### Weg A – Push-Skript (Windows, empfohlen)

```powershell
# Lädt run-all.php, tests/lib/, tests/lane_counter/ (inkl. event_day.profiles.json), die Vorlage
# .env.test.example sowie deploy/vps/run-lc-tests.sh hoch. NICHT kopiert werden .env.test und _results.
pwsh .\deploy\vps\push-lc-tests.ps1 -Vps <user@host> -Run
```

- `-Vps <user@host>`: z. B. `deploy@vps.example.org` (Platzhalter!).
- `-Remote`: Zielwurzel, Default `/var/www/checkdeck`.
- `-Identity`: Pfad zum privaten SSH-Key (optional).
- `-Run`: startet nach dem Upload direkt `run-lc-tests.sh` (LaneCounter-Kategorie).

### Weg B – Direkt auf dem Server (git)

```bash
cd /var/www/checkdeck && git fetch --all && git pull --rebase
ls tests/ tests/lib/ tests/lane_counter/   # Struktur prüfen
```

> Prüfen: `tests/lane_counter/event_day.profiles.json` muss vorhanden sein; ohne sie fällt die
> Simulation auf ein einzelnes Default-Profil zurück (Hinweis erscheint im Suite-Log).

---

## 5. Konfiguration: `tests/.env.test`

Die Datei ist **gitignored** und enthält die Zugangsdaten – Rechte `0600`, nur `www-data`/`root`.
Vorlage: `tests/.env.test.example`.

### 5.1 Erster Lauf – interaktiv (nur LaneCounter)

`bash deploy/vps/run-lc-tests.sh` legt beim ersten Aufruf `tests/.env.test` interaktiv an
(URL + Benutzer + Passwort, Passworteingabe verdeckt) und setzt `TH_ALLOW_PRODUCTION=1`.

### 5.2 Vollständige Konfiguration (beide Anwendungen)

Für Funktion/Last/Stress/Security/Infra der Check-Deck-Suiten zusätzlich die Check-Deck-Werte
setzen. Datei anlegen und **im Editor** füllen (keine Secrets über die Kommandozeile):

```bash
cd /var/www/checkdeck
sudo -u www-data nano tests/.env.test
sudo chmod 600 tests/.env.test
sudo chown www-data:www-data tests/.env.test
```

Vollständige Vorlage (Platzhalter ersetzen; Werte in `<>` sind Pflicht):

```ini
# --- Ziele (A) Staging: Namen mit test/staging; (B) Produktiv: TH_ALLOW_PRODUCTION=1 setzen) ---
TH_BASE_URL=https://<TH_BASE_URL>            # z. B. https://staging.example.org
TH_LC_URL=https://<TH_LC_URL>                # z. B. https://lc-staging.example.org
TH_LC_PY_URL=                                 # Python-Legacy; leer = wird übersprungen
TH_ALLOW_PRODUCTION=0                         # nur bei Szenario B auf 1

# --- Testdatenbank ---
TH_DB_HOST=127.0.0.1
TH_DB_NAME=<TH_DB_NAME>                       # z. B. dlrg_schwimmen_test
TH_DB_USER=<cd_app oder cd_migrator>
TH_DB_PASS=<Passwort>

# --- Testkonten (aus seed_test_data.php) ---
TH_USER_ADMIN=admin_root      / TH_PASS_ADMIN=<Passwort>
TH_USER_CASHIER=kasse_max     / TH_PASS_CASHIER=<Passwort>
TH_USER_ORGA=orga_lisa        / TH_PASS_ORGA=<Passwort>
TH_USER_VIEWER=viewer_tim     / TH_PASS_VIEWER=<Passwort>
# (je Konto eine eigene Zeile: TH_USER_ADMIN=… und TH_PASS_ADMIN=…)

# --- LaneCounter-Testkonto ---
TH_LC_USER=admin
TH_LC_PASS=<Passwort>

# --- Laufzeit-Deckel / Last ---
TH_HTTP_TIMEOUT=15
TH_LOAD_CONCURRENCY=10
TH_LOAD_REQUESTS=200
TH_LOAD_SESSION_POOL=10
TH_LOAD_P95_MS=1500
TH_LOAD_MAX_ERROR_PERCENT=1.0
TH_LOAD_LOGIN_CYCLES=20
TH_LOAD_LOGIN_P95_MS=2000
TH_LC_CONCURRENCY=15
TH_LC_REQUESTS=200
TH_LC_SESSION_POOL=15
TH_LC_P95_MS=1500
TH_LC_MAX_ERROR_PERCENT=1.0
TH_LC_BURST=10
TH_LC_NUMBER_BASE=900000

# --- Stress / Soak ---
TH_STRESS_MAX_CONCURRENCY=60
TH_STRESS_MAX_SECONDS=120
TH_STRESS_REQUESTS_PER_LEVEL=40
TH_STRESS_BREAK_ERROR_PERCENT=10.0
TH_STRESS_NUMBER_BURST=8
TH_STRESS_NUMBER_BURST_MAX=20
TH_STRESS_SOAK_INTERVAL_MS=1000
TH_STRESS_SOAK_RAM_GROWTH_PERCENT=20.0
TH_SOAK_SECONDS=60

# --- Infra-Budgets ---
TH_DB_WAIT_TIMEOUT_MAX=600
TH_MIN_FREE_DISK_MB=500
TH_DB_BUDGET_MB=2000

# --- Abbruchschwellen (Host-Schutz) ---
TH_ABORT_RAM_PERCENT=85
TH_ABORT_LOAD=8.0
TH_ABORT_DISK_PERCENT=90

# --- Veranstaltungstag-Simulation (Kategorie lane_counter) ---
TH_LC_SIM_PROFILES_FILE=/var/www/checkdeck/tests/lane_counter/event_day.profiles.json
TH_LC_SIM_CLIENTS=16
TH_LC_SIM_SWIMMERS=4
TH_LC_SIM_INTERVAL_MS=1000
TH_LC_SIM_JITTER_MS=250
TH_LC_SIM_STAGGER_MS=0
TH_LC_SIM_DURATION_S=20
TH_LC_SIM_CLICKS_PER_COUNTER=0
TH_LC_SIM_REPEATS=2
TH_LC_SIM_NUMBER_BASE=900000
TH_LC_SIM_SWIMMER_SCOPE=per_counter
TH_LC_SIM_P95_MS=1500
TH_LC_SIM_MAX_ERROR_PERCENT=1.0
TH_LC_SIM_MAX_TICKS=100000
```

> Fehlt eine Variable, greift der im Code hinterlegte Default – die Suite bricht deshalb nicht ab.
> Pflicht für die Check-Deck-Suiten sind v. a. `TH_BASE_URL`, `TH_DB_*` und die vier Testkonten.

---

## 6. Testdaten vorbereiten (reproduzierbare Läufe)

```bash
cd /var/www/checkdeck

# Optional: Erst-Admin anlegen (nur falls noch kein Admin existiert; Passwort interaktiv):
sudo -u www-data php live_app/scripts/create_admin.php <benutzername> admin

# Testdaten setzen (nutzt live_app/seed_test_data.php; Guardrail verbietet Produktiv-DB):
sudo -u www-data php tests/reset_test_data.php --mode=seed

# Kontrolle, dass alle Pflicht-Testkonten existieren:
sudo -u www-data php tests/reset_test_data.php --mode=verify
```

Modi: `--mode=truncate` (leeren), `--mode=seed` (Testdaten einspielen), `--mode=verify` (Zustand prüfen).

**Veranstaltungstag-Simulation:** Die Schwimmerdatensätze werden von der Suite selbst idempotent
angelegt (`lc_seed_swimmers`, Nummernband `TH_LC_SIM_NUMBER_BASE`) und im Teardown wieder entfernt –
hier ist keine manuelle Vorbereitung nötig.

---

## 7. Ausführung der Testläufe

Immer aus der Projektwurzel `/var/www/checkdeck` starten.

### 7.1 Verfügbare Suiten auflisten

```bash
sudo -u www-data php tests/run-all.php --list
```

### 7.2 LaneCounter vollständig (`lane_counter`)

Bequem über den Server-Runner (setzt/verwendet `.env.test`, prüft Vorbedingungen, fährt die Kategorie):

```bash
sudo -u www-data bash deploy/vps/run-lc-tests.sh
# entspricht: php tests/run-all.php --category=lane_counter
```

Enthält u. a. die **Veranstaltungstag-Simulation** `03_event_day_simulation.php` (16 simultane
Zähler, vier Parameterprofile aus `event_day.profiles.json`, Konsistenz-/Lost-Update-Prüfung).

### 7.3 Check Deck vollständig (übrige Kategorien)

```bash
# Funktionalität
sudo -u www-data php tests/run-all.php --category=functional
# Sicherheit/DSGVO
sudo -u www-data php tests/run-all.php --category=security
# Last
sudo -u www-data php tests/run-all.php --category=load
# Stress (startet erst nach bestandener Last sinnvoll)
sudo -u www-data php tests/run-all.php --category=stress
# Infrastruktur
sudo -u www-data php tests/run-all.php --category=infra
```

### 7.4 Einzelne Suite gezielt (z. B. Brücke oder nur eine Prüfung)

```bash
sudo -u www-data php tests/run-all.php --only=09_bridge_e2e
sudo -u www-data php tests/run-all.php --category=lane_counter --only=03_event_day
```

### 7.5 Gesamtlauf (alle Kategorien) – druckfertige Abnahme

```bash
sudo -u www-data php tests/run-all.php
# Optional für CI/Nachtläufe: SKIP zusätzlich als Fehler werten
sudo -u www-data php tests/run-all.php --strict
```

**Empfohlene Startsequenz** (vom Leichten zum Schweren, um den 1-GB-VPS zu schonen):

1. `--category=lane_counter` (Runner `run-lc-tests.sh`)
2. `--category=functional`
3. `--category=security`
4. `--category=infra`
5. `--category=load`
6. `--category=stress`
7. Abschließend Gesamtlauf `php tests/run-all.php`

---

## 8. Testkriterien und Validierungspunkte

### 8.1 Automatische Kriterien (Suite-intern)

- **Klicks fehlerfrei:** keine Serverfehler (HTTP 5xx) unter Last.
- **Fehlerrate** < `TH_LC_MAX_ERROR_PERCENT` (Default 1 %).
- **Latenz:** p95 < `TH_LC_SIM_P95_MS` / `TH_LC_P95_MS` (Default 1500 ms).
- **Kein Lost-Update:** `schwimmer.bahnanzahl` == Summe der akzeptierten ADD-Klicks
  (kritisch – deckt den Read-Modify-Write in `aendere_bahnanzahl_um()` auf).
- **DB-Konsistenz:** `checkBahnAnzahlen()` findet keine Abweichung zwischen ADD-Summe und `bahnanzahl`.
- **Anzeige korrekt:** `GETB` je Bahn liefert die erwarteten Schwimmer (disjunkter Modus).
- **Host stabil:** kein Abbruch durch RAM/Load/Disk-Schwellen.

### 8.2 Manuelle Abnahmepunkte (nach dem Lauf)

- [ ] `tests/_results/aggregate.json` vorhanden, `worst_exit` == `0`.
- [ ] Keine Findings mit Schweregrad `kritisch`/`hoch` (Liste am Ende der Konsolenausgabe).
- [ ] Für jede aktivierte Kategorie liegt ein `<suite>.json` mit `summary.FAIL == 0` vor.
- [ ] SKIP-Zeilen sind erklärt (nur fehlende, nicht konfigurierte Ziele – kein Codefehler).
- [ ] Keine Testdaten im Nummernband (`TH_LC_*_NUMBER_BASE`) mehr in der DB (Teardown ok).

---

## 9. Nachkontrollen

```bash
cd /var/www/checkdeck

# Ergebnis-JSONs ansehen
ls -1 tests/_results/ ; cat tests/_results/aggregate.json | head -n 40

# Restdaten der Testläufe prüfen (erwartet: 0 Zeilen im Band 900000+)
mariadb -u cd_app -p -h 127.0.0.1 <TH_DB_NAME> \
  -e "SELECT COUNT(*) FROM schwimmer WHERE nummer >= 900000;"

# Logs auf Fehler/Deadlocks unter Last prüfen
sudo tail -n 50 live_app/storage/logs/php-error.log
sudo grep -iE 'deadlock|too many connections|fatal' /var/log/nginx/error.log | tail

# Ressourcen nach dem Lauf
free -m ; uptime ; df -h /
```

Bei Szenario B (gegen die Server-Instanz): sicherstellen, dass alle erzeugten Test-Schwimmer,
Test-Teilnehmer und reservierten Testnummern vollständig entfernt wurden.

---

## 10. Fehlerbehebung

| Symptom / Exit-Code | Ursache | Maßnahme |
| --- | --- | --- |
| Exit `2`, „ABBRUCH (Guardrails)" | `TH_BASE_URL`/`TH_DB_NAME` ohne Test-Hinweis | Szenario A: Test-Domain/-DB nutzen. Szenario B: bewusst `TH_ALLOW_PRODUCTION=1`. |
| Exit `2`, „php-cli nicht gefunden" / PHP < 8.2 | CLI-PHP fehlt/zu alt | `apt-get install -y php${PHPVER}-cli`; `php -v` prüfen. |
| Exit `2`, „Erweiterung 'curl' fehlt" | curl nur im FPM | `apt-get install -y php${PHPVER}-curl`; `php -m \| grep curl`. |
| Exit `3` (SKIP) überall | Ziel nicht erreichbar / URL leer | `TH_BASE_URL`/`TH_LC_URL` setzen, DNS/TLS/Firewall prüfen (`curl -I`). |
| Alle Suiten SKIP trotz erreichbarem Ziel | `tests/.env.test` fehlt/falsch | Rechte `0600`, Pfad `tests/.env.test`, Variablennamen prüfen. |
| `SSL certificate problem` / `unable to get local issuer certificate` | Lokale SSL-Interferenz (Virenscanner/Proxy) – **nicht** auf dem Server | Tests **auf dem Server** ausführen (nicht lokal gegen Prod-Domain). |
| Login-Fehler in funktionalen Suiten | Testkonten fehlen/falsches Passwort | `tests/reset_test_data.php --mode=seed` bzw. `--mode=verify`; `TH_USER_*`/`TH_PASS_*` prüfen. |
| Exit `1` mit FAIL „Lost-Update" | Bekannter Race in `aendere_bahnanzahl_um()` (Read-Modify-Write) | Erwartetes Finding; Fix-Empfehlung: atomar `UPDATE ... SET bahnanzahl = bahnanzahl + ?` bzw. `SELECT ... FOR UPDATE`. |
| Abbruch wegen RAM/Load/Disk | Host am Limit (1 GB VPS) | Volumen senken (`TH_LC_CONCURRENCY`, `TH_LC_REQUESTS`, `TH_STRESS_MAX_*`) oder Schwellen bewusst anheben. |
| MariaDB „Too many connections"/Timeouts | `max_connections` (Default 24) überschritten | Nebenläufigkeit reduzieren; ggf. `deploy/vps/mariadb-99-checkdeck.cnf` prüfen. |
| viele SKIP in `infra`/`security` | Optionale Vorbedingungen fehlen (z. B. Logrotate, TLS) | Einzelne Suite `--only=…` gezielt lesen; SKIP-Grund steht im Konsolen-Log und in `<suite>.json`. |

---

## 11. Wiederholbarkeit

- Läufe sind beliebig wiederholbar: Test-Schwimmer werden idempotent angelegt und im Teardown entfernt;
  der Nummernbereich ist reserviert (`TH_LC_*_NUMBER_BASE`).
- Für einen komplett sauberen Start: `php tests/reset_test_data.php --mode=truncate` **vor** dem Lauf
  (nur Test-DB!), danach `--mode=seed`.
- Die Veranstaltungstag-Simulation nutzt mehrere Parameterprofile (`event_day.profiles.json`) und
  wiederholt jedes Profil gemäß `repeats` – ohne Code-Änderung.

---

## 12. Anhang – Kommando-Kurzreferenz

```bash
# Upload (Windows)
pwsh .\deploy\vps\push-lc-tests.ps1 -Vps <user@host> -Run

# Konfiguration
sudo -u www-data nano /var/www/checkdeck/tests/.env.test && sudo chmod 600 /var/www/checkdeck/tests/.env.test

# Testdaten
sudo -u www-data php tests/reset_test_data.php --mode=verify|seed|truncate

# Läufe
sudo -u www-data bash deploy/vps/run-lc-tests.sh                 # LaneCounter-Kategorie
sudo -u www-data php tests/run-all.php --list                    # Suiten auflisten
sudo -u www-data php tests/run-all.php --category=<kategorie>    # eine Kategorie
sudo -u www-data php tests/run-all.php --only=<substr>           # einzelne Suite
sudo -u www-data php tests/run-all.php                           # Gesamtlauf
sudo -u www-data php tests/run-all.php --strict                  # SKIP = Fehler (CI/Nachtlauf)

# Auswertung
ls -1 tests/_results/ ; cat tests/_results/aggregate.json
```

**Verwandte Dokumente:** `deploy/vps/DEPLOYMENT_CHECKLIST.md` (Einrichtung),
`docs/TEST_STRESS_REPORT.md` (Katalog & Messwerte), `docs/EVENT_DAY_SIMULATION.md` (Simulationsdetail).
