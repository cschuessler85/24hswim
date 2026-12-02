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
| `lane_counter` | Aktionsroute-Last, paralleler ADD-Burst, **Veranstaltungstag-Simulation** (`03_event_day_simulation.php`), **Resilienz/Offline-Reconnect** (`04_resilience_outage.php`) | LaneCounter |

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
# Lädt die Top-Level-Skripte (run-all.php, reset_test_data.php), tests/lib/, die Vorlage
# .env.test.example sowie ALLE Testkategorien (lane_counter inkl. event_day.profiles.json,
# functional, security, infra, load, stress) und deploy/vps/run-lc-tests.sh hoch.
# NICHT kopiert werden .env.test (schützt die Server-Konfiguration) und _results.
pwsh .\deploy\vps\push-lc-tests.ps1 -Vps <user@host> -Run
```

- `-Vps <user@host>`: z. B. `deploy@vps.example.org` (Platzhalter!).
- `-Remote`: Zielwurzel, Default `/var/www/checkdeck`.
- `-Identity`: Pfad zum privaten SSH-Key (optional).
- `-Category <name>`: nur **eine** Kategorie übertragen (`lane_counter`, `functional`, `security`,
  `infra`, `load`, `stress`); ohne Angabe werden alle geladen.
- `-Run`: startet nach dem Upload direkt `run-lc-tests.sh` (LaneCounter-Kategorie).

> Für die Brücken-E2E-Suite (`functional/09_bridge_e2e.php`) genügt der Standard-Upload; ein
> `-Category functional` beschleunigt einzelne Nachläufe.

### Weg B – Direkt auf dem Server (nur bei Git-Checkout)

```bash
# Funktioniert NUR, wenn /var/www/checkdeck ein Git-Clone ist.
cd /var/www/checkdeck && git fetch --all && git pull --rebase
ls tests/ tests/lib/ tests/lane_counter/   # Struktur prüfen
```

> **Wichtig:** Der VPS wird laut Deployment-Checkliste per **scp/rsync** befüllt und ist in der Regel
> **kein** Git-Checkout (`fatal: not a git repository`). Dann `git pull` nicht verwenden, sondern
> **Weg A** (Push-Skript) nutzen – oder einmalig die benötigten Ordner per `scp` hochladen.
> Die App selbst muss für reine Test-/Doku-Änderungen **nicht** neu deployt werden.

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

# --- Resilienz/Offline-Reconnect (lane_counter/04_resilience_outage.php) ---
TH_LC_RESILIENCE_FLUSH=8         # gepufferte ADDs nach Offline-Phase (1-8)
TH_LC_RESILIENCE_EXTRA=6         # Zusatz-ADDs im Mehrfach-Flush-Szenario (3-9)
# Optionaler App-Neustart (Szenario E) – nur nach Freigabe auf 1 setzen:
TH_RESILIENCE_ALLOW_SERVICE_RESTART=0
TH_RESILIENCE_RESTART_CMD=
TH_RESILIENCE_RECOVERY_WAIT_S=30

# --- Brücken-E2E (functional/09_bridge_e2e.php) ---
TH_LC_BRIDGE_EVENTS=3            # gespiegelte ADD-Ereignisse je Brücken-Lauf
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

### 7.6 Resilienz-Suite im Detail (`lane_counter/04_resilience_outage.php`)

Deckt die von Corbi benannten Ausfall-/Störungsszenarien der Zählgeräte ab (nur lesend per GET-Aktion
gegengeprüft, kein externer DB-Zugriff):

| Szenario | Störung | Prüfaussage |
| --- | --- | --- |
| A | Offline-Phase: Klicks werden im Client gepuffert, Send scheitert | Nach dem **Reconnect** ist `bahnanzahl` um genau die gepufferten Klicks (`TH_LC_RESILIENCE_FLUSH`) gestiegen |
| B | Reconnect sendet denselben Puffer versehentlich **erneut** | `bahnanzahl` bleibt unverändert (serverseitige Idempotenz über Zeitstempel+Kommando+Parameter) |
| C | Mehrere Flush-/Teil-Offline-Zyklen (3 Chunks) | Kumulativ exakt `FLUSH + EXTRA` Klicks, keine Doppelzählung, keine 5xx |
| D | **Uhrenversatz**: zwei Geräte senden identischen Zeitstempel (Kollision) | Kein Serverfehler; Delta wird als Metrik erfasst. `delta == 1` → niedrig-Finding `LC-RES` (bekanntes Risiko: Gerätezeit im Idempotenzschlüssel) |
| E | **App-Neustart** (nur mit `TH_RESILIENCE_ALLOW_SERVICE_RESTART=1` **und** `TH_RESILIENCE_RESTART_CMD`) | Nach dem Neustart ist die LaneCounter innerhalb `TH_RESILIENCE_RECOVERY_WAIT_S` wieder erreichbar und verarbeitet weiter. Ohne Freigabe → SKIP |

Erwartete Resilience-Ampel: `ok=4, warn=2, fail=0`. Szenario E bleibt bewusst abgeschaltet
(invasiv; nur in einem Wartungsfenster mit expliziter Freigabe aktivieren).

### 7.7 Brücken-E2E im Detail (`functional/09_bridge_e2e.php`)

Ende-zu-Ende-Prüfung der LaneCounter-Brücke gegen die **echte** Test-DB (Check Deck + LaneCounter):

1. Freie Testnummer im Band `TH_LC_NUMBER_BASE` reservieren.
2. Teilnehmer mit bezahlter, reservierter Startnummer anlegen → Brücken-Lauf (`bridge.php`, `action=run`)
   → Bindungszeile in `lc_bindung` + Live-Zeile in `schwimmer` erwartet.
3. `TH_LC_BRIDGE_EVENTS` ADDs auf der Testinstanz auslösen → zweiter Brücken-Lauf.
4. **Spiegelung** prüfen: `bahn_ereignisse` enthält genau diese Ereignisse (`quelle_action_id`).
5. **Idempotenz:** dritter Lauf erzeugt keine Duplikate; Wasserzeichen `letzte_action_id`
   ≥ `MAX(quelle_action_id)`.
6. **Nicht-Vererbung:** Bindungswechsel (`startnummer=NULL` → neuer Teilnehmer) setzt die Bahnen
   zurück; der neue Teilnehmer erbt keine alten Ereignisse.
7. Teardown entfernt alle Testzeilen (`bahn_ereignisse`, `lc_bindung`, `schwimmer`, Teilnehmer).

Voraussetzungen: konfigurierte Brücke (sonst SKIP), Check-Deck-Admin-Login, LaneCounter-Login.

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
- **Offline-Resilienz:** nach Reconnect/erneutem Senden exakt die gepufferten Klicks, keine
  Doppelzählung, keine 5xx (Suite `04_resilience_outage.php`).
- **Brücke:** Teilnehmerübernahme, Ereignis-Spiegelung, Wasserzeichen-Idempotenz und
  Nicht-Vererbung bei Nummernwechsel (Suite `09_bridge_e2e.php`).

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

# Brücken-Testzeilen prüfen (erwartet: 0).
mariadb -u cd_app -p -h 127.0.0.1 <TH_DB_NAME> \
  -e "SELECT COUNT(*) FROM lc_bindung WHERE nummer >= 900000; \
      SELECT COUNT(*) FROM bahn_ereignisse WHERE nummer >= 900000;"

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
| SKIP „Resilienz: Server-Neustart" | `TH_RESILIENCE_ALLOW_SERVICE_RESTART` nicht gesetzt | Erwartet (nicht-invasiv). Für einen echten Neustart-Test: Wert `1`, `TH_RESILIENCE_RESTART_CMD` setzen und im Wartungsfenster ausführen. |
| FAIL im Resilienz-Szenario E | LaneCounter nach Neustart nicht erreichbar | `TH_RESILIENCE_RECOVERY_WAIT_S` erhöhen; Neustart-Befehl/Service-Status (`systemctl status`) prüfen. |
| SKIP in `09_bridge_e2e` | Brücke nicht konfiguriert oder Ziel-Logins fehlen | `LC_DB_USER`/`LC_DB_PASS` bzw. `TH_USER_ADMIN`/`TH_LC_USER` prüfen; SKIP-Grund im `<suite>.json`. |

---

## 11. Wiederholbarkeit

- Läufe sind beliebig wiederholbar: Test-Schwimmer werden idempotent angelegt und im Teardown entfernt;
  der Nummernbereich ist reserviert (`TH_LC_*_NUMBER_BASE`).
- Für einen komplett sauberen Start: `php tests/reset_test_data.php --mode=truncate` **vor** dem Lauf
  (nur Test-DB!), danach `--mode=seed`.
- Die Veranstaltungstag-Simulation nutzt mehrere Parameterprofile (`event_day.profiles.json`) und
  wiederholt jedes Profil gemäß `repeats` – ohne Code-Änderung.
- Die Resilienz-Suite (`04_resilience_outage.php`) und die Brücken-E2E (`09_bridge_e2e.php`) sind
  ebenfalls additiv und idempotent; sie räumen ihre Test-Schwimmer/-Zeilen im Teardown wieder auf.
  Die vom Resilienz-Test erzeugten `actions`-Einträge können mangels Löschroute auf der Testinstanz
  verbleiben (hohes Nummernband, unkritisch). Szenario E (App-Neustart) nur nach expliziter Freigabe.

---

## 12. Anhang – Kommando-Kurzreferenz

```bash
# Upload (Windows) – alle Kategorien; mit -Category nur eine
pwsh .\deploy\vps\push-lc-tests.ps1 -Vps <user@host> -Run
pwsh .\deploy\vps\push-lc-tests.ps1 -Vps <user@host> -Category functional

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
