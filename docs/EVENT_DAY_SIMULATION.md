# Check Deck / LaneCounter – Veranstaltungstag-Simulation

- **Projekt:** 24h-Schwimmen (DLRG Sankt Augustin e.V.)
- **Testobjekt:** LaneCounter (PHP-Variante) im Zusammenspiel mit PHP-FPM/nginx und MariaDB
- **Suite:** `tests/lane_counter/03_event_day_simulation.php`
- **Stand:** 2026-12-01
- **Status:** Suite implementiert und lauffähig; **Messwerte werden auf einer Test-/Staging-Instanz erzeugt**
  (lokal scheitert die TLS-Prüfung, siehe Abschnitt 9).

---

## 1. Zweck und Scope

Die Suite bildet das **Verhalten und die Last eines Veranstaltungstages** nach: mehrere Bahnenzähler
(Browser/Tablet) fügen während des laufenden Events in kurzen Abständen Bahnen hinzu (Klick = `ADD`).
Geprüft wird, ob **App, Server und Datenbank** unter diesen Bedingungen stabil bleiben und **konsistent**
bleiben – inklusive Wiederholbarkeit über mehrere Parameterprofile ohne manuellen Eingriff.

**Abgedeckte Kernfunktionen:**

1. **16 simultane Bahnenzähler** (konfigurierbar) als je eigene Login-Session (→ eigener `clientID`).
2. **Vollständige Schwimmerdatensätze** vor Testbeginn (idempotenter Admin-Import), mit Verifikation.
3. **Wiederholbarkeit** ohne manuelles Cleanup (Stand 0 vor jedem Lauf + Teardown danach).
4. **Flexible Konfiguration** aller Parameter über eine JSON-Profildatei und `tests/.env.test`.

**Nicht Teil der Suite:** echte Produktivlast, Auto-Scaling, Cluster-Betrieb, UI-Rendering im Browser
(geprüft wird die Datenquelle der Anzeige via `GETB`/`GET`).

---

## 2. Testaufbau (Architektur)

```
                 +--------------------- 1 Prozess (PHP-CLI) ----------------------+
                 |  - Admin-Session (Seed / Gegenproben / Teardown)                |
Ablauf je Lauf:   |                                                                |
  1 Setup   ----->|  Login der N Zaehler -> N Cookie-Sessions (je eigener clientID) |
  2 Stand 0 ----->|  DB-Purge des Testnummernbands (falls Test-DB) ODER frisches Band
  3 Seed    ----->|  POST /admin  import_schwimmer  ->  GET (Tabelle) = Gegenprobe  |
  4 Taktn   ----->|  je Tick: N x POST /action [ADD] parallel via curl_multi         |
                 |  + Monitoring (RAM/Load) + Zwischenkonsistenz (laufende Mitte)  |
  5 Verify  ----->|  GET (bahnanzahl je Schwimmer) + get_checkAnzahlTable + GETB je Bahn
  6 Teardown----->|  delete_swimmer (alle Testnummern)                             |
                 +----------------------------------------------------------------+
```

- **Takt-Modell:** Pro „Tick" sendet **jeder** Zähler genau einen `ADD`-Klick; alle Klicks eines Ticks
  werden über `th_http_multi()` **parallel** abgesetzt. Danach folgt die Pause `interval_ms` (± `jitter_ms`).
  Ein `stagger_ms` sorgt optional für einen gestaffelten Start (Zähler treten nacheinander an).
- **Session-Isolation:** Jeder Zähler ist eine eigene Session/Cookie-Datei. Das ist bewusst so, weil das
  PHP-Session-Locking sonst parallele Requests **serialisieren** würde und keine echte Nebenläufigkeit entstünde.
- **Klick-Ziel (`swimmer_scope`):**
  - `per_counter` (Default): Jeder Zähler fügt bei **eigenen** Schwimmern auf **eigener** Bahn `c+1` hinzu
    (realistisch: ein Zähler je Bahn). Prüft Anzeige korrekt über `GETB` je Bahn.
  - `shared`: **Alle** Zähler fügen bei einem **gemeinsamen** Schwimmer-Pool hinzu. Damit wird bewusst der
    Read-Modify-Write in `aendere_bahnanzahl_um()` (Lesen → `bahnanzahl + n` → Schreiben) unter Nebenläufigkeit
    belastet, um **Lost Updates** aufzudecken.
- **Monitoring:** Pro Tick werden RAM-Auslastung (`th_ram_percent`) und Load (`th_load1`) erfasst (Maximum
  je Lauf). Zusätzlich Härtung über die Host-Schutzschwellen `TH_ABORT_*` (harter Abbruch des Laufs).
- **Konsistenz:** Nach dem Lauf wird je Schwimmer `bahnanzahl` gegen die **Summe der akzeptierten Klicks**
  gestellt und zusätzlich die serverseitige `get_checkAnzahlTable`-Prüfung (actions-Summe vs. `bahnanzahl`)
  ausgewertet. In der Laufmitte erfolgt eine weitere Zwischenprüfung.

---

## 3. Verzeichnis und Dateien

| Datei | Zweck |
| --- | --- |
| `tests/lane_counter/03_event_day_simulation.php` | Die Simulation (Setup → Test → Verifikation → Teardown, Mehrfachläufe) |
| `tests/lane_counter/event_day.profiles.json` | **Konfigurationsschnittstelle:** Parameterprofile (ohne Programmierkenntnisse) |
| `tests/lib/lanecounter.php` | Helfer (additiv): `lc_admin`, `lc_seed_swimmers`, `lc_spawn_counters`, `lc_click_add`, `lc_get_lane`, `lc_delete_swimmers`, `lc_check_bahnanzahlen` |
| `tests/.env.test.example` | Defaults der `TH_LC_SIM_*`-Parameter (Env-Ebene) |
| `tests/_results/lane_counter_03_event_day_simulation.json` | Ergebnis (Meta, Checks, Metriken, Findings, Resilience) |

Der LaneCounter-Code wird **nicht verändert**; die Suite ist rein additiv.

---

## 4. Konfigurationsparameter

### 4.1 Defaults über `tests/.env.test` (Umgebungs-Ebene)

| Parameter | Default | Wirkung |
| --- | --- | --- |
| `TH_LC_URL` | – | Basis-URL der LaneCounter-Instanz (Pflicht) |
| `TH_LC_USER` / `TH_LC_PASS` | `admin` / – | Admin-Testkonto (Seed/Teardown/Gegenproben) |
| `TH_LC_SIM_PROFILES_FILE` | `tests/lane_counter/event_day.profiles.json` | Pfad zur Profildatei (leer = Standardpfad) |
| `TH_LC_SIM_CLIENTS` | `16` | Anzahl simultaner Bahnenzähler |
| `TH_LC_SIM_SWIMMERS` | `4` | Schwimmer je Zähler (bzw. Poolgröße bei `shared`) |
| `TH_LC_SIM_INTERVAL_MS` | `1000` | Zeitabstand zwischen den Klick-Ticks |
| `TH_LC_SIM_JITTER_MS` | `250` | Zufällige Streuung des Intervalls (±) |
| `TH_LC_SIM_STAGGER_MS` | `0` | Gestaffelter Start der Zähler (Versatz je Zähler) |
| `TH_LC_SIM_DURATION_S` | `20` | Testdauer (Sekunden); für Volltag hochsetzen (z. B. 3600) |
| `TH_LC_SIM_CLICKS_PER_COUNTER` | `0` | Alternativ: feste Klickzahl je Zähler (`0` = Dauer nutzen) |
| `TH_LC_SIM_REPEATS` | `2` | Wiederholungen je Profil (Wiederholbarkeit) |
| `TH_LC_SIM_NUMBER_BASE` | `900000` | Startnummernband der Testschwimmer (fern der Echtdaten) |
| `TH_LC_SIM_SWIMMER_SCOPE` | `per_counter` | `per_counter` oder `shared` (Kontention) |
| `TH_LC_SIM_P95_MS` | `1500` | Obergrenze für p95 der Klick-Latenz |
| `TH_LC_SIM_MAX_ERROR_PERCENT` | `1.0` | maximale Fehlerrate der Klicks |
| `TH_LC_SIM_MAX_TICKS` | `100000` | Sicherheitsdeckel gegen unendliche Läufe |
| `TH_ABORT_RAM_PERCENT` / `TH_ABORT_LOAD` / `TH_ABORT_DISK_PERCENT` | `85` / `8.0` / `90` | Host-Schutzschwellen (harter Abbruch) |

### 4.2 Profile (Datei-Ebene, ohne Programmierkenntnisse)

Die Datei `tests/lane_counter/event_day.profiles.json` enthält ein Array `profiles`. **Jedes Profil
überschreibt** die Env-Defaults; fehlende Schlüssel fallen auf die `TH_LC_SIM_*`-Werte zurück.

Profil-Schlüssel: `name`, `clients`, `swimmers_per_counter`, `swimmer_scope`, `interval_ms`, `jitter_ms`,
`stagger_ms`, `duration_s`, `clicks_per_counter`, `repeats`, `number_base`, `p95_ms`, `max_error_percent`.

Mitgelieferte Profile:

| Profil | Zähler | Modus | Intervall | Dauer | Wiederholungen | Zweck |
| --- | --- | --- | --- | --- | --- | --- |
| `baseline` | 16 | per_counter | 1000 ms | 20 s | 2 | Normale Event-Last |
| `peak` | 16 | per_counter | 300 ms | 20 s | 2 | Spitzenlast (schnelle Klicks) |
| `contention` | 16 | shared | 250 ms | 15 s | 2 | Nebenläufigkeit auf gleichen Schwimmern (Lost-Update-Suche) |
| `staggered` | 16 | per_counter | 800 ms | 20 s | 1 | Gestaffelter Start (Versatz 120 ms) |

**Anpassen:** Werte direkt in dieser JSON ändern oder Profile ergänzen und die Suite erneut starten.
Ein alternatives Profilset lässt sich per `TH_LC_SIM_PROFILES_FILE=/pfad/zu/datei.json` verwenden.

---

## 5. Ablauf im Detail

1. **Setup:** Guardrails (`th_guard_environment`) prüfen, dass das Ziel ein Test-/Staging-Hinweis trägt;
   Zieltests über `th_require_target`; Admin-Login. Host-Vorabprüfung gegen `TH_ABORT_*`.
2. **Stand 0** je Lauf: Testnummernband `[bandStart, bandStart+span)` wird – falls die Test-DB erreichbar ist –
   per `DELETE` aus `actions` und `schwimmer` geleert. Ohne DB-Zugriff wird stattdessen ein **frisches
   Zufallsband** innerhalb des reservierten Bereichs gewählt (keine Kollision mit Vorläufen).
3. **Schwimmer vor Testbeginn:** `POST /admin {action: import_schwimmer}` legt alle Testnummern an; danach
   bestätigt ein `GET` (komplette Tabelle), dass jeder Datensatz existiert (`check` mit Schweregrad `hoch`).
   Fehlt auch nur ein Datensatz, wird der Lauf übersprungen.
4. **Simulation:** Takt-Schleife über `ticks`; pro Tick `N` parallele `ADD`-Klicks; Monitoring und
   Zwischenkonsistenz (Laufmitte); harter Abbruch bei Host-Schwelle.
5. **Verifikation:**
   - `bahnanzahl` je Schwimmer == Summe akzeptierter Klicks (kein Lost-Update),
   - `get_checkAnzahlTable` liefert im Testbereich keine Abweichung,
   - `GETB` je Bahn liefert die erwarteten Schwimmer (nur `per_counter`).
6. **Teardown:** alle Testschwimmer werden per `delete_swimmer` entfernt → nächster Lauf startet sauber.

**Wiederholbarkeit:** Ein Testlauf genügt den Erfolgskriterien nur, wenn er sich **beliebig oft** ohne
manuellen Eingriff wiederholen lässt. Das wird durch (2) Stand 0 + (6) Teardown und durch `repeats ≥ 2`
je Profil abgesichert.

---

## 6. Erfolgskriterien und deren Prüfung

| Kriterium | Prüfung in der Suite | Schweregrad bei Fehlschlag |
| --- | --- | --- |
| Alle Klickaktionen fehlerfrei | `serverErrors == 0` und `error_rate < TH_LC_SIM_MAX_ERROR_PERCENT` | hoch |
| App zeigt Bahnen korrekt an | `GETB` je Bahn == erwartete Schwimmerzahl | mittel |
| Server bleibt stabil | kein Host-Abbruch; p95 `< TH_LC_SIM_P95_MS` | mittel / hoch |
| DB bleibt konsistent | `bahnanzahl == akzeptierte Klicks`; `get_checkAnzahlTable` abweichungsfrei | kritisch |
| Beliebig oft wiederholbar | `repeats ≥ 2` ohne manuelles Cleanup (Stand 0 + Teardown) | – |
| Parameter ohne Code ändern | JSON-Profil + `TH_LC_SIM_*` (Abschnitt 4) | – |

Zusätzlich erzeugt die Suite einen **Resilienz-Score (0–4, Ampel)** und strukturierte **Findings**.
Exit-Codes: `0` = OK, `1` = FAIL, `2` = SETUP, `3` = SKIP.

---

## 7. Ausführung

```powershell
# Voraussetzungen: tests/.env.test vorhanden (TH_LC_URL, TH_LC_USER, TH_LC_PASS, Ziel-DB).
php tests/lane_counter/03_event_day_simulation.php

# Nur diese Kategorie im Gesamtlauf (Suite wird per glob automatisch gefunden):
php tests/run-all.php --category=lane_counter
```

Auf dem VPS gilt wie bei den übrigen LaneCounter-Suiten: **zwingend auf der Test-/Staging-Instanz
ausführen** (lokale TLS-Interferenzen, siehe Abschnitt 9). Deployment der Suite auf den VPS wie gehabt
über `push-lc-tests.ps1` / `run-lc-tests.sh`.

---

## 8. Ergebnisse

Ergebnisdatei: **`tests/_results/lane_counter_03_event_day_simulation.json`**
(je Profil/Lauf: Latenz-Perzentile, RPS, Fehlerrate, Lost-Updates, DB-Abweichungen, Host-RAM/-Load, Dauer).

### Messwerte (ausstehend – auf Test-/Staging-Instanz zu erzeugen)

| Profil#Lauf | Zähler | Modus | Anfragen | RPS | Fehlerrate | p50 | p95 | p99 | Lost | DB-Abw. | RAM-Max | Load-Max |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| baseline#1 | 16 | per_counter | – | – | – | – | – | – | – | – | – | – |
| baseline#2 | 16 | per_counter | – | – | – | – | – | – | – | – | – | – |
| peak#1 | 16 | per_counter | – | – | – | – | – | – | – | – | – | – |
| contention#1 | 16 | shared | – | – | – | – | – | – | – | – | – | – |
| staggered#1 | 16 | per_counter | – | – | – | – | – | – | – | – | – | – |

> Die Werte werden automatisch befüllt, sobald die Suite gegen eine erreichbare Testinstanz läuft.
> Hier bitte die tatsächlichen Werte aus der JSON-Ergebnisdatei eintragen.

---

## 9. Bewertung und technische Hinweise

- **Erwartung `per_counter`:** disjunkte Schwimmer je Zähler → keine Nebenläufigkeit auf demselben Datensatz;
  Bahnanzahl muss exakt der Klickzahl entsprechen. Hier werden v. a. Durchsatz, Latenz und Stabilität bewertet.
- **Erwartung `shared`:** mehrerer Zähler schreiben auf **denselben** Schwimmer. Da
  `aendere_bahnanzahl_um()` ein **Read-Modify-Write ohne Sperre** (`SELECT bahnanzahl` → `UPDATE`) ausführt,
  ist hier ein **Lost-Update-Risiko** zu erwarten. Ein positive Abweichung `bahnanzahl < Klicks` bzw.
  Einträge in `get_checkAnzahlTable` sind ein **reales Finding** (kein Testfehler).
  - **Empfohlene Härtung (LaneCounter, freigabepflichtig):** atomarer Inkrement
    `UPDATE schwimmer SET bahnanzahl = bahnanzahl + ?, auf_bahn = ? WHERE nummer = ?` **oder**
    Transaktion mit `SELECT … FOR UPDATE`, ergänzt durch einen Retry bei Deadlocks.
- **Lokale Grenze:** Wie bei den übrigen LaneCounter-Lasttests scheitert der lokale Lauf häufig an der
  TLS-Prüfung (z. B. Interferenz durch lokalen Virenscanner/Proxy). Deshalb **auf dem VPS/Staging ausführen**.
- **Speicherbedarf:** Der Lauf hält nur die N Cookie-Sessions und die Latenzliste im RAM; das Volumen ist
  über `TH_LC_SIM_MAX_TICKS` gedeckelt. Die Host-Schutzschwellen brechen bei Überlast ab.

---

## 10. Annahmen und Grenzen

- Ein Modell-„Veranstaltungstag" wird über `duration_s` bzw. `clicks_per_counter` skaliert; ein echter
  Mehrstundenlauf ist über `TH_LC_SIM_DURATION_S` (z. B. `3600`) oder ein Profil mit langer Dauer abbildbar.
- Testdaten leben ausschließlich im reservierten Nummernband (`TH_LC_SIM_NUMBER_BASE` + 900000er-Region),
  fern der Echtdaten; der Admin-Import ist idempotent.
- Die Check-Deck-Anzeige (`json_live.php`) wird optional als Smoke-Test geprüft, wenn `TH_BASE_URL` sowie
  `TH_USER_ADMIN`/`TH_PASS_ADMIN` gesetzt sind; die vollständige Brücken-Verifikation (`lc_bindung` →
  `bahn_ereignisse`) ist **nicht** Teil dieser Suite, sondern der eigenen Suite
  `tests/functional/09_bridge_e2e.php`.
- **Abgrenzung:** Die reinen Ausfall-/Offline-Szenarien der Zählgeräte (gepufferte Klicks während eines
  Verbindungsabbruchs, Reconnect-Idempotenz, Uhrenversatz, optionaler App-Neustart) prüft die Suite
  `tests/lane_counter/04_resilience_outage.php`. Die Veranstaltungstag-Simulation bildet dagegen den
  **Normalbetrieb** unter Last ab.
