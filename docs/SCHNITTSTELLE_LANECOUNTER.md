# Schnittstelle Check Deck ↔ LaneCounter

Technische Beschreibung der gemeinsamen Datenbankschnittstelle zwischen **Check Deck**
(Eventmanager, Verantwortung: Corbi) und **LaneCounter** (Bahnzähler, Verantwortung: Peter).

Adressat: Entwickler des LaneCounter. Ziel: Beide Anwendungen arbeiten ohne direkte
Programm-zu-Programm-Kommunikation, sondern **ausschließlich über die gemeinsame MySQL-Datenbank**.

---

## 1. Grundprinzip

Beide Anwendungen laufen auf demselben Server und teilen sich **eine** Datenbank
(`dlrg_schwimmen`). Es gibt keine HTTP-Schnittstelle und keinen API-Aufruf zwischen ihnen.
Der Datenaustausch erfolgt über Tabellen:

- **Check Deck schreibt** die bezahlten Teilnehmer als „Soll" in die LaneCounter-Tabelle
  `schwimmer` und pflegt die Bindungs- und Ereignistabellen.
- **LaneCounter schreibt** seine Zählereignisse in `actions` und führt `schwimmer`
  (Live-Felder) und `clients`/`benutzer`.
- Die Übernahme läuft als Brückenskript (`live_app/scripts/lc_bridge.php`, jede Minute per Cron).

---

## 2. Tabellen-Übersicht und Verantwortlichkeiten

| Tabelle            | Angelegt von | Lesen (Check Deck) | Schreiben (Check Deck) | LaneCounter |
| ------------------ | ------------ | ------------------ | ---------------------- | ----------- |
| `benutzer`         | LaneCounter  | –                  | –                      | Voll        |
| `clients`          | LaneCounter  | –                  | –                      | Voll        |
| `schwimmer`        | LaneCounter  | über Brücke        | über Brücke            | Live-Felder |
| `actions`          | LaneCounter  | über Brücke        | –                      | Voll        |
| `teilnehmer`       | Check Deck   | Check Deck         | Check Deck             | –           |
| `lc_bindung`       | Check Deck   | –                  | über Brücke            | –           |
| `bahn_ereignisse`  | Check Deck   | Check Deck/Brücke  | Check Deck/Brücke      | –           |

„über Brücke" bedeutet: Der Zugriff erfolgt innerhalb des Bridge-Skripts mit dem
Brücken-Datenbankbenutzer `cd_bridge` (siehe Abschnitt 6).

---

## 3. LaneCounter-seitige Tabellen im Detail

Struktur exakt wie in `php/db.php` → `init_db()` (identische Abschrift zur Vorabanlage auf dem
VPS: `deploy/vps/lanecounter_schema.sql`).

### `schwimmer`

| Spalte                   | Typ          | Bedeutung                                                       |
| ------------------------ | ------------ | --------------------------------------------------------------- |
| `nummer`                 | INT PK       | Startnummer (= `teilnehmer.startnummer`)                        |
| `vorname`, `nachname`    | TEXT         | Stammdaten, werden von der Brücke überschrieben                 |
| `istKind`                | INT          | 1 = Kind (Brücke invertiert `teilnehmer.volljaehrig`)           |
| `gruppe`                 | TEXT         | Teamname                                                        |
| `bahnanzahl`             | INT          | **Live-Feld** des Zählers – wird von der Brücke nur beim Reset gesetzt |
| `strecke`, `auf_bahn`    | INT          | **Live-Felder** – bleiben unter der Kontrolle des Zählers       |
| `aktiv`                  | TINYINT(1)   | **Live-Feld**                                                   |
| `erstellt_von_client_id` | INT, nullable | FK auf `clients(id)`                                            |

> **Wichtig (`erstellt_von_client_id`):** Die Spalte hat einen Fremdschlüssel auf `clients(id)`.
> Beim Anlegen einer Zeile muss hier **`NULL`** übergeben werden, wenn kein gültiger Client
> vorliegt – **niemals `0`**. `insertOrUpdateSchwimmer()` in `php/db.php` verwendet aktuell
> `(int)($kwargs['erstellt_von_client_id'] ?? 0)`; der Wert `0` verletzt den Fremdschlüssel.
> Empfehlung: auf `null` statt `0` zurückfallen.

### `actions`

| Spalte        | Typ          | Bedeutung                                                   |
| ------------- | ------------ | ----------------------------------------------------------- |
| `id`          | INT PK AI    | Fortlaufende Ereignis-ID (dient Check Deck als Wasserzeichen) |
| `benutzer_id` | INT FK       | Bediener                                                     |
| `client_id`   | INT FK       | Zähler-Client                                                |
| `zeitstempel` | TEXT         | Zeitpunkt der Aktion                                         |
| `kommando`    | TEXT         | Aktionsart, u. a. `ADD`                                      |
| `parameter`   | TEXT         | JSON-Payload (siehe unten)                                   |

**Format `parameter` bei `kommando = 'ADD'`:**

```json
[nummer, anzahl, bahnnr]
```

- `nummer` = Startnummer (Integer > 0)
- `anzahl` = **vorzeichenbehaftete** Bahnenzahl; LaneCounter protokolliert auch Rücknahmen (`-1`)
- `bahnnr` = betroffene Bahn

**Format `zeitstempel`:** UTC im ISO-8601-Format mit `Z`-Suffix, erzeugt per
`new Date().toISOString()` (z. B. `2026-06-13T14:03:21.123Z`).

> **Zeitzone:** Check Deck rechnet diese UTC-Werte beim Spiegeln in die Serverlokalzeit
> (`Europe/Berlin`) um. Die Zeitfenster-Tabelle `lane_timeframes` verwendet lokale Uhrzeiten
> **ohne** Zeitzone. Bitte das UTC-Format beibehalten – eine Umstellung auf lokale Zeit ohne
> Suffix würde die Zeitfensterzuordnung verschieben.

---

## 4. Check-Deck-seitige Tabellen im Detail

### `teilnehmer` (Auszug, Soll-Quelle)

Nur Teilnehmer mit `bezahlt = 1` **und** `startnummer IS NOT NULL AND startnummer > 0` sind Teil
des „Solls". Relevant für die Brücke: `vorname`, `nachname`, `volljaehrig`, `teamname`,
`startnummer`, `geschwommene_bahnen`.

### `lc_bindung` (Bindungstabelle)

| Spalte            | Typ                    | Bedeutung                                                   |
| ----------------- | ---------------------- | ----------------------------------------------------------- |
| `nummer`          | INT PK                 | Startnummer                                                  |
| `teilnehmer_id`   | INT                    | aktuell gebundener Check-Deck-Teilnehmer                     |
| `zeitpunkt`       | TIMESTAMP              | letzte Bindung/Aktualisierung                                |
| `letzte_action_id`| INT NOT NULL DEFAULT 0 | **Wasserzeichen** = höchste bereits gespiegelte `actions.id` |

### `bahn_ereignisse` (Ereignis-Spiegel)

| Spalte             | Typ          | Bedeutung                                        |
| ------------------ | ------------ | ------------------------------------------------ |
| `id`               | INT PK AI    | –                                                |
| `teilnehmer_id`    | INT FK       | Check-Deck-Teilnehmer (ON DELETE CASCADE)        |
| `nummer`           | INT          | Startnummer des Ereignisses                      |
| `zeitstempel`      | DATETIME     | **lokale** Ereigniszeit (Europe/Berlin)          |
| `bahnen`           | INT          | vorzeichenbehaftete Bahnenzahl                   |
| `quelle_action_id` | INT UNIQUE   | verweist auf `actions.id` (Idempotenz-Schlüssel) |

---

## 5. Ablauf des Brückenlaufs

Das Skript `live_app/scripts/lc_bridge.php` (Cron: jede Minute) führt in dieser Reihenfolge aus:

1. **Soll ermitteln:** alle bezahlten Teilnehmer mit Startnummer.
2. **Ist ermitteln:** aktuell gebundene Nummern aus `lc_bindung` samt Wasserzeichen.
3. **Ereignis-Spiegel (Flush):** alle neuen `ADD`-Ereignisse aus `actions` mit
   `id >  Wasserzeichen` und `id <= Obergrenze` (`MAX(actions.id)`) personenbezogen nach
   `bahn_ereignisse` schreiben. Zeitstempel UTC → lokal. Dies geschieht **vor** dem
   Bindungsabgleich, damit die Bahnen einer Nummer noch ihrem bisherigen Inhaber zugeordnet werden.
4. **Bindungsabgleich** (Transaktion):
   - neue Nummer → Zeile in `schwimmer` anlegen bzw. eine vorhandene (vom Zähler erzeugte) Zeile
     übernehmen (Live-Felder bleiben erhalten);
   - Nummernwechsel → Live-Felder der Zeile werden zurückgesetzt und der Bahnenstand des
     Vorgängers wird gesichert;
   - Nummer fällt aus dem Soll → Zeile wird entfernt, ihr `bahnanzahl`-Stand wird nach
     `teilnehmer.geschwommene_bahnen` übertragen.
5. **Rückschreiben:** die gesammelten Bahnenstände werden über die Check-Deck-Verbindung in
   `teilnehmer.geschwommene_bahnen` geschrieben.

### Wasserzeichen (`lc_bindung.letzte_action_id`)

Das Wasserzeichen ist der Idempotenz-Mechanismus des Spiegels:

- Neue/neu vergebene Bindungen starten mit dem **aktuellen** `MAX(actions.id)`, damit ein neuer
  Inhaber nie die Bahnen des Vorgängers erbt.
- Nach dem Spiegeln wird das Wasserzeichen **nur bis zur höchsten tatsächlich erfolgreich
  gespiegelten `action_id`** vorgerückt. Schlägt ein Ereignis fehl (oder hat es einen unlesbaren
  Zeitstempel), bleibt es stehen, damit der nächste Lauf das Ereignis erneut verarbeitet.
  Die Eindeutigkeit von `quelle_action_id` verhindert dabei ein Doppel-Eintragen.

---

## 6. Datenbankbenutzer und Rechte

Beide Anwendungen nutzen getrennte Benutzer (alle `@'127.0.0.1'`), angelegt über
`deploy/vps/setup_db_users.sql`:

| Benutzer     | Zweck        | Rechte (Kurzfassung)                                                        |
| ------------ | ------------ | --------------------------------------------------------------------------- |
| `cd_bridge`  | Brücke       | `SELECT` auf `teilnehmer`, `actions`, `bahn_ereignisse`; `SELECT,INSERT,UPDATE,DELETE` auf `schwimmer`, `lc_bindung` |
| `lc_app`     | LaneCounter  | `SELECT,INSERT,UPDATE,DELETE` auf `benutzer`, `clients`, `schwimmer`, `actions` |

> **Hinweis zum `bahn_ereignisse`-SELECT von `cd_bridge`:** Die Brücke prüft per
> `information_schema.TABLES`, ob der Spiegel existiert. MariaDB listet eine Tabelle nur, wenn der
> Benutzer auf ihr irgendein Privileg besitzt – daher ist das lesende Recht fachlich erforderlich.

---

## 7. Empfehlungen an LaneCounter (Nacharbeit)

1. **`init_db()` im Requestpfad abschalten.** `php/index.php` ruft `init_db()` bei **jedem**
   Request auf. Auf dem VPS sind die Tabellen bereits einmalig vorab angelegt
   (`lanecounter_schema.sql`); `lc_app` besitzt bewusst **kein** `CREATE`. Jeder Aufruf
   protokolliert dadurch einen harmlosen Rechte-Fehler. Vorschlag: ein Schalter (z. B.
   `auto_init_db` in `config.json`), der die automatische Schema-Anlage im Requestpfad überspringt.
2. **`erstellt_von_client_id` niemals `0` übergeben.** Siehe Abschnitt 3 (`schwimmer`). Bei
   fehlendem Client `NULL` schreiben.
3. **UTC-Zeitstempel beibehalten.** Siehe Abschnitt 3 (`actions.zeitstempel`).
4. **Schema-Sync:** Änderungen an `init_db()` bitte mitteilen, damit
   `deploy/vps/lanecounter_schema.sql` (identische Abschrift) nachgezogen wird.

---

## 8. Änderungen an der Schnittstelle

Da beide Anwendungen dieselbe Datenbank teilen, sind folgende Änderungen **koordiniert**
vorzunehmen:

- neue/umbenannte Spalten in `schwimmer` oder `actions`,
- Änderungen am `parameter`-Format der `ADD`-Aktionen,
- Änderungen am Zeitstempel-Format,
- zusätzliche `kommando`-Werte, die Check Deck auswerten soll.

Abstimmung jeweils mit Corbi (Check Deck), damit Brücke, Schema und Doku synchron bleiben.
