# Technische Softwaredokumentation

## Modul: `tools.build_all` (cli-script)
**Datei:** `docs/build.py`  
**Zweck:** Erzeugt mit einem einzigen Aufruf alle Doku-Artefakte (HTML plus beide Markdown-Dateien).

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf ueber Python (python build.py [projekt_pfad]) |
| **Eingaben (`@doc-input`)** | Quellcodedateien mit @doc-Kommentarbloecken |
| **Ausgaben (`@doc-output`)** | DOKUMENTATION.html, SOFTWARE-DOKU.md und BEDIENUNGSANLEITUNG.md im Ordner docs |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Projektdateien rekursiv und schreibt drei Dateien ins Dateisystem |

### Funktionen
#### `tools.build_all.main`
Parst das Projekt einmalig und schreibt HTML- sowie Markdown-Dokumentation in den docs-Ordner.

**Parameter:**
- `Keine.`

**Rückgabe:** `None`

> **Hinweis:** Ohne Argument wird der Projektordner (Elternverzeichnis von docs) als Wurzel verwendet.

---

## Modul: `tools.doc_parser` (shared-library)
**Datei:** `docs/doc_parser.py`  
**Zweck:** Zentraler Parser fuer @doc-Marker; liest den Quellcode einmalig und liefert eine einheitliche Modulstruktur fuer alle Renderer.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Import durch docs/docs.py (HTML-Renderer), docs/gem.py (Markdown-Renderer) und docs/build.py. |
| **Eingaben (`@doc-input`)** | Quellcodedateien (.php, .js, .py, .css, .html) mit @doc-Kommentarbloecken. |
| **Ausgaben (`@doc-output`)** | Liste normalisierter Modul-Dictionaries inklusive eingeklappter Proxy-Routen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Projektdateien rekursiv vom Dateisystem. |

### Logikabschnitte & Abläufe
#### Abschnitt `config`
- **Zweck:** Definiert Ausschlussregeln, erlaubte Dateiendungen und Listen-Marker gemaess Standard.

### Funktionen
#### `tools.doc_parser.is_excluded`
Prueft, ob eine Datei laut Kommentarstandard von der Extraktion ausgeschlossen ist.

**Parameter:**
- `Path file_path Zu pruefender Dateipfad.`

**Rückgabe:** `bool True bei Ausschluss (vendor, generierte Doku-Artefakte, *.min.js oder nicht unterstuetzte Dateiendung).`

#### `tools.doc_parser.extract_doc_blocks`
Liest eine Quellcodedatei und fasst zusammenhaengende @doc-Zeilen zu Doku-Objekten zusammen.

**Parameter:**
- `Path file_path Pfad zur Quellcodedatei.`

**Rückgabe:** `list Liste der extrahierten Doku-Bloecke als Dictionaries.`

#### `tools.doc_parser.attach_proxies`
Klappt Proxy-Module unter ihr Zielmodul, damit oeffentliche Routen nicht doppelt als eigenes Modul erscheinen.

**Parameter:**
- `list modules Liste der geparsten Modul-Dictionaries.`

**Rückgabe:** `list Sichtbare Module; aufgeloeste Proxy-Module haengen als Liste "proxies" am Zielmodul.`

> **Hinweis:** Ein Modul gilt als Proxy, wenn sein @doc-source auf den Dateipfad eines anderen Moduls zeigt.

#### `tools.doc_parser.parse_project`
Durchsucht das Projektverzeichnis rekursiv und gruppiert Doku-Bloecke nach Modulen.

**Parameter:**
- `Path root_dir Wurzelverzeichnis des zu dokumentierenden Projekts.`

**Rückgabe:** `list Strukturierte, normalisierte Liste aller sichtbaren Module inklusive Sektionen, Funktionen und UI-Flows.`

---

## Modul: `tools.build_docs` (cli-script)
**Datei:** `docs/docs.py`  
**Zweck:** Rendert die vom gemeinsamen Parser gelieferten @doc-Marker als eigenstaendige, offline-faehige Single-File-HTML-Dokumentation mit Suche und Tab-Navigation.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf ueber Python (python docs.py [projekt_pfad] [ausgabe_datei.html]) |
| **Eingaben (`@doc-input`)** | Quellcodedateien (.php, .js, .py, .css, .html) mit @doc-Kommentarbloecken |
| **Ausgaben (`@doc-output`)** | Alleinlaufaehige HTML-Datei (Standard: DOKUMENTATION.html) mit Bedienungsanleitung und Softwaredoku |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Projektdateien rekursiv und schreibt eine HTML-Datei ins Dateisystem |

### Funktionen
#### `tools.build_docs.esc`
Maskiert HTML-Sonderzeichen fuer eine sichere Darstellung im Browser.

**Parameter:**
- `Any text Eingabewert.`

**Rückgabe:** `str HTML-maskierter String.`

#### `tools.build_docs.render_html`
Baut aus den geparsten Modulen ein einzelnes, selbststaendiges HTML5-Dokument mit Live-Suche und Tab-Navigation.

**Parameter:**
- `list modules Liste der geparsten Modul-Dictionaries.`

**Rückgabe:** `str Vollstaendiger HTML-Code als String.`

---

## Modul: `tools.build_docs_md` (cli-script)
**Datei:** `docs/gem.py`  
**Zweck:** Rendert die vom gemeinsamen Parser gelieferten @doc-Marker als Markdown-Softwaredokumentation und Click-to-Click-Bedienungsanleitung.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf ueber Python (python gem.py <projekt_pfad>) |
| **Eingaben (`@doc-input`)** | Quellcodedateien im Projektverzeichnis mit @doc-Kommentarbloecken |
| **Ausgaben (`@doc-output`)** | SOFTWARE-DOKU.md und BEDIENUNGSANLEITUNG.md |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Projektdateien rekursiv und schreibt zwei Markdown-Dateien ins Arbeitsverzeichnis |

### Funktionen
#### `tools.build_docs_md.generate_software_docs`
Erzeugt den Markdown-Inhalt fuer die technische Softwaredokumentation.

**Parameter:**
- `list modules Liste der geparsten Modul-Dictionaries.`

**Rückgabe:** `str Fertig formatierter Markdown-String fuer SOFTWARE-DOKU.md.`

#### `tools.build_docs_md.generate_user_manual`
Erzeugt eine Click-to-Click-Bedienungsanleitung aus allen @doc-ui-flow-Bloecken.

**Parameter:**
- `list modules Liste der geparsten Modul-Dictionaries.`

**Rückgabe:** `str Fertig formatierter Markdown-String fuer BEDIENUNGSANLEITUNG.md.`

---

## Modul: `live_app.admin` (page-controller)
**Datei:** `live_app/admin.php`  
**Zweck:** Steuert die interne Admin-Oberflaeche, Formularaktionen und AJAX-Endpunkte fuer Teilnehmer, Teams und Auditdaten.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf durch berechtigte Benutzer oder AJAX-Clients. |
| **Eingaben (`@doc-input`)** | Session, Berechtigungen, Formulareingaben, CSRF-Token und Datenbank. |
| **Ausgaben (`@doc-output`)** | HTML der Admin-Seite oder JSON-Antworten fuer Einzelaktionen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest und schreibt Datenbankeintraege, Sessionstatus und HTTP-Antworten. |

### Logikabschnitte & Abläufe
#### Abschnitt `logout-and-entry`
- **Zweck:** Behandelt fruehe Admin-Einstiege wie Logout, bevor weitere Controller-Logik ausgefuehrt wird.

#### Abschnitt `login-processing`
- **Zweck:** Prueft Login-Versuche fuer reguläre Benutzer und optionale Recovery-Pfade.

#### Abschnitt `webauthn-endpoints`
- **Zweck:** WebAuthn-Anmeldung und Schluesselregistrierung sind in includes/admin_webauthn_endpoints.php

#### Abschnitt `ajax-endpoints`
- **Zweck:** Bedient alle JSON-Endpunkte fuer Suche, Teilnehmerpflege, Zahlstatus, Teams und Audit-Log.
- **Auslöser:** GET ajax_action oder POST ajax_action
- **Ausgabe:** JSON-Antworten fuer die Admin-Oberflaeche

#### Abschnitt `user-management-actions`
- **Zweck:** Verarbeitet Benutzerverwaltung wie Anlegen, Rollenwechsel, Passwortwechsel und Loeschen.

#### Abschnitt `token-actions`
- **Zweck:** Generiert Zugriffstokens für autorisierte Benutzer (Admin). Das Klartext-Token wird nur einmal angezeigt.

#### Abschnitt `token-actions`
- **Zweck:** Widerruft ein bestehendes Zugriffstoken, ohne es zu loeschen.

#### Abschnitt `profile-actions`
- **Zweck:** Erlaubt dem aktuell angemeldeten Benutzer die Pflege des eigenen Passworts.

#### Abschnitt `profile-update`
- **Zweck:** Erlaubt dem Benutzer die Aenderung des eigenen Benutzernamens und (mit Berechtigung) der eigenen Rolle.

#### Abschnitt `team-actions`
- **Zweck:** Verarbeitet klassische Formularaktionen rund um Teamanlage und Teambearbeitung ausserhalb der AJAX-Modale.

#### Abschnitt `page-data-loading`
- **Zweck:** Laedt nach Abschluss aller Schreiboperationen die Datenbasis fuer die HTML-Ansicht.

#### Abschnitt `admin-page-rendering`
- **Zweck:** Rendert die komplette Admin-Oberflaeche inklusive Teilnehmerliste, Teams, Benutzerverwaltung und Audit-Log.

#### Abschnitt `admin-shell`
- **Zweck:** Rendert den oberen Admin-Rahmen mit Session-Info, Schnellzugriffen, Suche und Bereichsnavigation.

#### Abschnitt `participant-list -->`
- **Zweck:** Zeigt alle Teilnehmer mit Such-, Zahlungs- und Bearbeitungsaktionen in einer kompakten Tabelle. -->

#### Abschnitt `participant-lane-windows -->`
- **Zweck:** Zeigt die gespiegelten Bahnen des Teilnehmers aufgeteilt nach Zeitfenstern (Urkundengrundlage). -->

#### Abschnitt `participant-lanes-modal -->`
- **Zweck:** Zeigt allen angemeldeten Rollen die gespiegelten Bahnen je Zeitfenster als schreibgeschuetzte Detailansicht (Urkundengrundlage). -->

### Oeffentliche Routen (Proxies)
- **`live_web.admin`** – `live_web/admin.php`
  - Zweck: Oeffentliche Admin-Route, die an die private Admin-Implementierung weiterreicht.

---

## Modul: `live_app.backup` (cli-script)
**Datei:** `live_app/backup.php`  
**Zweck:** Erzeugt eine SQL-Sicherung der Anwendungsdatenbank und rotiert alte Sicherungsdateien.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf: php live_app/backup.php (HTTP wird mit 404 abgewiesen). |
| **Eingaben (`@doc-input`)** | Datenbankverbindung und Storage-Verzeichnis fuer Backups. |
| **Ausgaben (`@doc-output`)** | Statusausgabe auf STDOUT/STDERR und Exit-Code. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt .sql-Sicherungen nach storage/backups und loescht abgelaufene Dateien. |

---

## Modul: `live_app.bridge` (page-controller)
**Datei:** `live_app/bridge.php`  
**Zweck:** Verwaltungsseite der LaneCounter-Bruecke: zeigt Status und verwaiste Zeilen der Live-Tabelle

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf durch berechtigte Benutzer (participants.edit). |
| **Eingaben (`@doc-input`)** | Gemeinsame MySQL-Datenbank; die Bruecke nutzt den eigenen DB-Benutzer LC_DB_USER/LC_DB_PASS |
| **Ausgaben (`@doc-output`)** | Statusuebersicht und Ergebnismeldungen als HTML. |
| **Seiteneffekte (`@doc-side-effects`)** | Loest auf Anforderung lc_bridge_sync() bzw. lc_bridge_cleanup_harmless() aus. |

### Logikabschnitte & Abläufe
#### Abschnitt `access-control`
- **Zweck:** Der Abgleich veraendert die Live-Stammdaten und ist daher auf Rollen mit Bearbeitungsrecht beschraenkt.

#### Abschnitt `actions`
- **Zweck:** Sofortiger Abgleich bzw. Aufraeumen harmloser Zeilen, jeweils CSRF-geschuetzt und nur per POST.

### Oeffentliche Routen (Proxies)
- **`live_web.bridge`** – `live_web/bridge.php`
  - Zweck: Oeffentliche Route der LaneCounter-Bruecken-Verwaltung, die an die private Implementierung weiterreicht.

---

## Modul: `live_app.config.event` (library)
**Datei:** `live_app/config/event.php`  
**Zweck:** White-Label-Konfiguration der Veranstaltung: Veranstaltungsname, Ausrichter, Beckenlaenge

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird frueh aus includes/db_connect.php per require_once eingebunden, damit die Konstanten |
| **Eingaben (`@doc-input`)** | Umgebungswerte aus config/.env (EVENT_NAME, ORG_NAME, POOL_LENGTH_M, LANE_COUNT). |
| **Ausgaben (`@doc-output`)** | Definiert die globalen Konstanten EVENT_NAME, ORG_NAME, POOL_LENGTH_M und LANE_COUNT. |
| **Seiteneffekte (`@doc-side-effects`)** | Setzt globale Konstanten (jeweils nur einmal je Prozess, durch defined()-Guard). |

### Logikabschnitte & Abläufe
#### Abschnitt `event-values`
- **Zweck:** Setzt die zentralen Veranstaltungswerte mit DLRG-Sankt-Augustin-Vorgaben als Rueckfall.

### Funktionen
#### `live_app.config.event.app_event_config_int`
Liest einen ganzzahligen Umgebungswert und faellt bei ungueltigen oder nicht-positiven

**Parameter:**
- `string $key Name des Umgebungswerts.`
- `int $default Rueckfallwert (muss groesser als 0 sein).`

**Rückgabe:** `int Gepruefter Ganzzahlwert groesser 0.`

---

## Modul: `live_app.dashboard.dashboard` (page-controller)
**Datei:** `live_app/dashboard/dashboard.php`  
**Zweck:** Erzeugt die kompakte interne Dashboard-Uebersicht mit Kennzahlen und Schnellstatus.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf der Dashboard-Seite. |
| **Eingaben (`@doc-input`)** | Datenbank, Berechtigungen und Hilfsfunktionen. |
| **Ausgaben (`@doc-output`)** | HTML-Dashboard mit Kennzahlen. |
| **Seiteneffekte (`@doc-side-effects`)** | Fuehrt Statistikabfragen aus und rendert eine Live-Uebersicht. |

### Logikabschnitte & Abläufe
#### Abschnitt `access-control`
- **Zweck:** Das Dashboard zeigt aggregierte Teilnehmerstatistiken und ist nur fuer angemeldete Benutzer sichtbar.

### Funktionen
#### `live_app.dashboard.dashboard.dash_dt`
Formatiert einen Datenbank-Zeitstempel als deutsches Datum mit Uhrzeit fuer die Dashboard-Anzeige.

**Parameter:**
- `?string $value Roher Zeitstempelwert; null oder leer ergibt einen Platzhalter.`

**Rückgabe:** `string Formatiertes Datum "d.m.Y H:i" oder ein Platzhalterzeichen bei ungueltigem Wert.`

### Oeffentliche Routen (Proxies)
- **`live_web.dashboard.dashboard`** – `live_web/dashboard/dashboard.php`
  - Zweck: Oeffentliche Dashboard-Route fuer die interne Live-Uebersicht mit Delegation in die private Anwendung.

---

## Modul: `live_app.dashboard.event_live` (page-controller)
**Datei:** `live_app/dashboard/event_live.php`  
**Zweck:** Rendert die interne Live-Eventansicht fuer aktuelle Schwimmdaten und Highlights.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf der Live-Dashboard-Seite. |
| **Eingaben (`@doc-input`)** | Live-Datenquellen, Hilfsfunktionen und Anzeigeparameter. |
| **Ausgaben (`@doc-output`)** | HTML-Liveansicht fuer Eventbetrieb. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Live-Daten und rendert fortlaufend aktualisierbare Inhalte. |

---

## Modul: `live_app.dashboard.eventlifkiosk` (page-controller)
**Datei:** `live_app/dashboard/eventlifkiosk.php`  
**Zweck:** Rendert die Dashboard-Kioskansicht fuer grossflaechige Live-Anzeige im internen Betrieb.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf der Dashboard-Kioskseite. |
| **Eingaben (`@doc-input`)** | Live-Datenquellen und Anzeigeparameter. |
| **Ausgaben (`@doc-output`)** | HTML-Kioskansicht. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Live-Daten und erzeugt eine grossformatige Anzeige. |

### Oeffentliche Routen (Proxies)
- **`live_web.dashboard.eventlifkiosk`** – `live_web/dashboard/eventlifkiosk.php`
  - Zweck: Oeffentliche Dashboard-Kioskroute mit Delegation in die private Anwendung.
- **`live_web.eventlifkiosk`** – `live_web/eventlifkiosk.php`
  - Zweck: Oeffentliche Route fuer die Event-Live-Kioskansicht mit Delegation in die private Anwendung.

---

## Modul: `live_app.dashboard.json_live` (api-endpoint)
**Datei:** `live_app/dashboard/json_live.php`  
**Zweck:** Liefert strukturierte Live-Daten fuer Dashboards und andere Frontends.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf durch Frontend oder Monitoring. |
| **Eingaben (`@doc-input`)** | Datenbank, MySQL-Livequellen und Hilfsfunktionen. |
| **Ausgaben (`@doc-output`)** | JSON-Nutzdaten fuer Live-Anzeigen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Live-Datenquellen und sendet JSON mit HTTP-Headern. |

### Funktionen
#### `live_app.dashboard.json_live.json_live_html`
Wandelt einen Wert HTML-sicher fuer die Live-Ausgabe um.

**Parameter:**
- `string $value Rohwert.`

**Rückgabe:** `string HTML-escaped Wert.`

### Oeffentliche Routen (Proxies)
- **`live_web.dashboard.json_live`** – `live_web/dashboard/json_live.php`
  - Zweck: Oeffentliche JSON-Live-Route fuer Dashboarddaten mit Delegation in die private Anwendung.

---

## Modul: `live_app.devops` (page-controller)
**Datei:** `live_app/devops.php`  
**Zweck:** Dev-Ops-Konsole (Kill-Switch) fuer Test-/Entwicklungsumgebungen: zeigt den Datenbankzustand,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf durch Administratoren (nur im Entwicklungsmodus). |
| **Eingaben (`@doc-input`)** | Session, Berechtigungen, Formular-/AJAX-Werte (CSRF-Token) und Datenbank. |
| **Ausgaben (`@doc-output`)** | HTML der Dev-Ops-Seite oder JSON-Antworten der AJAX-Endpunkte. |
| **Seiteneffekte (`@doc-side-effects`)** | Sichert/leert bei Bedarf die Datenbank, startet Hintergrundjobs und schreibt Journal-Eintraege. |

### Oeffentliche Routen (Proxies)
- **`live_web.devops`** – `live_web/devops.php`
  - Zweck: Oeffentliche Route fuer die Dev-Ops-Konsole (Kill-Switch) mit Delegation in die private Anwendung.

---

## Modul: `live_app.diagnose` (cli-script)
**Datei:** `live_app/diagnose.php`  
**Zweck:** Prueft Betrieb, Konfiguration und LaneCounter-Bruecke der Anwendung und meldet den Status pro Punkt.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf: php live_app/diagnose.php (HTTP wird mit 404 abgewiesen). |
| **Eingaben (`@doc-input`)** | Datenbankverbindung, Konfigurationsdatei und Storage-Verzeichnis. |
| **Ausgaben (`@doc-output`)** | Statuszeilen auf STDOUT/STDERR und Exit-Code. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest nur Systemzustand; veraendert keine Daten. |

---

## Modul: `live_app.export` (page-controller)
**Datei:** `live_app/export.php`  
**Zweck:** Erzeugt Exportansichten und Dateiausgaben fuer Teilnehmer- und Eventdaten.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf durch berechtigte Benutzer. |
| **Eingaben (`@doc-input`)** | Session, Berechtigungen, Datenbank und Exportparameter. |
| **Ausgaben (`@doc-output`)** | Dateidownload oder HTML-Vorschau. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Daten und kann Download-Header senden. |

### Funktionen
#### `live_app.export.export_get_team_options`
Laedt alle Teams als Auswahlliste fuer die Exportfilter.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`

**Rückgabe:** `list<array{id:int,name:string}> Liste der Teams mit ID und Name, sortiert nach Name.`

#### `live_app.export.export_build_team_filter_options`
Baut die Auswahloptionen fuer den Teamfilter inklusive "Alle" und optional "Ohne Team".

**Parameter:**
- `list<array{id:int,name:string}> $teamOptions Liste der Teams mit ID und Name.`
- `bool $withNone Fuegt die Option "Ohne Team" hinzu, Standard true.`

**Rückgabe:** `list<array{value:string,label:string}> Liste der Filteroptionen aus Wert und Beschriftung.`

#### `live_app.export.export_get_sources`
Liefert die Konfiguration aller Exportquellen samt Spalten, Filtern und Standardwerten.

**Parameter:**
- `list<array{id:int,name:string}> $teamOptions Liste der Teams fuer die Teamfilteroptionen.`

**Rückgabe:** `array<string, array<string, mixed>> Konfigurationsarray je Datenquelle.`

#### `live_app.export.export_html`
Wandelt einen Rohwert HTML-sicher fuer die Exportansicht um.

**Parameter:**
- `string $value Rohwert.`

**Rückgabe:** `string HTML-escaped Wert.`

#### `live_app.export.export_csv_safe`
Neutralisiert CSV-Formeleinschleusung, indem Werte mit fuehrendem =, +, - oder @ entschaerft werden.

**Parameter:**
- `string $value Rohwert fuer die CSV-Zelle.`

**Rückgabe:** `string Abgesicherter Wert ohne Formelinjektion.`

#### `live_app.export.export_format_value`
Formatiert einen Zellwert anhand der Spaltenkonfiguration und eines optionalen Formatters.

**Parameter:**
- `array<string, mixed> $column Spaltenkonfiguration mit optionalem formatter.`
- `array<string, mixed> $row Datenzeile mit allen Rohwerten.`
- `string $key Schluessel der Spalte in der Datenzeile.`

**Rückgabe:** `string Formatierter Wert als String.`

#### `live_app.export.export_pick_source`
Waehlt die angeforderte Datenquelle oder faellt auf die erste verfuegbare zurueck.

**Parameter:**
- `array<string, array<string, mixed>> $sources Konfiguration aller verfuegbaren Datenquellen.`
- `string|null $requested Angeforderter Quellenschluessel oder null.`

**Rückgabe:** `string Gueltiger Quellenschluessel.`

#### `live_app.export.export_pick_columns`
Ermittelt die gueltigen, deduplizierten und in Wunschreihenfolge sortierten Exportspalten.

**Parameter:**
- `array<string, mixed> $source Konfiguration der gewaehlten Quelle.`
- `list<string> $requestedColumns Vom Benutzer angeforderte Spaltenschluessel.`
- `string|null $columnOrder Kommaseparierte Wunschreihenfolge oder null.`

**Rückgabe:** `list<string> Gueltige Spaltenschluessel in Ausgabereihenfolge.`

#### `live_app.export.export_pick_sort_field`
Waehlt ein gueltiges Sortierfeld der Quelle oder faellt auf den Standard-Schluessel zurueck.

**Parameter:**
- `array<string, mixed> $source Konfiguration der gewaehlten Quelle.`
- `string|null $requested Angefordertes Sortierfeld oder null.`
- `string $fallbackKey Standard-Sortierfeld bei ungueltiger Angabe.`

**Rückgabe:** `string Gueltiger Spaltenschluessel fuer die Sortierung.`

#### `live_app.export.export_pick_sort_direction`
Normalisiert die Sortierrichtung auf ASC oder DESC und nutzt sonst den Standardwert.

**Parameter:**
- `string|null $requested Angeforderte Richtung oder null.`
- `string $fallback Standardrichtung bei ungueltiger Angabe.`

**Rückgabe:** `string 'ASC' oder 'DESC'.`

#### `live_app.export.export_pick_filters`
Bereinigt die angefragten Filterwerte durch Auswahlpruefung bzw. Laengenbegrenzung und liefert die aktiven Filter.

**Parameter:**
- `array<string, mixed> $source Konfiguration der gewaehlten Quelle.`
- `array<string, mixed> $requestFilters Vom Benutzer uebergebene Filterwerte.`

**Rückgabe:** `array<string, string> Bereinigte Filterwerte je Filterschluessel.`

#### `live_app.export.export_build_query`
Baut aus Quelle, Spalten, Filtern und Sortierung das parametrisierte SELECT-Statement.

**Parameter:**
- `array<string, mixed> $source Konfiguration der gewaehlten Quelle.`
- `list<string> $selectedColumns Auszugebende Spaltenschluessel.`
- `array<string, string> $selectedFilters Aktive Filterwerte je Filterschluessel.`
- `string|null $sort1 Primaeres Sortierfeld oder null.`
- `string $dir1 Sortierrichtung des ersten Feldes.`
- `string|null $sort2 Sekundaeres Sortierfeld oder null.`
- `string $dir2 Sortierrichtung des zweiten Feldes.`
- `int|null $limit Optionale Zeilenbegrenzung.`

**Rückgabe:** `array{sql:string,params:array<string,mixed>} SQL-String und zugehoerige Parameter.`

#### `live_app.export.export_execute_query`
Fuehrt die vorbereitete Exportabfrage aus und liefert das Ergebnisstatement.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array<string, mixed> $query Abfrage mit den Schluesseln sql und params.`

**Rückgabe:** `PDOStatement Ausgefuehrtes Statement zum Abrufen der Zeilen.`

### Oeffentliche Routen (Proxies)
- **`live_web.export`** – `live_web/export.php`
  - Zweck: Oeffentliche Export-Route, die in die private Exportlogik delegiert.

---

## Modul: `live_app.impressum` (page-controller)
**Datei:** `live_app/impressum.php`  
**Zweck:** Rendert die internen rechtlichen und organisatorischen Informationen fuer die Webanwendung.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf der Impressumsseite. |
| **Eingaben (`@doc-input`)** | Statische Inhalte und gemeinsam genutztes Layout. |
| **Ausgaben (`@doc-output`)** | HTML-Impressum. |
| **Seiteneffekte (`@doc-side-effects`)** | Keine fachlichen Seiteneffekte ausser HTML-Ausgabe. |

### Oeffentliche Routen (Proxies)
- **`live_web.impressum`** – `live_web/impressum.php`
  - Zweck: Oeffentliche Impressumsroute, die die private Seitenimplementierung ausliefert.

---

## Modul: `live_app.includes.admin_audit_endpoints` (helper-module)
**Datei:** `live_app/includes/admin_audit_endpoints.php`  
**Zweck:** Kapselt die Audit-JSON-Endpunkte der Admin-Oberflaeche ausserhalb des grossen Seitencontrollers.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Aufruf aus `admin.php` nach erfolgreicher Anmeldung. |
| **Eingaben (`@doc-input`)** | PDO-Verbindung, aktueller Benutzer, GET/POST-Parameter und CSRF-Token. |
| **Ausgaben (`@doc-output`)** | JSON-Antworten fuer Audit-Ansicht und Audit-Loeschaktionen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest und loescht Audit-Eintraege. |

### Funktionen
#### `live_app.includes.admin_audit_endpoints.admin_audit_current_ajax_action`
Bestimmt die Audit-Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.


**Rückgabe:** `string Getrimmter Aktionsname oder Leerstring.`

> **Hinweis:** Bei POST wird $_POST['ajax_action'] vorrangig ausgewertet; $_GET dient nur als Fallback bzw. fuer GET-Requests.

#### `live_app.includes.admin_audit_endpoints.admin_audit_json_response`
Delegiert an den zentralen Helper app_json_response und beendet die Anfrage.

**Parameter:**
- `array $payload Zu sendende Antwortdaten.`
- `int $statusCode HTTP-Statuscode, Standard 200.`

**Rückgabe:** `never Die Funktion beendet den Request.`

> **Hinweis:** ARCH-10: Einheitliche JSON-Antworten ueber app_json_response() aus security_bootstrap.php.

> **Hinweis:** ARCH-22: Bewusste, minimale Duplikation zu admin_devops_json_response() (identischer Ein-Zeilen-

#### `live_app.includes.admin_audit_endpoints.admin_handle_audit_ajax`
Behandelt Audit-Anzeige und -Loeschaktionen zentral und prueft dabei Rolle und CSRF-Token.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $currentUser Angemeldeter Benutzer mit Rolle.`

**Rückgabe:** `bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.`

> **Hinweis:** Unbekannte Aktionen liefern false, damit der Aufrufer normal weiterarbeiten kann.

---

## Modul: `live_app.includes.admin_cashier_endpoints` (helper-module)
**Datei:** `live_app/includes/admin_cashier_endpoints.php`  
**Zweck:** Kapselt die Kassen-JSON-Endpunkte der Admin-Oberflaeche (Codesuche, Bezahltmarkierung,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Aufruf aus `admin.php` nach erfolgreicher Anmeldung. |
| **Eingaben (`@doc-input`)** | PDO-Verbindung, aktueller Benutzer, GET/POST-Parameter und CSRF-Token. |
| **Ausgaben (`@doc-output`)** | JSON-Antworten fuer Kassensuche sowie Zahlungs- und Nummernaktionen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Teilnehmerdaten und vergibt bzw. aendert Startnummern in Transaktionen. |

### Funktionen
#### `live_app.includes.admin_cashier_endpoints.admin_cashier_current_ajax_action`
Ermittelt die angeforderte Kassen-Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.


**Rückgabe:** `string Getrimmter Aktionsname oder Leerstring.`

> **Hinweis:** Bei POST wird $_POST['ajax_action'] vorrangig ausgewertet; $_GET dient nur als Fallback bzw. fuer GET-Requests.

#### `live_app.includes.admin_cashier_endpoints.admin_handle_cashier_ajax`
Bedient Kassensuche, Bezahltmarkierung und Startnummernwechsel inklusive Berechtigungs- und CSRF-Pruefung.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $currentUser Angemeldeter Benutzer (Rolle).`

**Rückgabe:** `bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.`

> **Hinweis:** Unbekannte Aktionen liefern false, damit der Aufrufer normal weiterarbeiten kann.

---

## Modul: `live_app.includes.admin_devops_endpoints` (helper-module)
**Datei:** `live_app/includes/admin_devops_endpoints.php`  
**Zweck:** Kapselt die Dev-Ops-JSON-Endpunkte (Kill-Switch) der Admin-Oberflaeche ausserhalb des grossen

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Aufruf aus `devops.php` nach erfolgreicher Admin-Anmeldung. |
| **Eingaben (`@doc-input`)** | PDO-Verbindung, aktueller Benutzer, POST-Parameter und CSRF-Token. |
| **Ausgaben (`@doc-output`)** | JSON-Antworten fuer die Dev-Ops-Seite. |
| **Seiteneffekte (`@doc-side-effects`)** | Sichert und leert bei Bedarf die Datenbank, setzt Benutzer zurueck, startet Hintergrundjobs |

### Funktionen
#### `live_app.includes.admin_devops_endpoints.admin_devops_json_response`
Einheitliche JSON-Antwort ueber den zentralen Helper app_json_response().

**Parameter:**
- `array<string,mixed> $payload Antwortdaten.`
- `int $status HTTP-Statuscode, Standard 200.`

**Rückgabe:** `never Die Funktion beendet den Request.`

> **Hinweis:** ARCH-22: Bewusste, minimale Duplikation zu admin_audit_json_response() (identischer Ein-Zeilen-

#### `live_app.includes.admin_devops_endpoints.admin_devops_current_ajax_action`
Bestimmt die Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.


**Rückgabe:** `string Getrimmter Aktionsname oder Leerstring.`

#### `live_app.includes.admin_devops_endpoints.admin_devops_job_log_path`
Stellt sicher, dass nur Logdateien innerhalb des privaten Log-Verzeichnisses gelesen werden.

**Parameter:**
- `string $name Uebergebener Logname (wird auf den Basisnamen reduziert).`

**Rückgabe:** `string|null Absoluter Pfad innerhalb von storage/logs oder null.`

> **Hinweis:** SEC: Nur Dateien mit dem Praefix devops_job_ und der Endung .log werden akzeptiert (Path-Traversal-Schutz).

#### `live_app.includes.admin_devops_endpoints.admin_handle_devops_ajax`
Bedient den Web-Kill-Switch zentral mit Rollen-, Dev-Modus-, Methoden- und CSRF-Pruefung.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array<string,mixed> $currentUser Angemeldeter Benutzer mit Rolle.`

**Rückgabe:** `bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.`

> **Hinweis:** Fail-Closed: Alle zustandsaendernden Aktionen verlangen admin-Rolle, POST, CSRF-Token und

---

## Modul: `live_app.includes.admin_participant_endpoints` (helper-module)
**Datei:** `live_app/includes/admin_participant_endpoints.php`  
**Zweck:** Kapselt die Teilnehmer-JSON-Endpunkte der Admin-Oberflaeche (Suche, Bahn-Zeitfenster,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Aufruf aus `admin.php` nach erfolgreicher Anmeldung. |
| **Eingaben (`@doc-input`)** | PDO-Verbindung, aktueller Benutzer, GET/POST-Parameter und CSRF-Token. |
| **Ausgaben (`@doc-output`)** | JSON-Antworten fuer Teilnehmersuche, Bahnauswertung und Teilnehmeraktionen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Teilnehmerdaten und aendert bzw. loescht Teilnehmer samt Startnummernbindung. |

### Funktionen
#### `live_app.includes.admin_participant_endpoints.admin_participant_current_ajax_action`
Ermittelt die angeforderte Teilnehmer-Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.


**Rückgabe:** `string Getrimmter Aktionsname oder Leerstring.`

> **Hinweis:** Bei POST wird $_POST['ajax_action'] vorrangig ausgewertet; $_GET dient nur als Fallback bzw. fuer GET-Requests.

#### `live_app.includes.admin_participant_endpoints.admin_handle_participant_ajax`
Bedient Teilnehmersuche, Bahn-Zeitfenster, Bearbeiten und Loeschen inklusive Berechtigungs- und CSRF-Pruefung.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $currentUser Angemeldeter Benutzer (Rolle).`

**Rückgabe:** `bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.`

> **Hinweis:** Unbekannte Aktionen liefern false, damit der Aufrufer normal weiterarbeiten kann.

---

## Modul: `live_app.includes.admin_team_endpoints` (helper-module)
**Datei:** `live_app/includes/admin_team_endpoints.php`  
**Zweck:** Kapselt die Team-JSON-Endpunkte der Admin-Oberflaeche (Mitglieder, unzugeordnete Teilnehmer,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Aufruf aus `admin.php` nach erfolgreicher Anmeldung. |
| **Eingaben (`@doc-input`)** | PDO-Verbindung, aktueller Benutzer, GET/POST-Parameter und CSRF-Token. |
| **Ausgaben (`@doc-output`)** | JSON-Antworten fuer Teamuebersicht und Teamaktionen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest und aendert Teambestand, Mitgliederzuordnungen und teamgebundene Startnummern. |

### Funktionen
#### `live_app.includes.admin_team_endpoints.admin_team_current_ajax_action`
Ermittelt die angeforderte Team-Aktion so, dass bei POST-Requests der Body Vorrang vor der URL hat.


**Rückgabe:** `string Getrimmter Aktionsname oder Leerstring.`

> **Hinweis:** Bei POST wird $_POST['ajax_action'] vorrangig ausgewertet; $_GET dient nur als Fallback bzw. fuer GET-Requests.

#### `live_app.includes.admin_team_endpoints.admin_handle_team_ajax`
Bedient Teamuebersicht, Mitgliederzuordnung, Umbenennen und Loeschen inklusive Berechtigungs- und CSRF-Pruefung.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $currentUser Angemeldeter Benutzer (Rolle).`

**Rückgabe:** `bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.`

> **Hinweis:** Unbekannte Aktionen liefern false, damit der Aufrufer normal weiterarbeiten kann.

---

## Modul: `live_app.includes.admin_webauthn_endpoints` (helper-module)
**Datei:** `live_app/includes/admin_webauthn_endpoints.php`  
**Zweck:** Kapselt die WebAuthn-JSON-Endpunkte der Admin-Oberflaeche (biometrische Anmeldung und

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Aufruf aus `admin.php` jeweils vor der weiteren Controller-Logik. |
| **Eingaben (`@doc-input`)** | PDO-Verbindung, aktueller Benutzer (null im ausgeloggten Zustand), POST-Daten und CSRF-Token. |
| **Ausgaben (`@doc-output`)** | JSON-Antworten fuer Login-Challenge/-Verifikation sowie Registrierungs-Challenge/-Abschluss. |
| **Seiteneffekte (`@doc-side-effects`)** | Setzt und entnimmt WeBAuthn-Challenges in der Session, schreibt Credentials und |

### Funktionen
#### `live_app.includes.admin_webauthn_endpoints.admin_webauthn_current_action`
Liest den Aktionsnamen aus $_POST['webauthn_action'] (Login- und Registrierungspfade nutzen diesen Parameter).


**Rückgabe:** `string Getrimmter Aktionsname oder Leerstring.`

> **Hinweis:** Der Parameter heisst bewusst webauthn_action und nicht ajax_action, damit die allgemeine

#### `live_app.includes.admin_webauthn_endpoints.admin_handle_webauthn_ajax`
Bedient Anmelde-Challenge/-Verifikation sowie Registrierungs-Challenge/-Abschluss inklusive

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `?array $currentUser Angemeldeter Benutzer mit Rolle oder null, wenn nicht angemeldet.`

**Rückgabe:** `bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.`

**Exceptions:**
- `Keine, technische Fehler werden protokolliert und als generische JSON-Antwort beantwortet.`

> **Hinweis:** Unbekannte Aktionen sowie Zustands-Kombinationen (Login bei bestehender Anmeldung bzw.

---

## Modul: `live_app.includes.auth` (shared-library)
**Datei:** `live_app/includes/auth.php`  
**Zweck:** Buendelt Authentifizierung, Rollen-/Rechtemodell, Login-Drosselung sowie CSRF- und Passwort-Helfer.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von includes/functions.php per require_once eingebunden. |
| **Eingaben (`@doc-input`)** | PDO, Session, Umgebungsvariablen und Zugangsdaten der Anfrage. |
| **Ausgaben (`@doc-output`)** | Funktionen fuer Anmeldung, Sitzungen, Rechtepruefung und Passwortrichtlinie. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest und veraendert Session, Cookies und Drosselungsdateien. |

### Logikabschnitte & Abläufe
#### Abschnitt `role-and-permission-model`
- **Zweck:** Definiert die Berechtigungsmatrix je Rolle als zentrale Quelle.

#### Abschnitt `login-throttling`
- **Zweck:** Liefert den Pfad zur Datei mit den Login-Fehlversuchen und legt das Verzeichnis an.

#### Abschnitt `password-policy`
- **Zweck:** Liefert die zentral definierte Mindestlaenge fuer Benutzerpasswoerter.

#### Abschnitt `auth-http-logout`
- **Zweck:** Liefert den Namen des Cookies, das ein HTTP-Auth-Logout markiert.

### Funktionen
#### `live_app.includes.auth.csrf_token_get`
Liefert das CSRF-Token der aktuellen Session und erzeugt es bei Bedarf neu.


**Rückgabe:** `string Aktuelles CSRF-Token der Session.`

> **Hinweis:** Das Token wird bei fehlendem oder ungueltigem Sessionwert neu erzeugt.

#### `live_app.includes.auth.csrf_token_verify`
Prueft ein uebermitteltes CSRF-Token zeitkonstant gegen das Session-Token.

**Parameter:**
- `string|null $token Zu pruefendes Token aus der Anfrage.`

**Rückgabe:** `bool True, wenn das Token gueltig ist.`

#### `live_app.includes.auth.admin_is_logged_in`
Prueft, ob die Session als Admin angemeldet ist.


**Rückgabe:** `bool True, wenn eine aktive Admin-Anmeldung existiert.`

#### `live_app.includes.auth.admin_login`
Markiert die aktuelle Session als Admin-Anmeldung und erneuert deren ID.


**Rückgabe:** `void`

> **Hinweis:** Die Session-ID wird bei aktiver Session regeneriert; ein etwaiges HTTP-Logout wird zurueckgesetzt.

#### `live_app.includes.auth.admin_logout`
Beendet die Session vollstaendig und entfernt das Session-Cookie.


**Rückgabe:** `void`

#### `live_app.includes.auth.auth_password_hash`
Erzeugt den Passwort-Hash fuer Benutzerkonten mit dem staerksten verfuegbaren Verfahren.

**Parameter:**
- `string $password Klartextpasswort.`

**Rückgabe:** `string Passwort-Hash im Format des gewaehlten Verfahrens.`

> **Hinweis:** SEC-13: Bevorzugt PASSWORD_ARGON2ID; ist Argon2 in der PHP-Installation nicht verfuegbar,

#### `live_app.includes.auth.admin_password_hash_default`
Erzeugt aus dem Umgebungspasswort einen Passwort-Hash fuer den Setup-Admin.


**Rückgabe:** `string Passwort-Hash oder leerer String, wenn kein Passwort konfiguriert ist.`

#### `live_app.includes.auth.auth_setup_password_enabled`
Prueft, ob das Setup-Passwort per Umgebungsflag freigeschaltet ist.


**Rückgabe:** `bool True, wenn ALLOW_SETUP_PASSWORD gesetzt auf '1' ist.`

#### `live_app.includes.auth.auth_http_user`
Liest den per HTTP-Authentifizierung uebermittelten Benutzernamen aus.


**Rückgabe:** `string|null Benutzername oder null, wenn keiner uebermittelt wurde.`

#### `live_app.includes.auth.auth_users_enabled`
Prueft, ob die Benutzertabelle in der Datenbank vorhanden ist.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`

**Rückgabe:** `bool True, wenn die Tabelle users erreichbar ist.`

#### `live_app.includes.auth.auth_is_setup_mode`
Prueft, ob sich das System im Ersteinrichtungsmodus ohne Benutzer befindet.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`

**Rückgabe:** `bool True, wenn die Benutzertabelle existiert und leer ist.`

#### `live_app.includes.auth.auth_admin_count`
Ermittelt die Anzahl vorhandener Admin-Benutzer.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`

**Rückgabe:** `int|null Anzahl der Admins oder null, wenn die Tabelle nicht verfuegbar ist.`

#### `live_app.includes.auth.auth_allow_setup_password`
Entscheidet, ob eine Anmeldung mit dem Setup-Passwort erlaubt ist.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`

**Rückgabe:** `bool True, wenn das Setup-Passwort genutzt werden darf.`

#### `live_app.includes.auth.auth_role_normalize`
Vereinheitlicht veraltete Rollennamen auf die aktuelle Rollenbezeichnung.

**Parameter:**
- `string $role Roh-Rollenname.`

**Rückgabe:** `string Normalisierter Rollenname ('numbers' wird zu 'orga').`

#### `live_app.includes.auth.auth_set_session`
Schreibt die Benutzeridentitaet in die Session und setzt ein HTTP-Logout zurueck.

**Parameter:**
- `int $user_id Benutzer-ID.`
- `string $username Benutzername.`
- `string $role Rollenname.`

**Rückgabe:** `void`

#### `live_app.includes.auth.auth_clear_session`
Loescht die Anmeldesitzung des Benutzers.


**Rückgabe:** `void`

> **Hinweis:** Delegiert an admin_logout() und beendet damit die gesamte Session.

#### `live_app.includes.auth.auth_current_user_cache_state`
Hält den request-weiten Cache des aktuell angemeldeten Benutzers und erlaubt dessen Reset.

**Parameter:**
- `array|null $state Neuer Cache-Zustand (['loaded' => bool, 'value' => array|null]) oder null zum Auslesen.`

**Rückgabe:** `array Aktueller Cache-Zustand.`

> **Hinweis:** SEC-18: Der Zustand liegt in einer statischen Variable. auth_set_session()/auth_clear_session()

#### `live_app.includes.auth.auth_current_user`
Ermittelt den aktuell angemeldeten Benutzer aus Session, Admin-Flag oder HTTP-Auth.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`
- `bool $refresh True, wenn der request-weite Cache bewusst umgangen werden soll.`

**Rückgabe:** `array|null Benutzerdaten (id, username, role) oder null, wenn nicht angemeldet.`

> **Hinweis:** SEC-18: Das Ergebnis wird request-weit zwischengespeichert. Mit $refresh = true wird der Cache

#### `live_app.includes.auth.auth_is_logged_in`
Prueft, ob aktuell ein Benutzer angemeldet ist.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`

**Rückgabe:** `bool True, wenn auth_current_user() einen Benutzer liefert.`

#### `live_app.includes.auth.auth_login_client_ip`
Ermittelt die Client-IP fuer die Fehlversuchszaehlung.


**Rückgabe:** `string Client-IP oder '0.0.0.0' als Rueckfallwert.`

#### `live_app.includes.auth.auth_login_pair_key`
Bildet den gehashten Schluessel fuer das IP-Benutzer-Paar.

**Parameter:**
- `string $ip Client-IP.`
- `string $username Benutzername.`

**Rückgabe:** `string Gehashter Schluessel.`

> **Hinweis:** SEC-10: Es werden nur Hashes gespeichert, damit die Datei keine Klartext-IPs oder

#### `live_app.includes.auth.auth_login_ip_key`
Bildet den gehashten Schluessel fuer die Client-IP.

**Parameter:**
- `string $ip Client-IP.`

**Rückgabe:** `string Gehashter Schluessel.`

#### `live_app.includes.auth.auth_login_mutate`
Liest, aendert und schreibt die Fehlversuchsdatei in einem exklusiv gesperrten Abschnitt.

**Parameter:**
- `callable $mutator Funktion(array $data): array, die die neue Datenstruktur liefert.`

**Rückgabe:** `array Die geschriebene Datenstruktur.`

> **Hinweis:** SEC-10: Laden und Speichern erfolgen unter flock(LOCK_EX), damit parallele Loginversuche

#### `live_app.includes.auth.auth_login_prune_attempts`
Entfernt Fehlversuchseintraege ausserhalb des Zeitfensters.

**Parameter:**
- `array $data Fehlversuchsstruktur.`
- `int $windowSec Gueltiges Zeitfenster in Sekunden.`

**Rückgabe:** `array Bereinigte Fehlversuchsstruktur.`

#### `live_app.includes.auth.auth_login_is_locked`
Prueft, ob das IP-Benutzer-Paar oder die Client-IP wegen zu vieler Fehlversuche gesperrt ist.

**Parameter:**
- `string $ip Client-IP.`
- `string $username Benutzername.`
- `int $pairMax Maximale Fehlversuche pro IP-Benutzer-Paar.`
- `int $ipMax Maximale Fehlversuche pro Client-IP.`
- `int $lockSec Sperrfenster in Sekunden.`

**Rückgabe:** `array Status mit 'locked', 'ip_count', 'pair_count', 'max_attempts' und 'lock_seconds'.`

> **Hinweis:** SEC-10: Bewusst kein globaler Lockout pro Benutzername, damit ein Angreifer keinen

#### `live_app.includes.auth.auth_login_record_failure`
Erfasst einen Login-Fehlversuch fuer das IP-Benutzer-Paar und die Client-IP.

**Parameter:**
- `string $ip Client-IP.`
- `string $username Benutzername.`
- `int $lockSec Sperrfenster in Sekunden, in dem Fehlversuche zaehlen.`

**Rückgabe:** `void`

#### `live_app.includes.auth.auth_login_clear_attempts`
Loescht die Fehlversuche fuer das IP-Benutzer-Paar nach erfolgreicher Anmeldung.

**Parameter:**
- `string $ip Client-IP.`
- `string $username Benutzername.`

**Rückgabe:** `void`

> **Hinweis:** Der zeitgebundene IP-Zaehler bleibt erhalten, damit die Schutzfunktion nicht umgangen wird.

#### `live_app.includes.auth.auth_login_progressive_delay`
Verzoegert weitere Login-Versuche progressiv zur Verlangsamung von Brute-Force.

**Parameter:**
- `int $failureCount Bisherige Fehlversuche.`

**Rückgabe:** `void`

> **Hinweis:** Die Verzoegerung ist auf maximal 2 Sekunden begrenzt.

#### `live_app.includes.auth.auth_password_validate`
Prueft ein Passwort gegen die Passwortrichtlinie und sammelt Fehlermeldungen.

**Parameter:**
- `string $password Zu pruefendes Passwort.`

**Rückgabe:** `array Ergebnis mit 'valid' (bool) und 'errors' (Liste der Fehlermeldungen).`

#### `live_app.includes.auth.auth_login_with_credentials`
Meldet einen Benutzer mit Benutzername und Passwort unter Beruecksichtigung der Sperrlogik an.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`
- `string $username Benutzername.`
- `string $password Klartextpasswort.`

**Rückgabe:** `bool True bei erfolgreicher Anmeldung.`

> **Hinweis:** Bei Fehlschlag werden Fehlversuche gezaehlt; im Setup-Modus ist die Anmeldung deaktiviert.

#### `live_app.includes.auth.auth_can`
Prueft, ob der aktuelle Benutzer die angeforderte Berechtigung besitzt.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`
- `string $permission Zu pruefende Berechtigung.`

**Rückgabe:** `bool True, wenn die Berechtigung erlaubt ist.`

#### `live_app.includes.auth.auth_verify_token`
Verifiziert ein Access-Token und liefert den zugehoerigen Benutzer.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`
- `string $raw_token Ungehashtes Access-Token.`

**Rückgabe:** `array|null Benutzerdaten (user_id, username, role, token_id) oder null, wenn ungueltig/abgelaufen.`

> **Hinweis:** Aktualisiert last_used_at bei gueltigem Token.

#### `live_app.includes.auth.auth_require_role`
Erzwingt eine Rollenzugehoerigkeit und leitet sonst auf eine Zielseite um.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`
- `array $roles Erlaubte Rollen.`
- `string $redirect_to Umleitungsziel bei fehlender Berechtigung.`

**Rückgabe:** `void`

> **Hinweis:** Beendet das Skript bei fehlender Berechtigung per exit.

#### `live_app.includes.auth.auth_require_permission_or_403_json`
Erzwingt eine Berechtigung und antwortet sonst mit HTTP 403 als JSON.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`
- `string $permission Erforderliche Berechtigung.`

**Rückgabe:** `void`

> **Hinweis:** Beendet das Skript bei fehlender Berechtigung per exit.

#### `live_app.includes.auth.auth_cookie_is_secure`
Erkennt, ob die aktuelle Verbindung ueber HTTPS laeuft.


**Rückgabe:** `bool True, wenn das Cookie als secure gesetzt werden soll.`

#### `live_app.includes.auth.auth_mark_http_logout`
Setzt ein Cookie, das einen expliziten HTTP-Auth-Logout markiert.


**Rückgabe:** `void`

> **Hinweis:** Das Cookie ist HttpOnly, SameSite=Strict und bei HTTPS secure.

#### `live_app.includes.auth.auth_clear_http_logout`
Entfernt das HTTP-Auth-Logout-Cookie.


**Rückgabe:** `void`

#### `live_app.includes.auth.auth_http_logout_requested`
Prueft, ob ein HTTP-Auth-Logout angefordert wurde.


**Rückgabe:** `bool True, wenn das Logout-Cookie gesetzt ist.`

---

## Modul: `live_app.includes.cli_args` (library)
**Datei:** `live_app/includes/cli_args.php`  
**Zweck:** Einheitlicher Parser fuer CLI-Argumente (--key=value und Positionsparameter). Er beseitigt

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von privaten CLI-Skripten per require_once eingebunden. |
| **Eingaben (`@doc-input`)** | Roh-Argumentliste (typisch globales $argv). |
| **Ausgaben (`@doc-output`)** | Assoziative Optionsliste bzw. Modus plus Optionsliste. |
| **Seiteneffekte (`@doc-side-effects`)** | Keine (reine Funktionen). |

### Funktionen
#### `live_app.includes.cli_args.cli_parse_args`
Trennt den ersten Positionsparameter (Modus) von --key=value-Optionen.

**Parameter:**
- `array<int,string> $argv Rohargumente (inkl. Programmpfad an Position 0).`

**Rückgabe:** `array{mode:string,opts:array<string,string>} Modus und Optionsliste.`

#### `live_app.includes.cli_args.cli_parse_opts`
Kompakter Zugriff auf die Optionsliste fuer Skripte ohne Modusparameter.

**Parameter:**
- `array<int,string> $argv Rohargumente (inkl. Programmpfad an Position 0).`

**Rückgabe:** `array<string,string> Optionsliste ohne fuehrendes "--" (Wert "1" bei Flags ohne "=").`

---

## Modul: `live_app.includes.db_connect` (bootstrap)
**Datei:** `live_app/includes/db_connect.php`  
**Zweck:** Initialisiert Umgebung, Session, Datenbankverbindung und Audit-Kontext und ist die einzige

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von privaten PHP-Seiten und CLI-Skripten frueh eingebunden. |
| **Eingaben (`@doc-input`)** | Umgebungswerte und Session sowie, im Erstfall, den Migrationsaufruf aus scripts/migrate.php. |
| **Ausgaben (`@doc-output`)** | Verfuegbare PDO-Verbindung und initialisierte Laufzeitumgebung. |
| **Seiteneffekte (`@doc-side-effects`)** | Startet die Session, setzt das PHP-Fehlerverhalten, verbindet die Datenbank, setzt die |

### Logikabschnitte & Abläufe
#### Abschnitt `session-bootstrap`
- **Zweck:** Kapselt Ermittlung des Session-Speicherpfads, Verzeichnisanlage und Session-Start.

#### Abschnitt `env-loading`
- **Zweck:** Laedt Konfiguration aus bekannten .env-Dateien und macht sie ueber getenv und $_ENV verfuegbar.

#### Abschnitt `database-bootstrap`
- **Zweck:** Validiert die Datenbankkonfiguration und baut eine robuste PDO-Verbindung auf.

#### Abschnitt `audit-context`
- **Zweck:** Leitet den ausloesenden Benutzer fuer SQL-Trigger her und legt Hashwerte fuer optionale Audit-Metadaten fest.

#### Abschnitt `schema-migration`
- **Zweck:** Prueft per Marker-Datei, ob das Schema bereits initialisiert wurde, und stoesst andernfalls

#### Abschnitt `lc-bridge`
- **Zweck:** Uebernimmt bezahlte Teilnehmer mit Startnummer hoechstens einmal je Intervall in die

### Funktionen
#### `live_app.includes.db_connect.app_session_configured_path`
Liest den in der PHP-Konfiguration hinterlegten Session-Speicherpfad aus.


**Rückgabe:** `string|null Nutzbarer Pfad aus der PHP-Konfiguration oder null, wenn keiner gesetzt ist.`

#### `live_app.includes.db_connect.app_session_ensure_storage_dir`
Stellt sicher, dass das angegebene Session-Verzeichnis existiert und beschreibbar ist.

**Parameter:**
- `string $path Gewuenschter Verzeichnispfad.`

**Rückgabe:** `string|null Verzeichnispfad bei Erfolg, sonst null.`

#### `live_app.includes.db_connect.app_session_bootstrap_path`
Ermittelt einen beschreibbaren Session-Speicherpfad mit kontrollierten Ausweichzielen.


**Rückgabe:** `string|null Nutzbarer Session-Pfad oder null im CLI-Betrieb.`

> **Hinweis:** Webzugriffe weichen bei fehlerhaftem PHP-Sessionpfad bewusst nur auf das private

#### `live_app.includes.db_connect.safe_substr`
Kuerzt eine Zeichenkette multibyte-sicher und faellt auf substr zurueck.

**Parameter:**
- `mixed $value Ausgangswert, wird in einen String umgewandelt.`
- `int $start Startposition.`
- `int|null $length Optionale Laenge.`

**Rückgabe:** `string Gekuerzte Zeichenkette.`

---

## Modul: `live_app.includes.devops_lib` (library)
**Datei:** `live_app/includes/devops_lib.php`  
**Zweck:** Zentrale Dev-Ops-Bibliothek: sichert und leert die Datenbank, setzt Benutzer zurueck,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird vom CLI-Orchestrator scripts/devops.php und vom Web-Endpunkt |
| **Eingaben (`@doc-input`)** | PDO-Verbindung, Umgebungsvariablen (APP_ENV, DB_*) und Parameter der aufrufenden Instanz. |
| **Ausgaben (`@doc-output`)** | Funktionsergebnisse (Arrays) sowie JSONL-Journal unter storage/logs. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt Backups nach storage/backups, Journal/Report nach storage/logs und aendert |

### Funktionen
#### `live_app.includes.devops_lib.devops_default_admin_pass`
Liefert ein optional in der Umgebung konfiguriertes Standard-Passwort, ohne ein


**Rückgabe:** `string Konfiguriertes Passwort oder Leerstring, wenn keines gesetzt ist.`

#### `live_app.includes.devops_lib.devops_is_enabled`
Fail-Closed-Guard: Dev-Ops nur im Entwicklungsmodus (APP_ENV=development/dev/local).


**Rückgabe:** `bool True, wenn der Entwicklungsmodus aktiv ist.`

#### `live_app.includes.devops_lib.devops_env`
Vereinheitlichter Zugriff auf Umgebungswerte fuer CLI und Web.

**Parameter:**
- `string $key Schluesselname.`
- `string $default Rueckfallwert.`

**Rückgabe:** `string Wert oder Default.`

#### `live_app.includes.devops_lib.devops_logs_dir`
Stellt das private storage/logs-Verzeichnis mit restriktiven Rechten bereit.


**Rückgabe:** `string Absoluter Verzeichnispfad.`

#### `live_app.includes.devops_lib.devops_backups_dir`
Stellt das private storage/backups-Verzeichnis bereit.


**Rückgabe:** `string Absoluter Verzeichnispfad.`

#### `live_app.includes.devops_lib.devops_journal_path`
Liefert den taeglichen JSONL-Journalpfad.

**Parameter:**
- `string|null $date Datum (Y-m-d) oder null fuer heute.`

**Rückgabe:** `string Absoluter Dateipfad.`

#### `live_app.includes.devops_lib.devops_pseudonym`
Pseudonymisiert Benutzernamen fuer das Journal, damit keine Klartext-PII protokolliert wird (DSGVO-01).

**Parameter:**
- `string $value Rohwert (z. B. Benutzername).`

**Rückgabe:** `string Erste 12 Hex-Zeichen des SHA-256-Hashes oder Leerstring bei leerer Eingabe.`

> **Hinweis:** Der Bezeichner bleibt stabil, erlaubt also die Zuordnung mehrerer Vorgaenge desselben Kontos,

#### `live_app.includes.devops_lib.devops_journal`
Protokolliert jeden Dev-Ops-Schritt maschinenlesbar (PII-frei) fuer die Auswertung.

**Parameter:**
- `string $mode Modus/Quelle, z.B. 'wipe', 'reset-users', 'seed', 'simulate'.`
- `array<string,mixed> $event Ereignisdaten (bereits PII-frei aufbereitet).`

**Rückgabe:** `void`

> **Hinweis:** Fehler beim Schreiben duerfen den Ablauf nicht unterbrechen; sie werden geloggt.

> **Hinweis:** DSGVO-01: Benutzernamen werden nur als Pseudonym (user_ref) protokolliert; ein etwaig uebergebenes

#### `live_app.includes.devops_lib.devops_tables`
Bestimmt die tatsaechlich existierenden Fach- und LaneCounter-Tabellen (Whitelist).

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`

**Rückgabe:** `array{core:array<int,string>,lc:array<int,string>,users:array<int,string>} Gruppierte Tabellennamen.`

> **Hinweis:** Nur fest hinterlegte Tabellennamen werden zurueckgegeben; variable Namen sind damit ausgeschlossen.

#### `live_app.includes.devops_lib.devops_backup_database`
Sichert Struktur und Daten aller Tabellen, bevor eine destruktive Aktion ausgefuehrt wird.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string $tag Kurzer Kennzeichner fuer den Dateinamen (z.B. 'killswitch').`

**Rückgabe:** `array{ok:bool,file:string,bytes:int,error:string} Ergebnis mit Pfad und Groesse.`

> **Hinweis:** Der Datenbankname wird hart validiert und fuer den Dateinamen bereinigt (SEC-14).

#### `live_app.includes.devops_lib.devops_backups_prune`
Begrenzt die Zahl der Sicherungen auf die letzten Tage (Datenminimierung, DSGVO-01).

**Parameter:**
- `int $keepDays Aufbewahrungsdauer in Tagen (Standard 14, ueber DEVOPS_BACKUP_KEEP_DAYS ueberschreibbar).`

**Rückgabe:** `int Anzahl der geloeschten Dateien.`

> **Hinweis:** Loescht ausschliesslich Dateien auf oberster Ebene im privaten Backup-Verzeichnis, die dem

#### `live_app.includes.devops_lib.devops_wipe_tables`
Entfernt alle Datensaetze der uebergebenen (whitelisted) Tabellen.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array<int,string> $tables Zu leerende Tabellen.`
- `bool $withUsers Benutzerbezogene Tabellen (users, webauthn_credentials, access_tokens) mit leeren.`

**Rückgabe:** `array{ok:bool,cleared:array<int,string>,error:string} Ergebnis mit geleerten Tabellen.`

#### `live_app.includes.devops_lib.devops_reset_users`
Stellt den Zugang wieder her, wenn kein gueltiges Login mehr bekannt ist.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string|null $username Benutzername des neuen Admin-Kontos (null = Standard).`
- `string|null $password Klartextpasswort (null = aus Umgebung/DEVOPS_DEFAULT_ADMIN_PASS).`
- `string|null $role Rolle (null = admin).`

**Rückgabe:** `array{ok:bool,id:int,error:string} Ergebnis mit neuer Benutzer-ID.`

> **Hinweis:** Reused auth_password_validate()/auth_password_hash() der Anwendung; keine schwaecheren Konten.

> **Hinweis:** SEC-02: Ohne uebergebenes bzw. konfiguriertes Passwort wird kein Konto angelegt (Fail-Closed).

#### `live_app.includes.devops_lib.devops_stats`
Liefert ein kompaktes, PII-freies Lagebild der Datenbank.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`

**Rückgabe:** `array<string,int> Kennzahlen (fehlende Tabellen ergeben 0).`

#### `live_app.includes.devops_lib.devops_consistency`
Deckt Dateninkonsistenzen auf, die auf Fehler im Zusammenspiel App/DB hinweisen.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`

**Rückgabe:** `array<string,int> Kennzahlen; Werte > 0 bei den beim Aufrufer als kritisch markierten Keys bedeuten Fehler.`

#### `live_app.includes.devops_lib.devops_journal_read`
Laedt die juengsten Journalzeilen fuer Anzeige und Auswertung.

**Parameter:**
- `int $limit Maximale Anzahl Zeilen.`
- `string $since Kurzdatum (Y-m-d) als untere Grenze oder Leerstring.`

**Rückgabe:** `array<int,array<string,mixed>> Liste der Eintraege (neueste zuletzt).`

#### `live_app.includes.devops_lib.devops_cli_available`
Erkennt, ob proc_open verfuegbar und nicht per disable_functions gesperrt ist.


**Rückgabe:** `bool True, wenn Hintergrundjobs moeglich sind.`

#### `live_app.includes.devops_lib.devops_run_cli_background`
Erlaubt lang laufende Vorgaenge (Seed, Simulation) aus dem Web ohne Request-Blockade.

**Parameter:**
- `array<int,string> $args Argumente fuer scripts/devops.php (ohne den PHP-Interpreter).`
- `string $tag Kennzeichner fuer die Logdatei.`

**Rückgabe:** `array{ok:bool,pid:int,log:string,error:string} Ergebnis mit PID und Logdatei.`

#### `live_app.includes.devops_lib.devops_report`
Fasst den Zustand sowie die protokollierten Vorgaenge zu einem auswertbaren Bericht zusammen.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string $since Kurzdatum (Y-m-d) fuer die Journal-Auswertung oder Leerstring.`

**Rückgabe:** `array{generated_at:string,stats:array<string,int>,consistency:array<string,int>,critical:array<int,string>,journal:array<string,mixed>} Aggregierter Bericht.`

---

## Modul: `live_app.includes.functions` (shared-library)
**Datei:** `live_app/includes/functions.php`  
**Zweck:** Bietet zentrale Hilfsfunktionen fuer Sicherheit, Authentifizierung, Registrierung, Teams, Analytics und Live-Auswertungen.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von privaten PHP-Seiten und APIs eingebunden. |
| **Eingaben (`@doc-input`)** | PDO, Session, Umgebungswerte und Rohdaten aus der gemeinsamen Datenbank. |
| **Ausgaben (`@doc-output`)** | Wiederverwendbare Fach- und Infrastruktur-Funktionen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Session und Umgebungswerte, erzeugt Tokens, sendet Requests und berechnet Auswertungen. |

### Logikabschnitte & Abläufe
#### Abschnitt `session-bootstrap-delegation`
- **Zweck:** Diese Bibliothek startet bewusst keine eigene Session und definiert keine Session-Helfer.
- **Eingabe:** Keine.
- **Ausgabe:** Keine.

#### Abschnitt `session-and-auth-bootstrap`
- **Zweck:** Wandelt einen Wert HTML-sicher fuer die Ausgabe um.

#### Abschnitt `asset-helpers`
- **Zweck:** Liefert die moeglichen absoluten Dateipfade fuer ein relatives Frontend-Asset.

#### Abschnitt `module-delegation`
- **Zweck:** Die ehemalige Monolithdatei ist in Themenmodule aufgeteilt (ARCH-01). Sie werden hier

#### Abschnitt `bug-report`
- **Zweck:** Liefert das Markup eines schwebenden Melde-Buttons mit vorbereitetem mailto-Link zum Bug-Report.

### Funktionen
#### `live_app.includes.functions.db_escape_like`
Entschaerft einen Suchbegriff fuer die Verwendung in einem SQL-LIKE-Muster.

**Parameter:**
- `string $value Roher Suchbegriff.`

**Rückgabe:** `string Wert, in dem die Jokerzeichen % und _ sowie der Escape-Backslash maskiert sind.`

> **Hinweis:** SEC-14: Maskiert % und _ mit Backslash. MySQL nutzt den Backslash als Standard-Escape fuer LIKE,

#### `live_app.includes.functions.app_asset_real_path`
Ermittelt den ersten tatsaechlich vorhandenen Dateipfad eines Frontend-Assets.

**Parameter:**
- `string $relativePath Relativer Asset-Pfad ab dem App-Verzeichnis.`

**Rückgabe:** `string|null Erster existierender Pfad oder null, wenn kein Kandidat existiert.`

#### `live_app.includes.functions.app_asset_version`
Erzeugt eine cachebare Versionskennung aus dem Aenderungszeitpunkt eines Assets.

**Parameter:**
- `string $relativePath Relativer Asset-Pfad ab dem App-Verzeichnis.`

**Rückgabe:** `string Versionskennung (Zeitstempel, 'present' oder 'missing').`

---

## Modul: `live_app.includes.lc_bridge` (library)
**Datei:** `live_app/includes/lc_bridge.php`  
**Zweck:** Uebernimmt bezahlte Teilnehmer mit vergebener Startnummer aus der CheckDeck-Tabelle

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von scripts/lc_bridge.php (CLI) und vom Bootstrap includes/db_connect.php genutzt. |
| **Eingaben (`@doc-input`)** | Gemeinsame MySQL-Datenbank; die Bruecke verbindet sich mit eigenem DB-Benutzer ueber |
| **Ausgaben (`@doc-output`)** | Statistikarray mit Kandidaten- und Aenderungszahl. |
| **Seiteneffekte (`@doc-side-effects`)** | Haelt die LaneCounter-Tabelle schwimmer mit den bezahlten Teilnehmern synchron, pflegt |

### Funktionen
#### `live_app.includes.lc_bridge.lc_bridge_env`
Liest einen Konfigurationswert aus der Umgebung oder aus $_ENV.

**Parameter:**
- `string $key Schluesselname.`

**Rückgabe:** `string|null Wert oder null, wenn nicht gesetzt bzw. leer.`

#### `live_app.includes.lc_bridge.lc_bridge_configured`
Prueft, ob alle fuer die Bruecke noetigen Zugangsdaten gesetzt sind.


**Rückgabe:** `bool true, wenn die Bruecke konfiguriert und damit aktiv ist.`

#### `live_app.includes.lc_bridge.lc_bridge_connect`
Baut eine PDO-Verbindung mit den LaneCounter-Zugangsdaten auf.


**Rückgabe:** `PDO Verbindung zur gemeinsamen Datenbank.`

**Exceptions:**
- `RuntimeException Wenn die Zugangsdaten unvollstaendig sind.`

#### `live_app.includes.lc_bridge.lc_bridge_table_exists`
Prueft, ob eine Tabelle in der verbundenen Datenbank existiert.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string $table Tabellenname.`

**Rückgabe:** `bool true, wenn die Tabelle vorhanden ist.`

#### `live_app.includes.lc_bridge.lc_bridge_column_exists`
Prueft, ob eine Spalte in der verbundenen Datenbank existiert.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string $table Tabellenname.`
- `string $column Spaltenname.`

**Rückgabe:** `bool true, wenn die Spalte vorhanden ist.`

#### `live_app.includes.lc_bridge.lc_bridge_parse_add`
Zerlegt den parameter-Text einer LaneCounter-Action in Schwimmernummer und Bahnenzahl.

**Parameter:**
- `string $parameter JSON-Text im Format [nummer, anzahl, bahnnr].`

**Rückgabe:** `array{nummer:int,bahnen:int}|null Nummer und vorzeichenbehaftete Bahnenzahl oder null bei ungueltigem Text.`

> **Hinweis:** Die Bahnenzahl ist bewusst vorzeichenbehaftet, da LaneCounter auch Ruecknahmen (-1) protokolliert.

#### `live_app.includes.lc_bridge.lc_bridge_local_datetime`
Rechnet einen LaneCounter-Zeitstempel (UTC) in die lokale Ereigniszeit um.

**Parameter:**
- `string $raw Zeitstempel aus actions.zeitstempel, ueblicherweise ISO-8601 mit Z.`

**Rückgabe:** `string|null Lokale Zeit als 'Y-m-d H:i:s' oder null bei unlesbarem Wert.`

> **Hinweis:** LaneCounter sendet Zeitstempel per new Date().toISOString() in UTC. Die Zeitfenster in

#### `live_app.includes.lc_bridge.lc_bridge_mirror_events`
Spiegelt neue LaneCounter-ADD-Ereignisse dauerhaft und personenbezogen nach bahn_ereignisse.

**Parameter:**
- `PDO $readPdo Verbindung mit den LaneCounter-Zugangsdaten (liest actions, schreibt lc_bindung).`
- `PDO $writePdo CheckDeck-Verbindung (schreibt bahn_ereignisse).`
- `array<int,array{teilnehmer_id:int,watermark:int}> $bindings Gebundene Nummern samt Wasserzeichen.`
- `int $actionCeiling Hoechste bereits vorhandene Action-ID; begrenzt den Lesebereich der actions.`

**Rückgabe:** `int Anzahl neu gespiegelter Ereignisse.`

> **Hinweis:** Es werden nur ADD-Aktionen mit id groesser als das jeweilige Wasserzeichen uebernommen. Die

> **Hinweis:** Das INSERT laeuft als INSERT ... ON DUPLICATE KEY UPDATE id = id; MySQL/MariaDB benoetigen dafuer

> **Hinweis:** Nach dem Spiegeln wird das Wasserzeichen jeder gebundenen Nummer nur bis zur hoechsten

#### `live_app.includes.lc_bridge.lc_bridge_sync`
Uebernimmt alle bezahlten Teilnehmer mit Startnummer in die schwimmer-Tabelle, pflegt die

**Parameter:**
- `PDO $pdo Verbindung mit den LaneCounter-Zugangsdaten (liest und schreibt schwimmer/lc_bindung,`
- `PDO|null $writebackPdo Optionale CheckDeck-Verbindung; nur ueber sie werden`

**Rückgabe:** `array{candidates:int,inserted:int,updated:int,adopted:int,reset:int,removed:int,carried:int,events:int,affected:int}`

**Exceptions:**
- `RuntimeException Wenn eine der beteiligten Tabellen fehlt.`

> **Hinweis:** Soll ist die Menge (Startnummer -> Teilnehmer) aller bezahlten Teilnehmer mit Nummer. startnummer

> **Hinweis:** Bindungswechsel loest einen harten Reset der Live-Felder aus; ein Nummernwechsel nimmt dadurch

> **Hinweis:** Uebertrag: Verlaesst eine Nummer das Soll (Freigabe, Zahlung entzogen, Wechsel), wird ihr

> **Hinweis:** Bahn-Ereignisse: Vor dem Bindungsabgleich werden die ADD-Ereignisse aller aktuell gebundenen

#### `live_app.includes.lc_bridge.lc_bridge_overview`
Ermittelt Kennzahlen und verwaiste schwimmer-Zeilen fuer die Bruecken-Verwaltungsseite.

**Parameter:**
- `PDO $pdo Verbindung mit den LaneCounter-Zugangsdaten.`

**Rückgabe:** `array{candidates:int,live_rows:int,bound:int,orphans:list<array<string,mixed>>,harmless:int}`

> **Hinweis:** Verwaist bedeutet: schwimmer-Zeile ohne bezahlten Teilnehmer mit dieser Nummer.

#### `live_app.includes.lc_bridge.lc_bridge_cleanup_harmless`
Entfernt verwaiste schwimmer-Zeilen ohne Bahnen (Datensparsamkeit) samt zugehoeriger Bindungen.

**Parameter:**
- `PDO $pdo Verbindung mit den LaneCounter-Zugangsdaten.`

**Rückgabe:** `int Anzahl entfernter Zeilen.`

> **Hinweis:** Es werden ausschliesslich Zeilen geloescht, die keinem bezahlten Teilnehmer zugeordnet sind und

#### `live_app.includes.lc_bridge.lc_bridge_paths`
Ermittelt Marker- und Sperrdatei der Bruecke, sofern der Lauf im Requestzyklus zulaessig ist.


**Rückgabe:** `array{marker:string,lock:string}|null Pfade oder null, wenn der Lauf unterbleiben soll.`

> **Hinweis:** Buendelt die gemeinsamen Vorpruefungen des gedrosselten und des erzwungenen Laufs.

#### `live_app.includes.lc_bridge.lc_bridge_maybe_run`
Fuehrt die Bruecke hoechstens einmal je LC_BRIDGE_INTERVAL_S im Web-Requestzyklus aus.

**Parameter:**
- `PDO|null $writebackPdo Optionale CheckDeck-Verbindung fuer den Bahnen-Rueckschreib.`

**Rückgabe:** `void`

> **Hinweis:** Der Lauf wird per Dateisperre serialisiert, damit parallele Aufrufe nicht doppelt schreiben.

#### `live_app.includes.lc_bridge.lc_bridge_run_now`
Erzwingt einen Bruecken-Lauf und ignoriert dabei bewusst das Drosselintervall.

**Parameter:**
- `PDO|null $writebackPdo Optionale CheckDeck-Verbindung fuer den Bahnen-Rueckschreib.`

**Rückgabe:** `void`

> **Hinweis:** Gedacht als Sofort-Ausloeser nach fachlichen Ereignissen, etwa der Startnummernvergabe,

> **Hinweis:** Fehler werden wie beim gedrosselten Lauf zurueckgehalten, damit der ausloesende Request

> **Hinweis:** Der Aufrufer muss sicherstellen, dass die ausloesende Aenderung bereits committet ist;

---

## Modul: `live_app.includes.live_analytics` (shared-library)
**Datei:** `live_app/includes/live_analytics.php`  
**Zweck:** Liest die Live-Daten aus den LaneCounter-Tabellen und berechnet Kennzahlen fuer Dashboard und Kiosk.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von includes/functions.php per require_once eingebunden. |
| **Eingaben (`@doc-input`)** | LaneCounter-Verbindung (PDO), Rohpayload und Cachedateien. |
| **Ausgaben (`@doc-output`)** | Normalisierte Uebersichtsmodelle mit Bahnen-, Zeitfenster- und Highlight-Kennzahlen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest die gemeinsame Datenbank und schreibt/liest den Dateicache storage/.live_overview.cache.json. |

### Logikabschnitte & Abläufe
#### Abschnitt `json-live-data`
- **Zweck:** Normalisiert den Parameterwert einer Action zu einer Werteliste.

### Funktionen
#### `live_app.includes.live_analytics.live_mysql_read_action_stats`
Ermittelt die leichtgewichtigen Action-Kennzahlen (5m/15m-Takt, letzter ADD, Gesamtzahl) per SQL-Aggregat.

**Parameter:**
- `PDO $lcPdo LaneCounter-Verbindung zur gemeinsamen Datenbank.`

**Rückgabe:** `array{recent_5m:int,recent_15m:int,last_add_at:int|null,total:int} Aggregatwerte ohne Rohdatentransfer.`

> **Hinweis:** ARCH-02: Ersetzt den frueheren Full-Table-Scan in live_mysql_read_payload(). Es werden nur noch

#### `live_app.includes.live_analytics.live_mysql_read_payload`
Liest die aggregierten Schwimmerdaten aus der gemeinsamen MySQL-Datenbank und ergaenzt leichtgewichtige Action-Kennzahlen.

**Parameter:**
- `PDO $lcPdo LaneCounter-Verbindung zur gemeinsamen Datenbank.`

**Rückgabe:** `array Payload mit 'alleSchwimmer', 'actions', 'statMessages' und 'action_stats'.`

> **Hinweis:** ARCH-02: Die fruehere Vollabfrage von actions (Full-Table-Scan bei jedem 15s-Poll) entfaellt.

#### `live_app.includes.live_analytics.json_live_normalize_name`
Bildet einen anzeigbaren Namen aus Vor-, Nachname oder Nummer.

**Parameter:**
- `array $row Rohe Schwimmerdaten.`

**Rückgabe:** `string Anzeigename oder Fallback wie 'Schwimmer <Nummer>' bzw. 'Unbekannt'.`

#### `live_app.includes.live_analytics.json_live_normalize_swimmer_map`
Vereinheitlicht die unterschiedlichen Schwimmerquellen der JSON zu einer Map nach Nummer.

**Parameter:**
- `array $payload Roh-Payload der Schwimm-JSON.`

**Rückgabe:** `array Nach Schwimmernummer sortierte, normalisierte Schwimmerdaten.`

#### `live_app.includes.live_analytics.json_live_action_timestamp`
Ermittelt den Zeitstempel einer Action aus verschiedenen moeglichen Feldern.

**Parameter:**
- `array $action Action-Datensatz.`

**Rückgabe:** `int|null Unix-Zeitstempel oder null, wenn keiner ermittelbar ist.`

#### `live_app.includes.live_analytics.json_live_action_command`
Liest das Kommando einer Action in Normalform (Grossbuchstaben).

**Parameter:**
- `array $action Action-Datensatz.`

**Rückgabe:** `string Kommando in Grossbuchstaben oder leerer String.`

#### `live_app.includes.live_analytics.json_live_prepare_actions`
Reichert Actions um Kommando und Zeitstempel an und sortiert sie chronologisch.

**Parameter:**
- `array $payload Roh-Payload der Schwimm-JSON.`

**Rückgabe:** `array Sortierte Actions mit internen Feldern '_command' und '_timestamp'.`

#### `live_app.includes.live_analytics.json_live_apply_action_stats`
Aggregiert Bahnen und Aktivstatus aus den Actions in die Schwimmerkarte.

**Parameter:**
- `array<int, array<string, mixed>> $swimmerMap Schwimmerdaten nach Nummer.`
- `list<array<string, mixed>> $actions Vorbereitete Action-Datensaetze.`

**Rückgabe:** `array<int, array<string, mixed>> Aktualisierte Schwimmerkarte inkl. Actions ohne Stammdaten.`

#### `live_app.includes.live_analytics.json_live_load_lane_timeframes`
Wertet aktive Zeitfenster aus und zaehlt die darin gespiegelten Bahn-Ereignisse.

**Parameter:**
- `PDO $pdo Verbindung zur Verwaltungsdatenbank.`

**Rückgabe:** `array Liste der Zeitfenster mit Bahnen und eindeutigen Schwimmern.`

> **Hinweis:** ARCH-02: Statt alle rohen actions in PHP durchzugehen, aggregiert diese Funktion direkt

#### `live_app.includes.live_analytics.participant_lane_windows`
Ordnet die gespiegelten Bahn-Ereignisse eines Teilnehmers den Zeitfenstern zu (Urkundengrundlage).

**Parameter:**
- `PDO $pdo Verbindung zur Verwaltungsdatenbank.`
- `int $teilnehmerId ID des Teilnehmers.`

**Rückgabe:** `array{event_total:int,window_total:int,outside:int,windows:list<array{id:int,name:string,start_at:string,end_at:string,bahnen:int}>}`

> **Hinweis:** Die Ereignisse stammen aus bahn_ereignisse (dauerhafter Spiegel) und werden anhand ihres Zeitstempels

#### `live_app.includes.live_analytics.json_live_build_overview`
Berechnet aus dem Live-Payload das vollstaendige Uebersichtsmodell fuer Dashboard und Kiosk.

**Parameter:**
- `array $payload Roh-Payload der Live-Daten.`
- `PDO|null $pdo Optionale Verbindung fuer Zeitfenster-Statistiken.`
- `string $sourceMode Kennzeichnet die Datenquelle (z. B. 'mysql').`
- `string|null $sourcePath Pfad der Datenquelle fuer Metadaten.`

**Rückgabe:** `array Vollstaendiges Uebersichtsobjekt inkl. Totals, Toplisten und Highlights.`

#### `live_app.includes.live_analytics.live_overview_error_payload`
Erzeugt ein leeres Uebersichtsmodell mit Fehlermeldung im selben Schema.

**Parameter:**
- `string $sourceMode Kennzeichnet die Datenquelle.`
- `string $sourcePath Pfad der Datenquelle.`
- `string $message Fehlermeldung.`

**Rückgabe:** `array Leeres Uebersichtsobjekt mit 'ok'=false und 'error'.`

#### `live_app.includes.live_analytics.live_load_overview`
Laedt die Live-Uebersicht aus den LaneCounter-Tabellen der gemeinsamen MySQL-Datenbank mit Fehlerfallback.

**Parameter:**
- `PDO|null $pdo Optionale CheckDeck-Verbindung fuer Zeitfenster-Statistiken.`

**Rückgabe:** `array Uebersichtsmodell oder Fehlerpayload.`

> **Hinweis:** Die Live-Daten werden ueber LC_DB_USER/LC_DB_PASS gelesen. Auf dem Webspace ist das

> **Hinweis:** Ohne gesetzte LaneCounter-Zugangsdaten liefert die Funktion einen Fehlerpayload.

#### `live_app.includes.live_analytics.live_overview_cache_read`
Liest die zwischengespeicherte Live-Uebersicht, sofern sie innerhalb der TTL noch gueltig ist.

**Parameter:**
- `string $cacheFile Absoluter Pfad der Cache-Datei.`
- `int $ttl Gueltigkeitsdauer in Sekunden.`

**Rückgabe:** `array|null Zwischengespeicherte Uebersicht oder null bei fehlendem/abgelaufenem/unlesbarem Cache.`

#### `live_app.includes.live_analytics.live_overview_cache_write`
Schreibt die Live-Uebersicht atomar in die Cache-Datei.

**Parameter:**
- `string $cacheFile Absoluter Pfad der Cache-Datei.`
- `array $overview Fertig berechnetes Uebersichtsmodell.`

**Rückgabe:** `void`

> **Hinweis:** Der Schreibvorgang erfolgt ueber eine temporaere Datei und rename(), damit parallele Leser

#### `live_app.includes.live_analytics.event_live_load_overview`
Laedt die Veranstaltungs-Uebersicht ueber die allgemeine Live-Quelle.

**Parameter:**
- `PDO $pdo Verbindung fuer Zeitfenster-Statistiken.`

**Rückgabe:** `array Uebersichtsmodell oder Fehlerpayload.`

---

## Modul: `live_app.includes.registration` (shared-library)
**Datei:** `live_app/includes/registration.php`  
**Zweck:** Buendelt Teilnehmererstellung, Registrierungscodes, Team-Verwaltung, Startnummernvergabe und Anmelde-Benachrichtigungen.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von includes/functions.php per require_once eingebunden. |
| **Eingaben (`@doc-input`)** | PDO, roh eingegebene Teilnehmer-/Teamdaten und Umgebungsvariablen. |
| **Ausgaben (`@doc-output`)** | Funktionen zur Teilnehmer- und Teamverwaltung inklusive Startnummernvergabe. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt in die Datenbank (Teilnehmer, Teams, Startnummern) und kann Benachrichtigungen senden. |

### Logikabschnitte & Abläufe
#### Abschnitt `notifications`
- **Zweck:** Meldet eine neue Anmeldung datensparsam an einen explizit konfigurierten ntfy-Kanal.

#### Abschnitt `registration-codes`
- **Zweck:** Liefert das abtippfreundliche Zeichenalphabet fuer Registrierungscodes.

#### Abschnitt `team-helpers`
- **Zweck:** Laedt alle benannten Teams als ID-Name-Paare.

#### Abschnitt `startnummern`
- **Zweck:** Schlaegt eine naechste Startnummer unter Bevorzugung teamreservierter Nummern vor.

### Funktionen
#### `live_app.includes.registration.registration_code_normalize`
Vereinheitlicht einen Registrierungscode auf Grossbuchstaben ohne Trennzeichen.

**Parameter:**
- `string $code Roh-Code.`

**Rückgabe:** `string Normalisierter Code.`

#### `live_app.includes.registration.registration_name_normalize`
Bereinigt einen Namensstring und begrenzt dessen Laenge.

**Parameter:**
- `string $name Roh-Name.`
- `int $maxLen Maximale Laenge; 0 bedeutet keine Begrenzung.`

**Rückgabe:** `string Bereinigter Name.`

#### `live_app.includes.registration.registration_code_format`
Formatiert einen Registrierungscode in Vierergruppen fuer die Anzeige.

**Parameter:**
- `string $code Roh-Code.`

**Rückgabe:** `string Formatierter Code mit Bindestrichen oder leerer String.`

#### `live_app.includes.registration.luhn_mod_n_check_char`
Berechnet die Luhn-Mod-N-Pruefziffer fuer einen Code-Rumpf.

**Parameter:**
- `string $body Code-Rumpf ohne Pruefziffer.`
- `string $alphabet Verwendetes Zeichenalphabet.`

**Rückgabe:** `string Berechnete Pruefziffer.`

**Exceptions:**
- `RuntimeException Wenn das Alphabet zu kurz ist oder ein Zeichen nicht im Alphabet vorkommt.`

#### `live_app.includes.registration.registration_code_generate`
Erzeugt einen neuen Registrierungscode mit angehaengter Pruefziffer.

**Parameter:**
- `int $random_len Anzahl der Zufallszeichen im Rumpf.`

**Rückgabe:** `string Vollstaendiger Code inklusive Pruefziffer.`

#### `live_app.includes.registration.registration_code_is_valid`
Prueft die Gueltigkeit eines Registrierungscodes anhand seiner Pruefziffer.

**Parameter:**
- `string $code Zu pruefender Code.`

**Rückgabe:** `bool True, wenn der Code formal gueltig ist.`

#### `live_app.includes.registration.registration_create_participant`
Legt einen neuen Teilnehmer nach einheitlicher Validierung, Dublettenpruefung und Team-Anlage an.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $input Rohwerte der Anmeldung (vorname, nachname, volljaehrig, geschlecht, team_select,`

**Rückgabe:** `array Ergebnis mit 'success' (bool), 'error' (string), 'code' (string) sowie den Normalwerten`

**Exceptions:**
- `PDOException Wenn ein Fehler ausserhalb der Code-Kollision (SQLSTATE 23000) auftritt.`

> **Hinweis:** ARCH-09: Gemeinsame Erstelllogik fuer die oeffentliche Anmeldung (index.php) und die interne

> **Hinweis:** Die (optionale) Foto-/Ton-Einwilligung ist freiwillig (Art. 7 Abs. 4 DSGVO) und blockiert nur

#### `live_app.includes.registration.team_name_normalize`
Bereinigt einen Teamnamen und begrenzt dessen Laenge.

**Parameter:**
- `string|null $name Roh-Teamname.`

**Rückgabe:** `string|null Bereinigter Teamname oder null, wenn leer.`

#### `live_app.includes.registration.team_get_or_create_id`
Liefert die ID eines Teams und legt es bei Bedarf atomar neu an.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`
- `string|null $teamname Teamname.`

**Rückgabe:** `int|null Team-ID oder null bei leerem Namen oder Fehler.`

#### `live_app.includes.registration.team_get_name_by_id`
Ermittelt den Namen eines Teams anhand seiner ID.

**Parameter:**
- `PDO $pdo MySQL-Verbindung.`
- `int|null $team_id Team-ID.`

**Rückgabe:** `string|null Teamname oder null, wenn nicht vorhanden.`

#### `assign_startnummer`
Kapselt Startnummernvergabe, Wunschnummernpruefung und optionale Zahlungsmarkierung in einer

**Parameter:**
- `PDO $pdo MySQL-Verbindung (Verwaltungs-Datenbank).`
- `int $teilnehmer_id ID des Ziel-Teilnehmers.`
- `int|null $team_id Optionale Team-ID zur Bevorzugung reservierter Nummern; ohne Angabe wird die`
- `int $wunschnummer Wunschnummer > 0; 0 bedeutet automatische Vergabe.`
- `bool $markPaid Markiert den Teilnehmer in derselben Transaktion als bezahlt.`

**Rückgabe:** `int|null Vergebene Startnummer oder null, wenn keine Nummer verfuegbar ist.`

**Exceptions:**
- `RuntimeException Wenn der Teilnehmer fehlt, die Wunschnummer bereits vergeben ist oder das`

> **Hinweis:** Eigene Transaktion wird nur gestartet, wenn der Aufrufer noch keine aktiv hat; eine bestehende

---

## Modul: `live_app.includes.security_bootstrap` (bootstrap)
**Datei:** `live_app/includes/security_bootstrap.php`  
**Zweck:** Zentrale Sicherheitsgrundlage der Anwendung. Buendelt Logging, robuste Fehlerbehandlung,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird frueh aus includes/db_connect.php eingebunden; die einzelnen Schritte werden dort an der |
| **Eingaben (`@doc-input`)** | Umgebungswerte (APP_ENV, APP_DEBUG sowie optionale APP_SESSION_*), Session-Status und Request-Kontext. |
| **Ausgaben (`@doc-output`)** | Stellt die Funktionen app_log_error(), app_register_error_handlers(), app_session_harden_ini(), |
| **Seiteneffekte (`@doc-side-effects`)** | Setzt Session-INI-Werte, registriert Fehler-Handler und schreibt Logdateien. Startet selbst |

### Logikabschnitte & Abläufe
#### Abschnitt `config-helpers`
- **Zweck:** Liest Umgebungswerte robust aus getenv und $_ENV und leitet den Entwicklungsmodus ab.

#### Abschnitt `error-logging`
- **Zweck:** Schreibt Anwendungsfehler in eine eigene Logdatei und registriert dauerhaft aktive Fehler-Handler.

#### Abschnitt `session-hardening`
- **Zweck:** Haertet die PHP-Session (INI, Idle-/Absolut-Timeout, ID-Rotation) gegen Hijacking und Fixation.

#### Abschnitt `request-guards`
- **Zweck:** Erzwingt zulaessige HTTP-Methoden und setzt einen Basisschutz gegen MIME-Sniffing.

#### Abschnitt `csv-safety`
- **Zweck:** Neutralisiert CSV-Formeleinschleusung (CSV-Injection) fuer exportierte Zellen.

#### Abschnitt `json-response`
- **Zweck:** Vereinheitlicht JSON-Antworten von AJAX-Endpunkten mit konsistenten HTTP-Statuscodes.

### Funktionen
#### `live_app.includes.security_bootstrap.app_security_env`
Liest einen Umgebungswert bevorzugt aus getenv und ersatzweise aus $_ENV.

**Parameter:**
- `string $key Name des Umgebungswerts.`
- `string $default Rueckfallwert, wenn der Wert fehlt oder leer ist.`

**Rückgabe:** `string Gelesener Wert oder Rueckfallwert.`

#### `live_app.includes.security_bootstrap.app_security_is_dev`
Ermittelt, ob die Anwendung im Entwicklungsmodus laeuft.


**Rückgabe:** `bool True fuer APP_ENV in {development, dev, local}, sonst false.`

#### `live_app.includes.security_bootstrap.app_storage_dir`
Liefert einen absoluten Pfad innerhalb des privaten storage-Verzeichnisses.

**Parameter:**
- `string $sub Optionaler Unterordner relativ zu storage.`

**Rückgabe:** `string Absoluter Verzeichnispfad.`

#### `live_app.includes.security_bootstrap.app_timezone_apply`
Setzt eine einheitliche Anwendungszeitzone (STAB-21), damit Zeitstempel in Logs


**Rückgabe:** `string Die tatsaechlich gesetzte Zeitzone.`

> **Hinweis:** Die Zeitzone stammt aus APP_TIMEZONE; Standard ist Europe/Berlin passend zum Veranstaltungsort.

#### `live_app.includes.security_bootstrap.app_log_error`
Schreibt eine Fehlermeldung mit Zeitstempel in storage/logs/app-error.log.

**Parameter:**
- `string $message Zu protokollierende Meldung.`

**Rückgabe:** `void`

> **Hinweis:** Faellt auf error_log() zurueck, wenn die Logdatei nicht schreibbar ist.

#### `live_app.includes.security_bootstrap.app_register_error_handlers`
Registriert Fehler-, Exception- und Shutdown-Handler dauerhaft, unabhaengig von APP_DEBUG.


**Rückgabe:** `void`

> **Hinweis:** In Produktion bleiben Details verborgen (display_errors=0), in der Entwicklung werden sie angezeigt.

#### `live_app.includes.security_bootstrap.app_session_harden_ini`
Setzt die Session-INI-Werte fuer strikte, cookiefreie und ausreichend lange Session-IDs.


**Rückgabe:** `void`

> **Hinweis:** Muss vor session_start() aufgerufen werden und ist im CLI-Betrieb sowie nach Sessionstart wirkungslos.

#### `live_app.includes.security_bootstrap.app_session_expire`
Verwirft die aktuelle Session vollstaendig und entfernt das Session-Cookie.


**Rückgabe:** `void`

#### `live_app.includes.security_bootstrap.app_session_enforce_timeouts`
Erzwingt Idle- und Absolut-Timeout der Session und rotiert die Session-ID regelmaessig.


**Rückgabe:** `void`

> **Hinweis:** Standardwerte: Idle 1800 s, Absolut 43200 s, Rotation 900 s. Ueber APP_SESSION_IDLE,

#### `live_app.includes.security_bootstrap.app_enforce_request_guards`
Blockiert unzulaessige HTTP-Methoden, begrenzt POST-Payloads und setzt den nosniff-Header.


**Rückgabe:** `void`

> **Hinweis:** Erlaubt GET, HEAD und POST; alles andere wird mit 405 beendet.

> **Hinweis:** N-04: Zusaetzlich fuer POST ein Payload-Limit (CONTENT_LENGTH > 262144 Byte -> 413) und eine

#### `live_app.includes.security_bootstrap.app_require_post`
Erzwingt die HTTP-Methode POST fuer zustandsaendernde Endpunkte.


**Rückgabe:** `void`

> **Hinweis:** Antwortet bei falscher Methode mit 405 und einer JSON-Fehlermeldung.

#### `live_app.includes.security_bootstrap.app_csv_safe`
Entschaerft CSV-Zellwerte, die als Formel interpretiert werden koennten.

**Parameter:**
- `string $value Rohwert der CSV-Zelle.`

**Rückgabe:** `string Abgesicherter Wert ohne Formelinjektion.`

> **Hinweis:** Kritische Startzeichen sind =, +, -, @ sowie Tab, CR und LF; auch nach fuehrenden Leerzeichen wird geprueft.

#### `live_app.includes.security_bootstrap.app_json_response`
Sendet eine JSON-Antwort mit explizitem HTTP-Status und beendet die Anfrage.

**Parameter:**
- `array<string,mixed> $payload Antwortdaten, die JSON-kodiert werden.`
- `int $status HTTP-Statuscode (Default 200).`

> **Hinweis:** ARCH-10: Zentrale Antwortfunktion fuer AJAX-Endpunkte. Uebliche Codes: 200 Erfolg,

---

## Modul: `live_app.includes.webauthn` (shared-library)
**Datei:** `live_app/includes/webauthn.php`  
**Zweck:** Implementiert die biometrische Anmeldung (WebAuthn) inklusive CBOR-/COSE-Dekodierung und Signaturpruefung.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von includes/functions.php per require_once eingebunden. |
| **Eingaben (`@doc-input`)** | Client-Data/Attestation aus dem Browser und gespeicherte Public Keys. |
| **Ausgaben (`@doc-output`)** | Funktionen zum Erzeugen von Challenges und zum Verifizieren von Registrierung/Authentifizierung. |
| **Seiteneffekte (`@doc-side-effects`)** | Keine direkten; prueft ausschliesslich kryptografische Signaturen. |

### Logikabschnitte & Abläufe
#### Abschnitt `webauthn`
- **Zweck:** Kodiert Binaerdaten Base64-URL-konform ohne Auffuellzeichen.

### Funktionen
#### `live_app.includes.webauthn.webauthn_base64url_decode`
Dekodiert einen Base64-URL-String zurueck in Binaerdaten.

**Parameter:**
- `string $data Base64-URL-kodierter String.`

**Rückgabe:** `string Dekodierte Rohdaten.`

#### `live_app.includes.webauthn.webauthn_cbor_decode`
Dekodiert einen CBOR-Wert ab der aktuellen Offset-Position fuer WebAuthn-Daten.

**Parameter:**
- `string $data CBOR-kodierte Rohdaten.`
- `int &$offset Leseposition, wird beim Dekodieren fortgeschrieben.`
- `int $depth Aktuelle Rekursionstiefe (intern).`

**Rückgabe:** `mixed Dekodierter Wert (int, string, array oder map) oder null bei ungueltigen Daten.`

> **Hinweis:** Der Offset wird als Referenz uebergeben und waehrend der Rekursion aktualisiert.

> **Hinweis:** SEC-03: Lesevorgaenge pruefen die verbleibende Laenge; Rekursionstiefe (max. 8) und

#### `live_app.includes.webauthn.webauthn_cose_public_key_to_pem`
Wandelt einen COSE-EC2-Schluessel in ein PEM-Format fuer openssl_verify um.

**Parameter:**
- `array $coseKey Dekodierter COSE-Schluessel.`

**Rückgabe:** `string|null PEM-Public-Key oder null bei nicht unterstuetztem Schluesseltyp.`

#### `live_app.includes.webauthn.webauthn_generate_challenge`
Erzeugt eine zufaellige WebAuthn-Challenge.


**Rückgabe:** `string Base64-URL-kodierte Challenge (ohne Padding), passend zum clientDataJSON-Format.`

> **Hinweis:** Die Challenge muss Base64-URL-kodiert sein, da der Browser sie im clientDataJSON ebenfalls Base64-URL-kodiert zurueckliefert.

#### `live_app.includes.webauthn.webauthn_expected_origin`
Liefert die kanonisch konfigurierte Origin der Anwendung fuer die WebAuthn-Pruefung.


**Rückgabe:** `string Origin ohne abschliessenden Schraegstrich oder leerer String, wenn nicht konfiguriert.`

> **Hinweis:** SEC-03: Die Origin stammt aus APP_ORIGIN und nicht aus dem Request, damit gefaelschte

#### `live_app.includes.webauthn.webauthn_rp_id`
Ermittelt die Relying-Party-ID aus der Konfiguration (nicht aus dem Request-Header).


**Rückgabe:** `string Relying-Party-ID (Domain ohne Schema/Port).`

> **Hinweis:** SEC-03: Reihenfolge WEBAUTHN_RP_ID, sonst Host aus APP_ORIGIN. Der HTTP-Header wird

#### `live_app.includes.webauthn.webauthn_verify_registration`
Verifiziert die WebAuthn-Registrierung und extrahiert Credential-ID und Public Key.

**Parameter:**
- `string $clientDataJSON ClientData als JSON.`
- `string $attestationObject CBOR-kodiertes Attestation-Objekt.`
- `string $expectedChallenge Erwartete Challenge.`

**Rückgabe:** `array|null Daten mit 'credential_id', 'public_key' und 'sign_count' oder null bei Prueffehler.`

> **Hinweis:** SEC-03: Prueft zusaetzlich die Origin der Client-Daten (APP_ORIGIN), begrenzt die

#### `live_app.includes.webauthn.webauthn_verify_authentication`
Verifiziert eine WebAuthn-Anmelde-Assertion per Signaturpruefung.

**Parameter:**
- `string $credentialIdB64 Base64-URL-kodierte Credential-ID.`
- `string $clientDataJSON ClientData als JSON.`
- `string $authenticatorData Authenticator-Daten.`
- `string $signature Signatur ueber die Assertion.`
- `string $publicKeyPem PEM-Public-Key des Credentials.`
- `string $expectedChallenge Erwartete Challenge.`
- `int $storedSignCount Zuletzt gespeicherter Signaturzaehler des Credentials.`
- `int|null &$newSignCount Wird bei Erfolg auf den neuen Zaehler gesetzt (Ausgabeparameter).`

**Rückgabe:** `bool True, wenn die Assertion gueltig ist.`

> **Hinweis:** SEC-03: Prueft die Origin der Client-Daten und vergleicht den Signaturzaehler mit dem

---

## Modul: `live_app.index` (page-controller)
**Datei:** `live_app/index.php`  
**Zweck:** Stellt die Hauptseite fuer Anmeldung und oeffentliche Eventinformationen bereit.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf der Startseite. |
| **Eingaben (`@doc-input`)** | Session, Formularwerte, Datenbank und Konfiguration. |
| **Ausgaben (`@doc-output`)** | HTML der oeffentlichen Hauptseite. |
| **Seiteneffekte (`@doc-side-effects`)** | Kann Formulardaten verarbeiten und Persistenz ausloesen. |

### Oeffentliche Routen (Proxies)
- **`live_web.index`** – `live_web/index.php`
  - Zweck: Oeffentliche Startseiten-Route, die in die private Anwendungsimplementierung delegiert.

---

## Modul: `live_app.numbers` (page-controller)
**Datei:** `live_app/numbers.php`  
**Zweck:** Verwaltet Startnummern, Reservierungen und Zuweisungen für Teilnehmer und Teams.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf durch berechtigte Benutzer. |
| **Eingaben (`@doc-input`)** | Session, Berechtigungen, Formularwerte und Datenbank. |
| **Ausgaben (`@doc-output`)** | HTML oder Aktionsantworten für die Startnummernverwaltung. |
| **Seiteneffekte (`@doc-side-effects`)** | Ändert Startnummernstatus und Teilnehmerzuordnungen in der Datenbank. |

### Logikabschnitte & Abläufe
#### Abschnitt `numbers-actions`
- **Zweck:** Verarbeitet Reservieren, Freigeben und direkte Zuweisung von Startnummern.

#### Abschnitt `numbers-data-loading`
- **Zweck:** Lädt Nummernbestand, Teamreservierungen und freie Zuordnungsdaten für die Seite.

### Oeffentliche Routen (Proxies)
- **`live_web.numbers`** – `live_web/numbers.php`
  - Zweck: Oeffentliche Route fuer die Startnummernverwaltung mit Delegation in die private Anwendung.

---

## Modul: `live_app.scripts.backup` (script)
**Datei:** `live_app/scripts/backup.php`  
**Zweck:** Fuehrt Backup-Aufgaben ausserhalb der Weboberflaeche aus.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI- oder Scheduler-Aufruf. |
| **Eingaben (`@doc-input`)** | Dateisystem, Datenbank und Konfiguration. |
| **Ausgaben (`@doc-output`)** | Statusausgaben und erzeugte Sicherungsdateien. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt Backup-Dateien und greift auf Datenquellen zu. |

---

## Modul: `live_app.scripts.create_admin` (script)
**Datei:** `live_app/scripts/create_admin.php`  
**Zweck:** Legt einen Admin-Benutzer fuer den Initialbetrieb oder Notfall an.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf durch Administratoren. |
| **Eingaben (`@doc-input`)** | Benutzername, optionale Rolle (argv), interaktiv eingegebenes Passwort, Datenbank und Konfiguration. |
| **Ausgaben (`@doc-output`)** | Angelegter Admin-Benutzer oder Fehlermeldung. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt Benutzerdaten in die Datenbank. |

### Funktionen
#### `live_app.scripts.create_admin.create_admin_read_password`
Liest ein Passwort interaktiv von der Standardeingabe und verbirgt es nach Moeglichkeit.


**Rückgabe:** `string Eingegebenes Passwort ohne Zeilenumbruch.`

> **Hinweis:** SEC-13: Das Passwort wird nicht mehr als Prozessargument uebergeben (sonst in Prozessliste und

---

## Modul: `live_app.scripts.devops` (script)
**Datei:** `live_app/scripts/devops.php`  
**Zweck:** Dev-Ops-Orchestrator fuer Test-/Entwicklungsumgebungen: setzt Benutzer zurueck, sichert und

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf: php scripts/devops.php <modus> [--param=wert ...] |
| **Eingaben (`@doc-input`)** | Datenbankverbindung aus config/.env; Parameter ueber die Kommandozeile. |
| **Ausgaben (`@doc-output`)** | Konsolenbericht (STDOUT/STDERR) und Journal; Exit 0=OK, 1=Fehler, 2=Guard/Setup. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt Backups, Journal, Report und aendert bei destruktiven Modi die Datenbank. |

### Funktionen
#### `live_app.scripts.devops.devops_out`
Einheitliche Konsolenausgabe des Dev-Ops-Werkzeugs.

**Parameter:**
- `string $message Meldung.`

**Rückgabe:** `void`

#### `live_app.scripts.devops.devops_err`
Einheitliche Fehlerausgabe des Dev-Ops-Werkzeugs.

**Parameter:**
- `string $message Meldung.`

**Rückgabe:** `void`

#### `live_app.scripts.devops.devops_parse_args`
Trennt den ersten Positionsparameter (Modus) von --key=value-Optionen.

**Parameter:**
- `array<int,string> $argv Rohargumente.`

**Rückgabe:** `array{mode:string,opts:array<string,string>} Modus und Optionsliste.`

> **Hinweis:** ARCH-19: Delegiert an den gemeinsamen Parser cli_parse_args() (includes/cli_args.php).

#### `live_app.scripts.devops.devops_run_php`
Fuehrt Seed bzw. Simulations-Harness aus, ohne die eigene Umgebung zu verunreinigen.

**Parameter:**
- `string $scriptPath Absoluter Pfad zum PHP-Skript.`
- `array<int,string> $args Argumente (ohne Interpreter).`
- `array<string,string> $env Zusaetzliche Umgebungsvariablen.`

**Rückgabe:** `int Exit-Code des gestarteten Prozesses.`

> **Hinweis:** SEC-05: Aufruf ohne Shell als Argument-Array (proc_open); kein escapeshellarg-String mehr.

---

## Modul: `live_app.scripts.diagnose` (script)
**Datei:** `live_app/scripts/diagnose.php`  
**Zweck:** Prueft Konfiguration, Datenbank und Laufzeitbedingungen ausserhalb der Weboberflaeche.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf durch Betrieb oder Entwickler. |
| **Eingaben (`@doc-input`)** | Umgebung, Datenbank und Dateisystem. |
| **Ausgaben (`@doc-output`)** | Statusausgaben fuer Diagnosezwecke. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest System- und Konfigurationszustand. |

---

## Modul: `live_app.scripts.lc_bridge` (cli-script)
**Datei:** `live_app/scripts/lc_bridge.php`  
**Zweck:** Fuehrt die Uebernahme bezahlter Teilnehmer mit Startnummer aus teilnehmer in die

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf: php scripts/lc_bridge.php |
| **Eingaben (`@doc-input`)** | Gemeinsame MySQL-Datenbank; die Bruecke verbindet sich mit eigenem DB-Benutzer ueber |
| **Ausgaben (`@doc-output`)** | Statuszeile mit Kandidatenzahl und geschriebenen Zeilen. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt fehlende schwimmer-Zeilen an und aktualisiert Stammdaten bestehender Zeilen; |

---

## Modul: `live_app.scripts.merge_schwimmerdaten` (cli-script)
**Datei:** `live_app/scripts/merge_schwimmerdaten.py`  
**Zweck:** Fuehrt CSV-Stammdaten und JSON-Eventlogs zu einer aktualisierten Ergebnis-CSV zusammen.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI-Aufruf durch Entwickler oder Betrieb. |
| **Eingaben (`@doc-input`)** | CSV-Datei, JSON-Backup und optionale Zeitfensterdatei. |
| **Ausgaben (`@doc-output`)** | Aktualisierte CSV-Datei und Statusausgaben im Terminal. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest Eingabedateien und schreibt eine neue Ausgabedatei. |

---

## Modul: `live_app.scripts.migrate` (migration-module)
**Datei:** `live_app/scripts/migrate.php`  
**Zweck:** Stellt Tabellen, Spalten, Indizes, Fremdschluessel und Audit-Trigger idempotent her und

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Direkter CLI-Aufruf "php live_app/scripts/migrate.php [--force-triggers]" oder einmalige |
| **Eingaben (`@doc-input`)** | PDO-Verbindung zu MySQL/MariaDB sowie optionale Kommandozeilenparameter. |
| **Ausgaben (`@doc-output`)** | Ergebnisarray mit Status, Marker-Kennzeichnung und Protokolleintraegen, im CLI zusaetzlich Textausgabe. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt Datenbankstrukturen und Trigger an, bereinigt Startnummern-Konflikte und schreibt die Marker-Datei. |

### Logikabschnitte & Abläufe
#### Abschnitt `storage-and-marker`
- **Zweck:** Kapselt Pfade, Verzeichnisanlage und die Marker-Datei, die den Migrationszustand dokumentiert.

#### Abschnitt `schema-introspection`
- **Zweck:** Bietet schlanke Metadatenabfragen, die ausschliesslich im Migrationslauf verwendet werden.

#### Abschnitt `table-catalog`
- **Zweck:** Definiert die Mengen der zu erstellenden Basistabellen in abhaengigkeitsfreier Reihenfolge.

#### Abschnitt `column-and-index-migration`
- **Zweck:** Bringt Bestandsinstallationen auf den Spalten- und Indexstand des Referenzschemas.

#### Abschnitt `data-consistency`
- **Zweck:** Stellt Startnummern-Grunddaten, Teamverknuepfungen und die Eindeutigkeit der Startnummern sicher.

#### Abschnitt `audit-triggers`
- **Zweck:** Beschreibt und pflegt die Audit-Trigger, die Datenbankaenderungen in audit_log protokollieren.

#### Abschnitt `migration-runner`
- **Zweck:** Steuert die Reihenfolge aller Migrationsschritte und stellt den oeffentlichen Einstieg bereit.

#### Abschnitt `cli-entry`
- **Zweck:** Startet die Migration ausschliesslich bei direktem CLI-Aufruf dieser Datei.

### Funktionen
#### `live_app.scripts.migrate.app_migration_storage_dir`
Liefert das private Storage-Verzeichnis und legt es bei Bedarf an.


**Rückgabe:** `string|null Absoluter Pfad zum Storage-Verzeichnis oder null, wenn es nicht nutzbar ist.`

#### `live_app.scripts.migrate.app_migration_marker_path`
Ermittelt den Pfad der Schema-Marker-Datei, deren Existenz den Abschluss der Migration signalisiert.


**Rückgabe:** `string Absoluter Pfad der Marker-Datei.`

#### `live_app.scripts.migrate.app_migration_acquire_lock`
Sichert die Erstmigration gegen parallele Aufrufe mittels Advisory File-Lock ab.

**Parameter:**
- `float $timeoutSeconds Maximale Wartezeit in Sekunden, bevor der Aufruf aufgibt.`

**Rückgabe:** `resource|null Offenes Lock-Handle oder null, wenn der Lock nicht innerhalb des Timeouts erworben wurde.`

#### `live_app.scripts.migrate.app_migration_release_lock`
Gibt einen zuvor erworbenen Advisory File-Lock wieder frei.

**Parameter:**
- `resource|null $handle Lock-Handle aus app_migration_acquire_lock().`

**Rückgabe:** `void`

#### `live_app.scripts.migrate.app_migration_write_marker`
Schreibt die Marker-Datei, damit nachfolgende Requests keine DDL-Pruefungen mehr ausfuehren.

**Parameter:**
- `string $source Kennzeichnung des ausloesenden Kontexts, u. a. "web" oder "cli".`

**Rückgabe:** `bool True bei erfolgreichem Schreiben.`

#### `live_app.scripts.migrate.app_migration_table_exists`
Prueft, ob eine Tabelle in der aktuellen Datenbank existiert.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string $table Tabellenname.`

**Rückgabe:** `bool True, wenn die Tabelle existiert.`

#### `live_app.scripts.migrate.app_migration_column_exists`
Prueft, ob eine Spalte in einer Tabelle existiert.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string $table Tabellenname.`
- `string $column Spaltenname.`

**Rückgabe:** `bool True, wenn die Spalte existiert.`

#### `live_app.scripts.migrate.app_migration_index_exists`
Prueft, ob ein Index oder Unique-Key in einer Tabelle existiert.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string $table Tabellenname.`
- `string $index Indexname.`

**Rückgabe:** `bool True, wenn der Index existiert.`

#### `live_app.scripts.migrate.app_migration_trigger_exists`
Prueft, ob ein Trigger in der aktuellen Datenbank existiert.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string $trigger Triggername.`

**Rückgabe:** `bool True, wenn der Trigger existiert.`

#### `live_app.scripts.migrate.app_migration_exec`
Fuehrt einen DDL-Schritt aus und protokolliert Erfolg oder Ueberspringen.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `string $sql Auszufuehrendes SQL-Statement.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`
- `string $label Sprechende Bezeichnung des Schritts.`
- `bool $optional True, wenn Fehler toleriert und nur protokolliert werden sollen.`

**Rückgabe:** `bool True, wenn das Statement erfolgreich ausgefuehrt wurde.`

**Exceptions:**
- `PDOException Wenn $optional false ist und das Statement fehlschlaegt.`

#### `live_app.scripts.migrate.app_migration_table_statements`
Liefert die CREATE-Statements der Basistabellen in FK-tauglicher Reihenfolge.


**Rückgabe:** `array<string,string> Abbildung Tabellenname auf CREATE TABLE IF NOT EXISTS-Statement.`

> **Hinweis:** Die Kerntabelle teilnehmer wird hier bewusst nicht angelegt: Sie ist Voraussetzung aus

#### `live_app.scripts.migrate.app_migration_ensure_tables`
Erstellt alle fehlenden Basistabellen inklusive access_tokens und webauthn_credentials.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

**Exceptions:**
- `PDOException Wenn eine Pflichttabelle nicht angelegt werden kann.`

#### `live_app.scripts.migrate.app_migration_ensure_columns`
Ergaenzt fehlende Spalten und Indizes in teilnehmer, startnummern, lc_bindung, lane_timeframes und webauthn_credentials.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

#### `live_app.scripts.migrate.app_migration_drop_legacy_columns`
Entfernt historische Request-Metadaten-Spalten, sofern sie noch vorhanden sind.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

> **Hinweis:** Die fachliche Bereinigung inklusive Berichtsfunktion liegt in scripts/privacy_cleanup.php.

#### `live_app.scripts.migrate.app_migration_seed_startnummern`
Fuellt den Startnummern-Pool einmalig mit den Nummern 1 bis 999.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

#### `live_app.scripts.migrate.app_migration_seed_lane_timeframes`
Legt einmalig die Beispiel-Zeitfenster dieser Veranstaltung an, wenn noch keine existieren.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

> **Hinweis:** Die Fenster spiegeln die LaneCounter-Spezialzeiten (Tag1 0-12h, Geisterstunde 12-13h,

> **Hinweis:** Der Schritt greift nur, wenn lane_timeframes leer ist, damit gepflegte Fenster nie ueberschrieben werden.

#### `live_app.scripts.migrate.app_migration_backfill_teams`
Ueberfuehrt Freitext-Teamnamen in die teams-Tabelle und synchronisiert die Verweise.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

#### `live_app.scripts.migrate.app_migration_ensure_team_foreign_keys`
Legt die Fremdschluessel zwischen Teilnehmern, Startnummern und Teams an, sofern sie fehlen.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

#### `live_app.scripts.migrate.app_migration_enforce_unique_startnummer`
Bereinigt ungueltige Startnummern und erzwingt die Eindeutigkeit von teilnehmer.startnummer.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

> **Hinweis:** Nullwerte bleiben von der Unique-Regel unberuehrt, da MySQL mehrere NULL-Werte in einem

#### `live_app.scripts.migrate.app_migration_repair_startnummer_consistency`
Heilt einmalig verwaiste Zuordnungen zwischen teilnehmer und startnummern.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

> **Hinweis:** Nacharbeiten zu Befund B3: Das frueher bei jedem GET ausgefuehrte Reparatur-UPDATE aus numbers.php

> **Hinweis:** Die Richtung ist bewusst einseitig: teilnehmer.startnummer gilt als fuehrend, die zugehoerige

#### `live_app.scripts.migrate.app_migration_audit_catalog`
Hinterlegt je ueberwachter Tabelle den Primaerschluessel und die zu protokollierenden Spalten.


**Rückgabe:** `array<string,array{pk:string,columns:array<int,string>}> Katalog der Audit-Tabellen.`

#### `live_app.scripts.migrate.app_migration_trigger_definitions`
Erzeugt die Triggerdefinitionen fuer alle vorhandenen Audit-Tabellen.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`

**Rückgabe:** `array<string,string> Abbildung Triggername auf CREATE TRIGGER-Statement.`

> **Hinweis:** Die Trigger lesen den ausloesenden Benutzer aus den Session-Variablen

#### `live_app.scripts.migrate.app_migration_ensure_triggers`
Legt fehlende Audit-Trigger an und erneuert sie nur bei expliziter Anforderung.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `bool $force True, wenn bestehende Trigger verworfen und neu erstellt werden sollen.`
- `array $log Protokollpuffer, wird per Referenz ergaenzt.`

**Rückgabe:** `void`

> **Hinweis:** Das bedingte Vorgehen vermeidet ein DROP/CREATE bei jedem Aufruf und damit ein Zeitfenster,

#### `live_app.scripts.migrate.app_migration_run`
Fuehrt die vollstaendige, idempotente Schema-Migration aus.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $options Optionen: force_triggers (bool) erzwingt das Neuerstellen aller Audit-Trigger.`

**Rückgabe:** `array{status:string,log:array<int,string>} Status und Protokoll des Migrationslaufs.`

**Exceptions:**
- `PDOException Wenn ein Pflichtschritt, etwa das Anlegen der Basistabellen, fehlschlaegt.`

#### `live_app.scripts.migrate.app_migration_maybe_run`
Fuehrt die Migration nur bei fehlender Marker-Datei aus und schuetzt sie per File-Lock.

**Parameter:**
- `PDO $pdo Aktive Datenbankverbindung.`
- `array $options Optionen: force (bool) ignoriert die Marker-Datei, force_triggers (bool)`

**Rückgabe:** `array{status:string,marker_written:bool,log:array<int,string>} Ergebnis des Aufrufs.`

> **Hinweis:** Bei einem Timeout des File-Locks wird die Migration bewusst uebersprungen, da ein anderer

#### `live_app.scripts.migrate.app_migration_cli_main`
Wertet Kommandozeilenparameter aus, fuehrt die Migration aus und gibt das Protokoll aus.

**Parameter:**
- `array<int,string> $arguments Argumentliste ohne Skriptnamen.`

**Rückgabe:** `int Prozess-Rueckgabewert, 0 bei Erfolg.`

#### `live_app.scripts.migrate.app_migration_handle_direct_cli_call`
Erkennt einen direkten CLI-Aufruf dieser Datei und startet dann die Migration.


**Rückgabe:** `void`

> **Hinweis:** Wird diese Datei von db_connect.php eingebunden, unterscheidet sich SCRIPT_FILENAME vom

---

## Modul: `live_app.scripts.privacy_cleanup` (script)
**Datei:** `live_app/scripts/privacy_cleanup.php`  
**Zweck:** Bereinigt personenbezogene Daten nach definierten Datenschutzregeln oder Fristen.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI- oder Scheduler-Aufruf. |
| **Eingaben (`@doc-input`)** | Datenbank, Konfiguration und Retentionsregeln. |
| **Ausgaben (`@doc-output`)** | Statusausgaben der Bereinigung. |
| **Seiteneffekte (`@doc-side-effects`)** | Aendert oder anonymisiert Datenbankinhalte. |

---

## Modul: `live_app.seed_test_data` (script)
**Datei:** `live_app/seed_test_data.php`  
**Zweck:** Erzeugt umfangreiche, qualitativ hochwertige Testdaten fuer alle Funktionsbereiche des 24h-Schwimmen-Systems.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Ausschliesslich CLI-Aufruf: php seed_test_data.php [--participants=300] [--teams=20] [--paid-ratio=0.8] [--truncate] |
| **Eingaben (`@doc-input`)** | Bestehende Datenbankverbindung aus config/.env; Umfang und Verteilung ueber CLI-Optionen. |
| **Ausgaben (`@doc-output`)** | Testdatensaetze in teams, teilnehmer, startnummern, users, lane_timeframes, access_tokens. |
| **Seiteneffekte (`@doc-side-effects`)** | Fuegt Testdaten in die Datenbank ein. Bestehende Daten werden NICHT geloescht (INSERT IGNORE). |

### Funktionen
#### `live_app.seed_test_data.seed_parse_opts`
Steuert Umfang und Verteilung der Testdaten (Teilnehmerzahl, Teams, Bezahlquote).

**Parameter:**
- `array<int,string> $argv Rohargumente der Kommandozeile.`

**Rückgabe:** `array<string,string> Optionen ohne fuehrendes -- (Wert "1" bei Flags ohne =).`

> **Hinweis:** ARCH-19: Delegiert an den gemeinsamen Parser cli_parse_opts() (includes/cli_args.php).

---

## Modul: `live_app.timeframes` (page-controller)
**Datei:** `live_app/timeframes.php`  
**Zweck:** Pflegt Zeitfenster fuer spaetere Live-Auswertungen nach Abschnitt oder Schicht.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | HTTP-Aufruf durch berechtigte Benutzer. |
| **Eingaben (`@doc-input`)** | Session, Berechtigungen, Formularwerte und Datenbank. |
| **Ausgaben (`@doc-output`)** | HTML oder Aktionsantworten fuer Zeitfenster. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt Zeitfenster an, aendert sie oder deaktiviert sie. |

### Funktionen
#### `live_app.timeframes.tf_dt_local_date`
Formatiert einen Datenbank-Zeitstempel als lokales Datum fuer Formularfelder.

**Parameter:**
- `string|null $dbValue Datenbankwert oder null.`

**Rückgabe:** `string Datum im Format Y-m-d oder Leerstring.`

#### `live_app.timeframes.tf_dt_local_time`
Formatiert einen Datenbank-Zeitstempel als lokale Uhrzeit fuer Formularfelder.

**Parameter:**
- `string|null $dbValue Datenbankwert oder null.`

**Rückgabe:** `string Uhrzeit im Format H:i oder Leerstring.`

#### `live_app.timeframes.tf_dt_display`
Formatiert einen Datenbank-Zeitstempel menschenlesbar fuer die Tabellenansicht.

**Parameter:**
- `string|null $dbValue Datenbankwert oder null.`

**Rückgabe:** `string Datum im Format d.m.Y H:i, '-' bei leerem Wert oder Originalwert bei ungueltigem Datum.`

#### `live_app.timeframes.tf_dt_db`
Setzt Datum und Uhrzeit zu einem internen Datenbank-Zeitstempel zusammen.

**Parameter:**
- `string $dateValue Datumswert aus dem Formular.`
- `string $timeValue Uhrzeitwert aus dem Formular.`
- `bool $isEnd Kennzeichnet die Endzeit; dann wird die letzte Minute (:59) gesetzt.`

**Rückgabe:** `string|null Zeitstempel im Format Y-m-d H:i:s oder null bei fehlenden oder ungueltigen Werten.`

#### `live_app.timeframes.tf_escape`
Wandelt einen Rohwert HTML-sicher fuer die Zeitfensteransicht um.

**Parameter:**
- `string $value Rohwert.`

**Rückgabe:** `string HTML-escaped Wert.`

#### `live_app.timeframes.tf_row_overlap`
Ermittelt Paare sich ueberlappender aktiver Zeitfenster zur Konfliktanzeige.

**Parameter:**
- `array $rows Liste der Zeitfenster-Zeilen.`

**Rückgabe:** `array Liste der ueberlappenden Paare aus je zwei Zeitfenster-Bereichen.`

### Oeffentliche Routen (Proxies)
- **`live_web.timeframes`** – `live_web/timeframes.php`
  - Zweck: Oeffentliche Route fuer die Pflege von Zeitfenstern mit Delegation in die private Anwendung.

---

## Modul: `live_web.bootstrap` (bootstrap)
**Datei:** `live_web/_bootstrap.php`  
**Zweck:** Lokalisiert den privaten Anwendungscode und stellt einen sicheren Loader fuer oeffentliche Wrapper-Routen bereit.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von oeffentlichen PHP-Entry-Points eingebunden. |
| **Eingaben (`@doc-input`)** | Umgebungsvariable APP_PRIVATE_ROOT und Dateisystem. |
| **Ausgaben (`@doc-output`)** | Geladene private PHP-Datei oder HTTP-500 bei Fehlkonfiguration. |
| **Seiteneffekte (`@doc-side-effects`)** | Prueft Verzeichnisse und bindet Zielcode ein. |

### Funktionen
#### `live_web.bootstrap.app_private_root`
Lokalisiert den privaten Code ueber die Umgebungsvariable APP_PRIVATE_ROOT oder bekannte Kandidatenpfade.


**Rückgabe:** `string Absoluter Pfad zum privaten Wurzelverzeichnis.`

> **Hinweis:** Bricht mit HTTP 500 ab, wenn keine gueltige Wurzel gefunden wird.

#### `live_web.bootstrap.app_require_private`
Kapselt das sichere Einbinden privater Zielrouten fuer oeffentliche Wrapper.

**Parameter:**
- `string $relativePath Pfad relativ zum privaten Wurzelverzeichnis.`

**Rückgabe:** `void`

> **Hinweis:** Bricht mit HTTP 500 ab, wenn die Zieldatei fehlt.

---

## Modul: `live_web.assets.admin-sidebar-init` (frontend-controller)
**Datei:** `live_web/assets/admin-sidebar-init.js`  
**Zweck:** Setzt den gemerkten Einklapp-Zustand der Admin-Navigation vor dem Rendern, damit die Sidebar nicht kurz aufblitzt.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird synchron im <body> von live_app/admin.php vor der Navigation geladen. |
| **Eingaben (`@doc-input`)** | LocalStorage-Schluessel admin_sidebar_collapsed_v1. |
| **Ausgaben (`@doc-output`)** | Setzt die Klasse admin-sidebar-collapsed am <html>-Element. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest LocalStorage und veraendert das Wurzelelement. |

---

## Modul: `live_web.assets.admin` (style)
**Datei:** `live_web/assets/admin.css`  
**Zweck:** Enthaelt die seitenspezifischen Styles der Admin-Oberflaeche (Navigation, Tabellen, Formulare, Modale, Dark-Theme).

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Stylesheet aus live_app/admin.php (nach assets/style.css). |
| **Eingaben (`@doc-input`)** | HTML-Struktur der Admin-Seite und die CSS-Variablen aus style.css. |
| **Ausgaben (`@doc-output`)** | Gestyltes Layout der Admin-Oberflaeche. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst ausschliesslich die Darstellung dieser Seite. |

### Logikabschnitte & Abläufe
#### Abschnitt `admin-layout-natural-flow */`
- **Zweck:** Stellt den Admin-Bereich auf natuerlichen Seitenfluss um: Alle Bereiche

#### Abschnitt `admin-sidebar-collapse */`
- **Zweck:** Klappt die Navigationsspalte auf Wunsch ein, damit der Inhaltsbereich die volle Breite nutzt.

---

## Modul: `live_web.assets.admin` (frontend-controller)
**Datei:** `live_web/assets/admin.js`  
**Zweck:** Steuert Kasseninteraktion, QR-Scan, Suchtrefferaufbau und Zahlungsaktionen der Admin-Oberflaeche.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Skript aus live_app/admin.php (nach assets/app.js). |
| **Eingaben (`@doc-input`)** | DOM-Elemente, data-Attribute (can-pay/can-change-num), meta[name=csrf-token] und window.appFetchJson. |
| **Ausgaben (`@doc-output`)** | Interaktive Kassen-, Tabellen- und Modal-Ablaeufe. |
| **Seiteneffekte (`@doc-side-effects`)** | Sendet HTTP-Requests an AJAX-Endpunkte und aktualisiert DOM-Bereiche. |

### Logikabschnitte & Abläufe
#### Abschnitt `cashier-client`
- **Zweck:** Steuert Kasseninteraktion, QR-Scan, Suchtrefferaufbau und Zahlungsaktionen im eingebetteten Admin-Skript.

#### Abschnitt `settings-client`
- **Zweck:** Verwaltet Designeinstellungen, Sprache, Veranstaltungsart und App-Reset.

#### Abschnitt `viewframe-scroll-top`
- **Zweck:** Positioniert den Viewframe (Inhaltsbereich) nach jedem Laden und Navigationsschritt exakt am oberen Viewport-Rand. Sticky-Logo-Höhe wird berücksichtigt.

#### Abschnitt `admin-sidebar-collapse */`
- **Zweck:** Merkt sich das Ein-/Ausklappen der Navigationsspalte, damit der Inhalt die volle Breite nutzen kann. */

#### Abschnitt `admin-back-navigation`
- **Zweck:** Stellt bei der System-Zurueck-Geste die vorherige Admin-Ansicht (Sektion, Sprungmarke

#### Abschnitt `webauthn-client`
- **Zweck:** Steuert die biometrische Anmeldung und Registrierung per WebAuthn.

---

## Modul: `live_web.assets.app` (frontend-controller)
**Datei:** `live_web/assets/app.js`  
**Zweck:** Initialisiert globale UI-Helfer, Modale, Tabellenwerkzeuge und AJAX-Aktionen der Weboberflaeche.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt die zentrale Frontend-Datei. |
| **Eingaben (`@doc-input`)** | DOM, Fetch-Endpunkte, LocalStorage und CSS-Klassen. |
| **Ausgaben (`@doc-output`)** | Interaktive Bedienlogik fuer Admin- und Dashboard-Seiten. |
| **Seiteneffekte (`@doc-side-effects`)** | Veraendert DOM, sendet HTTP-Requests und speichert UI-Zustand im Browser. |

### Logikabschnitte & Abläufe
#### Abschnitt `app-navigation`
- **Zweck:** Einheitlicher In-App-Navigationsstack fuer alle Seiten. Die native System-Zurueck-Geste

#### Abschnitt `scroll-to-top`
- **Zweck:** Setzt beim Laden jeder Seite die Scrollposition auf den oberen Viewport-Rand.

#### Abschnitt `alerts`
- **Zweck:** Steuert das automatische Ausblenden neuer und bestehender Statusmeldungen.

#### Abschnitt `display-mode`
- **Zweck:** Erkennt die verfuegbare Anzeigebreite und markiert die Seite explizit als Mobil- oder Desktopmodus.

#### Abschnitt `registration-autoscroll`
- **Zweck:** Scrollt nach dem Laden sanft bis knapp unter das DLRG-Logo, falls der eigentliche Seiteninhalt sonst noch verdeckt waere.

#### Abschnitt `team-selection`
- **Zweck:** Steuert die Umschaltung zwischen bestehender Teamauswahl und Eingabe eines neuen Teams.

#### Abschnitt `modal-base`
- **Zweck:** Kapselt das generische Oeffnen und Schliessen von Modalen inklusive Fokusfuehrung.

#### Abschnitt `participant-lane-windows`
- **Zweck:** Rendert die Bahnen je Zeitfenster (Urkundengrundlage) in einen beliebigen Container.

#### Abschnitt `participant-edit`
- **Zweck:** Oeffnet die Bearbeitung eines Teilnehmers, befuellt das Formular und uebernimmt Aenderungen per AJAX.

#### Abschnitt `participant-lanes-view`
- **Zweck:** Oeffnet die schreibgeschuetzte Detailansicht der gespiegelten Bahnen je Zeitfenster (Urkundengrundlage).

#### Abschnitt `participant-delete`
- **Zweck:** Loescht einen Teilnehmer nach Rueckfrage und aktualisiert die Liste direkt im Browser.

#### Abschnitt `table-state-storage`
- **Zweck:** Verwaltet den gespeicherten Tabellenzustand fuer Sichtbarkeit und stabile Identifikation pro Tabelle.

#### Abschnitt `table-search-toolkit`
- **Zweck:** Stellt die Bausteine der Live-Suche fuer Tabellen bereit: Normalisierung, unscharfer Wortvergleich und Trefferhervorhebung.

#### Abschnitt `data-table-enhancement`
- **Zweck:** Erweitert Tabellen um Filter, Sortierung, Spaltenauswahl und Drag-and-drop.
- **Seiteneffekte:** Liest und schreibt Tabellenzustand in LocalStorage und veraendert DOM-Struktur.

#### Abschnitt `table-live-search`
- **Zweck:** Ermoeglicht das schnelle Finden von Eintraegen in langen Listen ueber eine sofort filternde Suche direkt an der Tabelle.

#### Abschnitt `team-management`
- **Zweck:** Verwaltet Teammitglieder in einem Modal und verbindet Suche, Zuordnung und Entfernen per AJAX.

#### Abschnitt `audit-log`
- **Zweck:** Laedt, filtert, erweitert und loescht Audit-Eintraege in der Admin-Oberflaeche.

### Funktionen
#### `live_web.assets.app.escapeHtml`
Wandelt einen Wert in HTML-sichere Ausgabe um (Schutz vor XSS bei dynamischem Markup).


#### `live_web.assets.app.appBack`
Geht einen Schritt in der Browser-Historie zurueck, alternativ per Fallback-URL weiter.


#### `live_web.assets.app.appNav.push`
Legt einen neuen In-App-Navigationseintrag an, damit die System-Zurueck-Geste hierhin zurueckfuehrt.


#### `live_web.assets.app.appNav.replace`
Ersetzt den aktuellen Eintrag (z. B. Basiszustand beim Laden) ohne zusaetzlichen History-Schritt.


#### `live_web.assets.app.appNav.registerViewRestorer`
Registriert eine Rueckruf-Funktion, die bei der System-Zurueck-Geste eine In-Page-Ansicht wiederherstellt.


#### `live_web.assets.app.appNav.openLayer`
Oeffnet eine Overlay-Ebene (z. B. Modal) als eigenen Navigationseintrag; die System-Zurueck-Geste schliesst sie zuerst.


#### `live_web.assets.app.appFetchJson`
Fuehrt einen JSON-Fetch mit AbortController-Timeout und einheitlicher Rueckgabe aus.

**Parameter:**
- `{string} url Ziel-URL des Requests.`
- `{Object} [options] Zusaetzliche Fetch-Optionen (werden zusammengefuehrt).`
- `{number} [timeoutMs=10000] Timeout in Millisekunden, nach dem der Request abgebrochen wird.`

**Rückgabe:** `{Promise<{ok: boolean, status: number, data: any}>} Ergebnis mit Status und geparster JSON-Nutzlast.`

#### `live_web.assets.app.appSetupResizableTable`
Macht eine Tabelle per Ziehgriff in der Kopfzeile spaltengenau veraenderbar und merkt

**Parameter:**
- `{HTMLTableElement} table Die zu aktivierende Tabelle (benoetigt einen thead).`
- `{Object} [options] Konfiguration mit storageKey und minWidth.`

**Rückgabe:** `{void}`

#### `normalizeSearchText`
Vereinheitlicht Suchtexte fuer den Vergleich (Kleinschreibung, einfache Leerzeichen).

**Parameter:**
- `value Beliebiger Text.`

**Rückgabe:** `Normalisierter Text.`

#### `wordMatchesTerm`
Prueft ein einzelnes Wort auf Teilstring-, unscharfen oder tippfehlertoleranten Treffer.

**Parameter:**
- `word Normalisiertes Wort aus der Zelle.`
- `term Normalisierter Suchbegriff.`

**Rückgabe:** `true, wenn das Wort als Treffer gilt.`

#### `parseSearchQuery`
Zerlegt die Eingabe in Suchbegriffe und erkennt Spaltenpraefixe wie team: oder name:.

**Parameter:**
- `raw Rohe Eingabe aus dem Suchfeld.`

**Rückgabe:** `Liste aus Begriffen mit optionalem Spaltenalias.`

#### `applyFilter`
Blendet Zeilen aus und ein, die zu lokaler und globaler Suche passen, und pflegt Trefferzaehler sowie Leermeldung.


---

## Modul: `live_web.assets.bridge` (style)
**Datei:** `live_web/assets/bridge.css`  
**Zweck:** Enthaelt die seitenspezifischen Styles der LaneCounter-Bruecke (Statuskarten, Tabelle,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Stylesheet aus live_app/bridge.php (nach assets/style.css). |
| **Eingaben (`@doc-input`)** | HTML-Struktur der Brueckenseite und die CSS-Variablen aus style.css. |
| **Ausgaben (`@doc-output`)** | Gestyltes Layout der Brueckenverwaltung. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst ausschliesslich die Darstellung dieser Seite. |

---

## Modul: `live_web.assets.bug_report` (style)
**Datei:** `live_web/assets/bug-report.css`  
**Zweck:** Enthaelt die Styles des schwebenden Bug-Report-Buttons (nur Testphase, SEC-16).

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird bei aktivem Melde-Button von live_app/includes/functions.php (bug_report_fab()) per <link> geladen. |
| **Eingaben (`@doc-input`)** | Der Button traegt die Klasse .bug-report-fab. |
| **Ausgaben (`@doc-output`)** | Gestylter, fest positionierter Melde-Button. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst ausschliesslich die Darstellung des Buttons; blendet ihn im Druck aus. |

---

## Modul: `live_web.assets.dashboard` (style)
**Datei:** `live_web/assets/dashboard.css`  
**Zweck:** Enthaelt die seitenspezifischen Styles des Dashboards (Kennzahlen, Live-Anzeigen, Fortschritt).

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Stylesheet aus live_app/dashboard/dashboard.php (nach assets/style.css). |
| **Eingaben (`@doc-input`)** | HTML-Struktur der Dashboard-Seite und die CSS-Variablen aus style.css. |
| **Ausgaben (`@doc-output`)** | Gestyltes Layout des Dashboards. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst ausschliesslich die Darstellung dieser Seite. |

---

## Modul: `live_web.assets.dashboard` (frontend-controller)
**Datei:** `live_web/assets/dashboard.js`  
**Zweck:** Steuert Uhrzeit, Auto-Refresh und Online-Status der Dashboard-Uebersicht.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Skript aus live_app/dashboard/dashboard.php (nach assets/app.js). |
| **Eingaben (`@doc-input`)** | DOM-Elemente der Dashboard-Seite, LocalStorage und window.appFetchJson. |
| **Ausgaben (`@doc-output`)** | Laufend aktualisierte Uhr- und Statusanzeigen. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt LocalStorage-Schluessel dash_auto und laedt die Seite bei Bedarf neu. |

### Funktionen
#### `live_app.dashboard.dashboard.applyProgress`
Setzt die Breite des Bezahlstatus-Fortschrittsbalkens CSP-konform per CSSOM.


> **Hinweis:** DA-SEC-01: Der Prozentwert kommt aus dem data-Attribut; die Breite wird ueber die

#### `live_app.dashboard.dashboard.setOfflineState`
Markiert den Dashboard-Status als offline, ohne die Seite hart neu zu laden.


#### `live_app.dashboard.dashboard.autoRefreshTick`
Prueft vor dem Neuladen die Erreichbarkeit des Servers und laedt nur dann neu.


> **Hinweis:** ARCH-16: Kein harter location.reload() ohne Erreichbarkeitspruefung; appFetchJson

---

## Modul: `live_web.assets.devops_css` (style)
**Datei:** `live_web/assets/devops.css`  
**Zweck:** Layout und Darstellung der Dev-Ops-Konsole / Kill-Switch (Zero-CDN, lokal).

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von live_app/devops.php eingebunden. |
| **Eingaben (`@doc-input`)** | Globale Design-Tokens aus assets/style.css. |
| **Ausgaben (`@doc-output`)** | Stilregeln fuer Status, Aktionen, Formulare und Job-Log. |
| **Seiteneffekte (`@doc-side-effects`)** | Keine (reine Darstellung). |

---

## Modul: `live_web.assets.devops` (frontend-controller)
**Datei:** `live_web/assets/devops.js`  
**Zweck:** Steuert die Dev-Ops-Konsole (Kill-Switch): Status laden, Datenbank sichern/leeren, Benutzer

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von live_app/devops.php eingebunden (Zero-CDN, Vanilla JS). |
| **Eingaben (`@doc-input`)** | CSRF-Token aus #devops_csrf, Formularwerte der Dev-Ops-Konsole. |
| **Ausgaben (`@doc-output`)** | Dynamische Aktualisierung von Status, Hinweisen und Job-Ausgabe. |
| **Seiteneffekte (`@doc-side-effects`)** | Sendet AJAX-Requests an devops.php und aktualisiert das DOM. |

### Funktionen
#### `live_web.assets.devops.devopsRequest`
Einheitlicher Aufruf ueber window.appFetchJson() mit CSRF und Timeout.


#### `live_web.assets.devops.devopsAlert`
Gibt Nutzer-Feedback zu Aktionen aus (kein innerHTML mit Serverdaten).


#### `live_web.assets.devops.devopsBusy`
Verhindert Doppel-Submits bei kritischen Aktionen.


#### `live_web.assets.devops.devopsRenderStatus`
Uebertraegt die Server-Kennzahlen in die Konsole.


#### `live_web.assets.devops.refreshStatus`
Aktualisiert Kennzahlen ohne Seiten-Reload.


#### `live_web.assets.devops.runBackup`
Kill-Switch Schritt 1: Datenbank sichern.


#### `live_web.assets.devops.runWipe`
Destruktive Aktion mit expliziter Bestaetigung.


#### `live_web.assets.devops.runReset`
Stellt den Zugang wieder her.


#### `live_web.assets.devops.runSeed`
Seed-Job mit anschliessender Log-Beobachtung.


#### `live_web.assets.devops.runSimulate`
Simulation in Echtzeit oder zeitgerafft (speed).


#### `live_web.assets.devops.watchJob`
Pollt devops_job_tail, bis der Job beendet wirkt oder das Limit erreicht ist.


#### `live_web.assets.devops.loadReport`
Zeigt den aggregierten Bericht als JSON.


#### `live_web.assets.devops.initDevops`
Initialisiert Event-Handler nach dem Laden der Seite.


---

## Modul: `live_web.assets.event_live` (style)
**Datei:** `live_web/assets/event_live.css`  
**Zweck:** Enthaelt die seitenspezifischen Styles der Live-Eventansicht (Kiosk-Darstellung, Slides, Vollbild).

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Stylesheet aus live_app/dashboard/event_live.php (eigenstaendig, ohne assets/style.css). |
| **Eingaben (`@doc-input`)** | HTML-Struktur der Live-Eventseite, lokale CSS-Variablen und Theme-Attribute. |
| **Ausgaben (`@doc-output`)** | Gestyltes Kiosk-Layout der Live-Eventansicht. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst ausschliesslich die Darstellung dieser Seite. |

---

## Modul: `live_web.assets.event_live` (frontend-controller)
**Datei:** `live_web/assets/event_live.js`  
**Zweck:** Steuert das automatische Rotieren der Live-Slides, das Nachladen der Eventdaten und die Kiosk-Bedienung.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Skript aus live_app/dashboard/event_live.php. |
| **Eingaben (`@doc-input`)** | DOM-Elemente, data-Attribute (endpoint/initial) und die Live-JSON-Schnittstelle. |
| **Ausgaben (`@doc-output`)** | Fortlaufend aktualisierte Live-Slides im Kiosk-Modus. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt LocalStorage-Schluessel event_live_rotation und laedt Daten per HTTP nach. |

---

## Modul: `live_web.assets.export` (style)
**Datei:** `live_web/assets/export.css`  
**Zweck:** Enthaelt die seitenspezifischen Styles der Exportseite (Filterformular, Spaltenauswahl,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Stylesheet aus live_app/export.php (nach assets/style.css). |
| **Eingaben (`@doc-input`)** | HTML-Struktur der Exportseite und die CSS-Variablen aus style.css. |
| **Ausgaben (`@doc-output`)** | Gestyltes Layout des Datenexports. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst ausschliesslich die Darstellung dieser Seite. |

---

## Modul: `live_web.assets.export` (frontend-controller)
**Datei:** `live_web/assets/export.js`  
**Zweck:** Steuert die Exportseite: Spaltenauswahl, Reihenfolge der Exportspalten, Quellenwechsel

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird am Ende von live_app/export.php per <script src=".../export.js"> geladen (nach app.js). |
| **Eingaben (`@doc-input`)** | Formular #export-form mit data-default-columns, Checkboxen input[name="columns[]"], |
| **Ausgaben (`@doc-output`)** | Aktualisiert die Spaltenreihenfolge, sendet das Formular bei Quellenwechsel und macht |
| **Seiteneffekte (`@doc-side-effects`)** | Liest/schreibt Spaltenbreiten im LocalStorage und sendet Formular-Submits. |

### Funktionen
#### `live_web.assets.export.getCheckboxes`
Liefert alle Spalten-Checkboxen als Array.


#### `live_web.assets.export.getSelectedKeys`
Ermittelt die Schluessel aller ausgewaehlten Spalten.


#### `live_web.assets.export.getColumnLabel`
Liest die Beschriftung einer Spalte aus der zugehoerigen Checkbox.


#### `live_web.assets.export.renderSelectedColumns`
Rendert die Liste der ausgewaehlten Spalten samt Reihenfolge und aktualisiert das


---

## Modul: `live_web.assets.json_live` (style)
**Datei:** `live_web/assets/json_live.css`  
**Zweck:** Enthaelt die seitenspezifischen Styles der animierten JSON-Live-Uebersicht (Karten, Listen, Diagramme).

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Stylesheet aus live_app/dashboard/json_live.php (eigenstaendig, ohne assets/style.css). |
| **Eingaben (`@doc-input`)** | HTML-Struktur der JSON-Live-Seite und lokale CSS-Variablen. |
| **Ausgaben (`@doc-output`)** | Gestyltes Layout der Live-Uebersicht. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst ausschliesslich die Darstellung dieser Seite. |

---

## Modul: `live_web.assets.json_live` (frontend-controller)
**Datei:** `live_web/assets/json_live.js`  
**Zweck:** Laedt und rendert die animierte Live-Uebersicht der JSON-Daten mit Auto-Refresh.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Skript aus live_app/dashboard/json_live.php. |
| **Eingaben (`@doc-input`)** | DOM-Elemente, data-Attribut data-initial und die Live-JSON-Schnittstelle. |
| **Ausgaben (`@doc-output`)** | Fortlaufend aktualisierte Kennzahlen- und Listenansicht. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt LocalStorage-Schluessel json_live_refresh und laedt Daten per HTTP nach. |

---

## Modul: `live_web.assets.numbers` (style)
**Datei:** `live_web/assets/numbers.css`  
**Zweck:** Enthaelt die seitenspezifischen Styles der Startnummernverwaltung (Nummernkacheln,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Stylesheet aus live_app/numbers.php (nach assets/style.css). |
| **Eingaben (`@doc-input`)** | HTML-Struktur der Startnummernseite und die CSS-Variablen aus style.css. |
| **Ausgaben (`@doc-output`)** | Gestyltes Layout der Startnummernverwaltung. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst ausschliesslich die Darstellung dieser Seite. |

---

## Modul: `live_web.assets.numbers` (frontend-controller)
**Datei:** `live_web/assets/numbers.js`  
**Zweck:** Steuert die Startnummernverwaltung (Tab-Umschaltung, Statusfilter, Freigabe-/Zuweisungsdialog)

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird am Ende von numbers.php per <script src=".../numbers.js"> geladen. |
| **Eingaben (`@doc-input`)** | data-Attribute am <body> (data-can-assign, data-can-unassign), an den Nummernfeldern |
| **Ausgaben (`@doc-output`)** | Aktualisiert DOM-Zustand (Tabs, Filter, Dialoge) und setzt Formularaktionen. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest/schreibt sessionStorage (Filter-/Tab-Zustand) und localStorage (Theme). |

### Funktionen
#### `live_web.assets.numbers.switchTab`
Wechselt den sichtbaren Nummernbereich und markiert den aktiven Tab.


#### `live_web.assets.numbers.applyFilter`
Filtert die Nummernfelder nach Status, Suchtext und aktivem Tab.


#### `live_web.assets.numbers.openNumModal`
Oeffnet den Dialog fuer eine einzelne Startnummer und blendet je Status die passenden Aktionen ein.


#### `live_web.assets.numbers.filterTeilnehmer`
Filtert die Auswahlliste der Teilnehmer im Zuweisungsdialog nach Suchtext.


#### `live_web.assets.numbers.init`
Verdrahtet nach dem Laden alle Interaktionen (Tabs, Filter, Dialoge, Theme) per Event-Delegation.


---

## Modul: `live_web.assets.registration_qr` (frontend-controller)
**Datei:** `live_web/assets/registration_qr.js`  
**Zweck:** Erzeugt auf der Anmelde-Erfolgsseite den QR-Code des Bezahl-Codes - ohne Inline-JavaScript

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von live_app/index.php nach qrcode.min.js geladen, wenn die Anmeldung erfolgreich war. |
| **Eingaben (`@doc-input`)** | Element #qr mit dem Bezahl-Code im Attribut data-code. |
| **Ausgaben (`@doc-output`)** | Rendert den QR-Code in #qr oder zeigt einen Hinweistext, falls die Bibliothek fehlt. |
| **Seiteneffekte (`@doc-side-effects`)** | Ersetzt den Inhalt des #qr-Containers. |

---

## Modul: `live_web.assets.style` (style)
**Datei:** `live_web/assets/style.css`  
**Zweck:** Definiert das visuelle Grundlayout der oeffentlichen und internen Weboberflaeche.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das zentrale Stylesheet. |
| **Eingaben (`@doc-input`)** | HTML-Struktur, CSS-Variablen und Komponentenklassen. |
| **Ausgaben (`@doc-output`)** | Gestylte Layouts, Formulare, Karten und Tabellen. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst Darstellung, Responsivitaet und visuelle Priorisierung. |

### Logikabschnitte & Abläufe
#### Abschnitt `admin-shell-layout */`
- **Zweck:** Strukturiert den oberen Admin-Rahmen in klar getrennte Bereiche fuer Status, Suche und Navigation. */

#### Abschnitt `table-live-search */`
- **Zweck:** Gestaltet das Suchfeld der Listen mit Loeschknopf, Trefferzaehler, Leermeldung und Trefferhervorhebung. */

#### Abschnitt `participant-table-actions */`
- **Zweck:** Gestaltet die Sticky-Aktionsspalte der Teilnehmer-Tabelle passend zum restlichen Karten- und Tabellenstil. */

#### Abschnitt `participant-card-view */`
- **Zweck:** Stellt die Teilnehmerliste in der Mobilansicht als Kartenliste dar, damit die breite Tabelle nicht mehr seitlich scrollen muss. */

---

## Modul: `live_web.assets.theme-init` (frontend-controller)
**Datei:** `live_web/assets/theme-init.js`  
**Zweck:** Setzt das gespeicherte Farbschema (und die Akzentfarbe) vor dem ersten Rendern, damit die Seite nicht kurz im falschen Theme aufblitzt.

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird synchron im <head> jeder Seite per <script src=".../theme-init.js"> geladen. |
| **Eingaben (`@doc-input`)** | LocalStorage (admin_theme, admin_accent, event_live_theme), prefers-color-scheme, data-theme-scope am <html>-Element. |
| **Ausgaben (`@doc-output`)** | Setzt data-theme und optional --dlrg-rot am <html>-Element. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest LocalStorage und veraendert das Wurzelelement. |

### Funktionen
#### `live_web.assets.theme-init.readStorage`
Liest einen Wert defensiv aus dem LocalStorage (Datenschutzmodus-tolerant).


#### `live_web.assets.theme-init.prefersDark`
Ermittelt die System-Praeferenz fuer ein dunkles Farbschema.


---

## Modul: `live_web.assets.theme-toggle` (frontend-controller)
**Datei:** `live_web/assets/theme-toggle.js`  
**Zweck:** Verdrahtet den gemeinsamen Hell/Dunkel-Umschalter (#theme_toggle) klickbar, ohne Inline-JavaScript

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird am Ende von Seiten mit #theme_toggle per <script src=".../theme-toggle.js"> geladen. |
| **Eingaben (`@doc-input`)** | Das vorhandene data-theme am <html>-Element (aus theme-init.js) und der Button #theme_toggle. |
| **Ausgaben (`@doc-output`)** | Aktualisiert data-theme, aria-pressed und die Button-Beschriftung. |
| **Seiteneffekte (`@doc-side-effects`)** | Schreibt die Auswahl unter dem Schluessel admin_theme in den LocalStorage. |

### Funktionen
#### `live_web.assets.theme-toggle.applyTheme`
Setzt das Farbschema und aktualisiert Beschriftung/Zustand des Umschalters.


#### `live_web.assets.theme-toggle.init`
Setzt die Ausgangsbeschriftung und bindet den Klick-Handler des Umschalters.


---

## Modul: `live_web.assets.timeframes` (style)
**Datei:** `live_web/assets/timeframes.css`  
**Zweck:** Enthaelt die seitenspezifischen Styles der Zeitfensterverwaltung (Formular, Tabelle,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Browser laedt das Stylesheet aus live_app/timeframes.php (nach assets/style.css). |
| **Eingaben (`@doc-input`)** | HTML-Struktur der Zeitfensterseite und die CSS-Variablen aus style.css. |
| **Ausgaben (`@doc-output`)** | Gestyltes Layout der Zeitfensterverwaltung. |
| **Seiteneffekte (`@doc-side-effects`)** | Beeinflusst ausschliesslich die Darstellung dieser Seite. |

---

## Modul: `live_web.assets.timeframes` (frontend-controller)
**Datei:** `live_web/assets/timeframes.js`  
**Zweck:** Steuert die Zeitfenster-Tabelle (Textfilter, Spaltensichtbarkeit, Spaltenbreiten-Resize) ohne

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird am Ende von timeframes.php per <script src=".../timeframes.js"> geladen. |
| **Eingaben (`@doc-input`)** | Tabellenmarkup mit data-col-key/data-column-toggle/data-resize-col sowie die Felder |
| **Ausgaben (`@doc-output`)** | Blendet Zeilen/Spalten ein oder aus und aktualisiert den Sichtbarkeitszaehler. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest/schreibt die Spaltenkonfiguration im LocalStorage. |

### Funktionen
#### `live_web.assets.timeframes.getColumnWidth`
Ermittelt die aktuelle Breite einer Tabellenspalte in Pixeln.


#### `live_web.assets.timeframes.setColumnWidth`
Setzt die Breite einer Spalte unter Beachtung der Mindestbreite.


#### `live_web.assets.timeframes.persistColumnWidths`
Speichert die aktuellen Spaltenbreiten im LocalStorage.


#### `live_web.assets.timeframes.updateVisibleCount`
Aktualisiert den Zaehler sichtbarer Zeilen und den Leerzustand.


#### `live_web.assets.timeframes.applyFilter`
Filtert die Tabellenzeilen anhand des Suchfelds.


#### `live_web.assets.timeframes.applyColumnVisibility`
Blendet Spalten anhand der Umschalter ein/aus und speichert optional den Zustand.


---

## Modul: `tests.functional.01_auth_login_throttle` (test-suite)
**Datei:** `tests/functional/01_auth_login_throttle.php`  
**Zweck:** Funktionale Pruefung von Login, CSRF-Schutz am Login und Login-Throttling (Brute-Force).

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/01_auth_login_throttle.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonten (TH_USER_ADMIN/TH_PASS_ADMIN). |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Erzeugt fehlgeschlagene Login-Versuche fuer einen Wegwerf-Benutzer (Throttling-Zaehler). |

### Funktionen
#### `tests.functional.01.th_is_logged_in`
Erkennt den angemeldeten Zustand anhand der Admin-Seite.


---

## Modul: `tests.functional.02_participant_team` (test-suite)
**Datei:** `tests/functional/02_participant_team.php`  
**Zweck:** Funktionale Pruefung der Teilnehmer- und Teamverwaltung ueber die Admin-AJAX-Endpunkte:

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/02_participant_team.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonten (TH_USER_ORGA/TH_PASS_ORGA, TH_USER_VIEWER/TH_PASS_VIEWER), Test-DB. |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt einen Testteilnehmer und ein Testteam in der (geguardeten) Test-DB an und entfernt sie wieder. |

### Funktionen
#### `tests.functional.02.th02_json`
Wandelt den Body einer JSON-Antwort in ein Array um (leer bei ungueltigem JSON).

**Parameter:**
- `string $body Antwortbody der AJAX-Antwort.`

**Rückgabe:** `array Assoziatives Array oder leeres Array.`

#### `tests.functional.02.th02_ajax_get`
Ruft einen lesenden Admin-AJAX-Endpunkt auf und liefert HTTP- und JSON-Ergebnis.

**Parameter:**
- `string $base Basis-URL.`
- `string $cookies Cookie-Jar der Session.`
- `string $action Wert fuer ajax_action.`
- `array<string,mixed> $params Zusaetzliche Query-Parameter.`

**Rückgabe:** `array{http:array,json:array} HTTP-Ergebnis und dekodierter JSON-Body.`

#### `tests.functional.02.th02_ajax_post`
Ruft einen schreibenden Admin-AJAX-Endpunkt auf und liefert HTTP- und JSON-Ergebnis.

**Parameter:**
- `string $base Basis-URL.`
- `string $cookies Cookie-Jar der Session.`
- `string $action Wert fuer ajax_action.`
- `array<string,mixed> $fields Zusaetzliche Formularfelder.`
- `string|null $csrf CSRF-Token; null laesst das Feld bewusst weg (Negativtest).`

---

## Modul: `tests.functional.03_numbers_reserve_free` (test-suite)
**Datei:** `tests/functional/03_numbers_reserve_free.php`  
**Zweck:** Funktionale Pruefung der Startnummern-Verwaltung ueber numbers.php: Bereich reservieren,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/03_numbers_reserve_free.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonten (TH_USER_ADMIN/TH_PASS_ADMIN, TH_USER_VIEWER/TH_PASS_VIEWER), Test-DB. |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Reserviert und gibt Startnummern in einem Testbereich der (guarded) Test-DB frei. |

### Funktionen
#### `tests.functional.03.th03_reset_range`
Stellt einen Testbereich konsistent frei, damit Reservierungen reproduzierbar laufen.

**Parameter:**
- `PDO $pdo Datenbankverbindung.`
- `int $start Erste Nummer des Bereichs.`
- `int $end Letzte Nummer des Bereichs.`

> **Hinweis:** Direkter Testdaten-Reset nur gegen die gegardete Test-DB.

---

## Modul: `tests.functional.04_cashier_mark_paid` (test-suite)
**Datei:** `tests/functional/04_cashier_mark_paid.php`  
**Zweck:** Funktionale Pruefung des Kassenflusses ueber die Admin-AJAX-Endpunkte: Bezahltmarkierung mit

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/04_cashier_mark_paid.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonto (TH_USER_CASHIER/TH_PASS_CASHIER), Test-DB. |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt einen Testteilnehmer an, markiert ihn als bezahlt und entfernt ihn nebst Nummernbindung wieder. |

### Funktionen
#### `tests.functional.04.th04_json`
Wandelt den Body einer JSON-Antwort in ein Array um (leer bei ungueltigem JSON).

**Parameter:**
- `string $body Antwortbody der AJAX-Antwort.`

**Rückgabe:** `array Assoziatives Array oder leeres Array.`

#### `tests.functional.04.th04_ajax_post`
Ruft einen schreibenden Kassen-AJAX-Endpunkt auf und liefert HTTP- und JSON-Ergebnis.

**Parameter:**
- `string $base Basis-URL.`
- `string $cookies Cookie-Jar der Session.`
- `array<string,mixed> $fields Formularfelder inkl. ajax_action.`

**Rückgabe:** `array{http:array,json:array} HTTP-Ergebnis und dekodierter JSON-Body.`

---

## Modul: `tests.functional.05_registration_consent` (test-suite)
**Datei:** `tests/functional/05_registration_consent.php`  
**Zweck:** Funktionale Pruefung der oeffentlichen Registrierung auf index.php: Formularauslieferung,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/05_registration_consent.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, optionale Test-DB (TH_DB_*). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Sendet eine Testregistrierung (ohne echte Personendaten); schreibt nur bei akzeptierter |

---

## Modul: `tests.functional.06_export_csv_pdf` (test-suite)
**Datei:** `tests/functional/06_export_csv_pdf.php`  
**Zweck:** Funktionale Pruefung des Datenexports: CSV-Vorschau, CSV-Download-Header, UTF-8-BOM,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/06_export_csv_pdf.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonto mit Exportrecht (TH_USER_ORGA/TH_PASS_ORGA) sowie optional TH_DB_* |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt bei verfuegbarer Testdatenbank einen Teilnehmer-Fixture an und entfernt ihn wieder. |

### Funktionen
#### `tests.functional.06.th_export_csv_row`
Liest die erste Datenzeile eines CSV-Exports fuer gezielte Zellpruefungen.

**Parameter:**
- `string $body Roh-CSV-Body.`
- `int $index Zeilenindex der Datenzeile (0 = erste nach der Kopfzeile).`

**Rückgabe:** `array<int,string> Zellen der Zeile oder leeres Array.`

---

## Modul: `tests.functional.07_kiosk_json_live` (test-suite)
**Datei:** `tests/functional/07_kiosk_json_live.php`  
**Zweck:** Funktionale Pruefung des Live-JSON-Endpunkts und der Kiosk-Ansicht: gueltiges JSON,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/07_kiosk_json_live.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonto mit participants.read_full (TH_USER_ORGA/TH_PASS_ORGA). |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...json) inkl. Findings und Latenzmetriken. |
| **Seiteneffekte (`@doc-side-effects`)** | Ausschliesslich lesende HTTP-Aufrufe. |

---

## Modul: `tests.functional.08_timeframes` (test-suite)
**Datei:** `tests/functional/08_timeframes.php`  
**Zweck:** Funktionale Pruefung der Zeitfensterverwaltung: Anlegen (action=save), Umschalten

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/08_timeframes.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonto mit timeframes.manage (TH_USER_ORGA/TH_PASS_ORGA) und ein |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt ein Test-Zeitfenster an, schaltet es um und loescht es wieder. |

### Funktionen
#### `tests.functional.08.th_tf_list`
Verifiziert Zeitfenster-Aenderungen unabhaengig von der HTML-Ausgabe.

**Parameter:**
- `string $base Basis-URL.`
- `string $cookies Cookie-Jar der Session.`
- `bool $includeInactive true liefert auch inaktive Zeitfenster (active=0).`

**Rückgabe:** `array<int,array<string,mixed>> Zeitfenster-Zeilen oder leeres Array.`

#### `tests.functional.08.th_tf_find`
Findet die Test-Zeile in der JSON-Liste unabhaengig von der ID.


---

## Modul: `tests.functional.09_bridge_e2e` (test-suite)
**Datei:** `tests/functional/09_bridge_e2e.php`  
**Zweck:** Ende-zu-Ende-Pruefung der LaneCounter-Bruecke: Uebernahme bezahlter Teilnehmer in die

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/09_bridge_e2e.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL (Check Deck), TH_DB_* (Testdatenbank), TH_LC_URL/TH_LC_USER/TH_LC_PASS (LaneCounter), |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...json) inkl. Findings, Metriken und Resilience-Ampel. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt Testteilnehmer, schwimmer-/lc_bindung-Zeilen und bahn_ereignisse an und raeumt sie |

### Funktionen
#### `tests.functional.09.be_run_bridge`
Sendet den POST action=run mit frischem CSRF-Token und liefert Status und Meldung zurueck.

**Parameter:**
- `string $base Check-Deck-Basis-URL.`
- `string $cookies Admin-Cookie-Jar.`

**Rückgabe:** `array{ok:bool,status:int,body:string,message:string} ok=true bei HTTP 200; message enthaelt die`

#### `tests.functional.09.be_free_number`
Liefert eine Nummer, die weder in teilnehmer.startnummer noch in lc_bindung oder schwimmer belegt ist.

**Parameter:**
- `PDO $pdo Testdatenbank-Verbindung.`
- `int $base Untere Grenze des Testbands.`
- `int $span Zahl der zu pruefenden Nummern.`

**Rückgabe:** `int|null Freie Nummer oder null, wenn im Bereich keine frei ist.`

#### `tests.functional.09.be_teardown`
Entfernt bahn_ereignisse, lc_bindung-Zeile, den LaneCounter-Schwimmer und die Testteilnehmer.

**Parameter:**
- `void`

**Rückgabe:** `void`

---

## Modul: `tests.functional.10_lanecounter_php` (test-suite)
**Datei:** `tests/functional/10_lanecounter_php.php`  
**Zweck:** Funktionale Pruefung der LaneCounter-PHP-Variante rein lesend: erreichbare Login-Seite

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/functional/10_lanecounter_php.php |
| **Eingaben (`@doc-input`)** | TH_LC_URL (LaneCounter-PHP-Testinstanz) sowie optional TH_LC_PY_URL (Python-Legacy). |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...json) inkl. Findings und Resilience-Ampel. |
| **Seiteneffekte (`@doc-side-effects`)** | Ausschliesslich lesende HTTP-GET-Anfragen; keine schreibenden Zugriffe. |

---

## Modul: `tests.infra.i1_nginx_headers` (test-suite)
**Datei:** `tests/infra/i1_nginx_headers.php`  
**Zweck:** Prueft die HTTP-Header-Hygiene des Webservers (Nginx/Proxy) am oeffentlichen Einstieg:

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/infra/i1_nginx_headers.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL (Test-/Staging-Instanz). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel; |
| **Seiteneffekte (`@doc-side-effects`)** | Nur lesende HTTP-GET-Anfragen; keine Aenderungen am Zielsystem. |

---

## Modul: `tests.infra.i2_php_fpm` (test-suite)
**Datei:** `tests/infra/i2_php_fpm.php`  
**Zweck:** Prueft, ob sensitive Dateien/Verzeichnisse (.env, .git, composer.*, phpinfo, setup.sql,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/infra/i2_php_fpm.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL (Test-/Staging-Instanz). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel; |
| **Seiteneffekte (`@doc-side-effects`)** | Nur lesende HTTP-GET-Anfragen; keine Aenderungen am Zielsystem. |

---

## Modul: `tests.infra.i3_mariadb_limits` (test-suite)
**Datei:** `tests/infra/i3_mariadb_limits.php`  
**Zweck:** Prueft zentrale MariaDB-Servervariablen (max_connections, innodb_buffer_pool_size,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/infra/i3_mariadb_limits.php |
| **Eingaben (`@doc-input`)** | TH_DB_HOST/TH_DB_NAME/TH_DB_USER/TH_DB_PASS (Testdatenbank). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel; |
| **Seiteneffekte (`@doc-side-effects`)** | Nur lesende Abfragen (SHOW VARIABLES, information_schema); keine Aenderungen. |

---

## Modul: `tests.infra.i4_logrotate` (test-suite)
**Datei:** `tests/infra/i4_logrotate.php`  
**Zweck:** Prueft, dass Log- und Storage-Pfade (storage/, storage/logs/, login_attempts.json) nicht

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/infra/i4_logrotate.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL (Test-/Staging-Instanz). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel; |
| **Seiteneffekte (`@doc-side-effects`)** | Nur lesende HTTP-GET-Anfragen; keine Aenderungen am Zielsystem. |

---

## Modul: `tests.infra.i5_disk_budget` (test-suite)
**Datei:** `tests/infra/i5_disk_budget.php`  
**Zweck:** Ueberwacht das Speicher-Budget: freier/belegter Platz des lokalen Test-Verzeichnisses,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/infra/i5_disk_budget.php |
| **Eingaben (`@doc-input`)** | TH_TESTS_ROOT (lokaler Pfad) sowie optional TH_DB_* (Zieldatenbank); Deckelungen via TH_CFG. |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel; |
| **Seiteneffekte (`@doc-side-effects`)** | Nur lesende Messungen (Dateisystem, information_schema); keine Aenderungen. |

---

## Modul: `tests.infra.i6_lanecounter_infra` (test-suite)
**Datei:** `tests/infra/i6_lanecounter_infra.php`  
**Zweck:** Prueft die LaneCounter-Infrastruktur (PHP-Variante) rein lesend: Erreichbarkeit und

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/infra/i6_lanecounter_infra.php |
| **Eingaben (`@doc-input`)** | TH_LC_URL (LaneCounter-Testinstanz). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel; |
| **Seiteneffekte (`@doc-side-effects`)** | Nur lesende HTTP-GET-Anfragen; keine schreibenden Zugriffe auf LaneCounter. |

---

## Modul: `tests.lane_counter.01_action_load` (test-suite)
**Datei:** `tests/lane_counter/01_action_load.php`  
**Zweck:** Lasttest der LaneCounter-Aktionsroute: parallele Lese-Kommandos (GETB/GET) ueber curl_multi

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/lane_counter/01_action_load.php |
| **Eingaben (`@doc-input`)** | TH_LC_URL, TH_LC_USER, TH_LC_PASS, TH_LC_CONCURRENCY, TH_LC_REQUESTS, TH_LC_SESSION_POOL, |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP. |
| **Seiteneffekte (`@doc-side-effects`)** | Sendet viele POST /action (nur lesende Kommandos) an die LaneCounter-Instanz. |

---

## Modul: `tests.lane_counter.02_action_burst` (test-suite)
**Datei:** `tests/lane_counter/02_action_burst.php`  
**Zweck:** Atomicity-/Burst-Test der LaneCounter-Aktionsroute: parallele ADD-Kommandos auf denselben

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/lane_counter/02_action_burst.php |
| **Eingaben (`@doc-input`)** | TH_LC_URL, TH_LC_USER, TH_LC_PASS, TH_LC_BURST, TH_LC_NUMBER_BASE, |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt Test-Schwimmer und actions an; Test-Schwimmer werden im Teardown wieder entfernt. |

### Funktionen
#### `tests.lane_counter.02.lc_pick_free_number`
Stellt sicher, dass der Burst auf einem unbenutzten Schwimmer startet.


#### `tests.lane_counter.02.lc_precreate`
Erzeugt den Ausgangszustand (bahnanzahl) vor dem parallelen Burst.


#### `tests.lane_counter.02.lc_send_burst`
Fuehrt die parallelen Schreiboperationen aus und zaehlt Serverfehler sowie gueltige Antworten.


---

## Modul: `tests.lane_counter.03_event_day_simulation` (test-suite)
**Datei:** `tests/lane_counter/03_event_day_simulation.php`  
**Zweck:** Verhaltens- und Lastsimulation eines Veranstaltungstages: erzeugt N simultane

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/lane_counter/03_event_day_simulation.php |
| **Eingaben (`@doc-input`)** | tests/.env.test bzw. Umgebungsvariablen (TH_LC_URL, TH_LC_USER, TH_LC_PASS, |
| **Ausgaben (`@doc-output`)** | Harness-JSON (tests/_results/lane_counter_03_event_day_simulation.json) je Profil/Lauf; |
| **Seiteneffekte (`@doc-side-effects`)** | Legt Test-Schwimmer an, sendet viele POST /action (ADD) an die LaneCounter-Instanz |

### Funktionen
#### `tests.lane_counter.03.ed_load_profiles`
Liefert die Liste der zu simulierenden Parameterprofile.


#### `tests.lane_counter.03.ed_resolve`
Macht das Konfigurationsinterface robust: Profilwerte schlagen Env-Defaults, sonst Default.


#### `tests.lane_counter.03.ed_purge_range`
Stellt deterministische Startbedingungen her, indem Vorlauf-Reste der Testnummern entfernt werden.


#### `tests.lane_counter.03.ed_snapshot`
Effiziente Gegenprobe des gespeicherten Zustands ohne eine Anfrage je Schwimmer.


#### `tests.lane_counter.03.ed_tally`
Zaehlt Latenzen, Fehler, gueltige JSON-Antworten und akzeptierte Bahnen je Schwimmer.


---

## Modul: `tests.lane_counter.04_resilience_outage` (test-suite)
**Datei:** `tests/lane_counter/04_resilience_outage.php`  
**Zweck:** Resilienz-/Offline-Test der LaneCounter-Aktionsroute: simuliert den Verbindungsausfall

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/lane_counter/04_resilience_outage.php |
| **Eingaben (`@doc-input`)** | TH_LC_URL, TH_LC_USER, TH_LC_PASS, TH_LC_NUMBER_BASE, TH_LC_RESILIENCE_FLUSH, |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt Test-Schwimmer und actions an; Test-Schwimmer werden im Teardown wieder entfernt. |

### Funktionen
#### `tests.lane_counter.04.ro_pick_free_number`
Stellt sicher, dass die Simulation auf einem unbenutzten Schwimmer startet.


#### `tests.lane_counter.04.ro_bahnanzahl`
Gegenprobe der serverseitig gespeicherten Bahnanzahl fuer die Szenario-Vergleiche.


#### `tests.lane_counter.04.ro_server_error`
Zaehlt Verbindungsabbrueche und 5xx-Antworten als Serverfehler.


---

## Modul: `tests.lib.db` (test-library)
**Datei:** `tests/lib/db.php`  
**Zweck:** Testdatenbank-Zugriff und Fixture-Helfer: stellt eine PDO-Verbindung zur Test-DB her,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von lib/harness.php eingebunden. |
| **Eingaben (`@doc-input`)** | Test-DB-Zugangsdaten (TH_DB_* bzw. DB_*) aus Umgebung/tests/.env.test. |
| **Ausgaben (`@doc-output`)** | PDO-Verbindung sowie Fixture-IDs. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest und schreibt ausschliesslich in der (guarded) Testdatenbank. |

### Funktionen
#### `tests.lib.db.th_db`
Liefert eine wiederverwendete PDO-Verbindung zur Testdatenbank oder null.


#### `tests.lib.db.th_db_required`
Stellt sicher, dass DB-gestuetzte Tests eine Verbindung haben.


#### `tests.lib.db.th_db_scalar`
Kurzabfrage fuer Zaehlwerte/Einzelwerte.


#### `tests.lib.db.th_db_rows`
Tabellarische Auswertung fuer Verifikationen.


#### `tests.lib.db.th_fixture_code`
Erzeugt eindeutige, regelkonforme Codes fuer Testteilnehmer.


#### `tests.lib.db.th_fixture_participant`
Erzeugt einen deterministischen Teilnehmer fuer Funktions-, Last- und Sicherheitstests.


#### `tests.lib.db.th_fixture_free_number`
Liefert eine freie Nummer fuer Startnummern-Race-Tests.


#### `tests.lib.db.th_fixture_remove_participant`
Rollback einzelner Testdaten nach dem Lauf.


---

## Modul: `tests.lib.harness` (test-library)
**Datei:** `tests/lib/harness.php`  
**Zweck:** Zentrale Testbibliothek der Test- und Pruefsuite: laedt die Testkonfiguration, setzt die

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von jeder Suite ueber require_once lib/harness.php eingebunden; th_boot() aktiviert die Suite. |
| **Eingaben (`@doc-input`)** | Umgebungsvariablen bzw. tests/.env.test (Ziel-URLs, Testdatenbank, Testbenutzer, Deckelungen). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnisdatei (TH_RESULT_FILE) sowie Konsolen-Zusammenfassung; Exit-Code 0=OK, 1=FAIL, |
| **Seiteneffekte (`@doc-side-effects`)** | Legt Ergebnisverzeichnisse an, schreibt Ergebnisdateien, oeffnet HTTP-/DB-Verbindungen. |

### Funktionen
#### `tests.lib.harness.th_cfg`
Liefert einen Testkonfigurationswert mit klarer Prioritaet und sicheren Defaults.


#### `tests.lib.harness.th_boot`
Initialisiert eine Suite inkl. Umgebungs-Guard und Ergebnisausgabe.


#### `tests.lib.harness.th_guard_environment`
Bricht ab, wenn weder Ziel-URL noch Testdatenbank einen Test-/Staging-Hinweis tragen.


> **Hinweis:** Ausnahme nur mit TH_ALLOW_PRODUCTION=1. Ausgabe auf STDERR, Exit 2.

#### `tests.lib.harness.th_host_looks_like_test`
Erkennt Test-/Staging-Hinweise in Host- oder Datenbanknamen.


#### `tests.lib.harness.th_base_url`
Normalisiert die Check-Deck-Basis-URL (ohne Slash am Ende).


#### `tests.lib.harness.th_preflight`
Stellt per HTTP-Abruf fest, ob ein Zielsystem erreichbar ist.


#### `tests.lib.harness.th_require_target`
Prueft Erreichbarkeit und beendet die Suite als SKIP, wenn das Ziel fehlt.


#### `tests.lib.harness.th_check`
Prueft eine Bedingung und protokolliert sie mit Name und Detail.


#### `tests.lib.harness.th_skip`
Haelt fest, dass ein Test mangels Voraussetzung nicht ausgefuehrt wurde.


#### `tests.lib.harness.th_metric`
Sammelt eine quantitative Messgroesse fuer den Bericht.


#### `tests.lib.harness.th_finding`
Dokumentiert eine Erkenntnis mit Schweregrad, ID und Empfehlung.


#### `tests.lib.harness.th_note`
Haelt eine Beobachtung ohne Testcharakter fest.


#### `tests.lib.harness.th_resilience`
Bewertet die Resilienz der Suite auf einer 0-4-Skala (rot/gelb/gruen).


#### `tests.lib.harness.th_bail_setup`
Beendet die Suite mit SETUP-Exit-Code bei fehlender Konfiguration.


#### `tests.lib.harness.th_finish`
Serialisiert Zustand, druckt die Zusammenfassung und setzt $GLOBALS['th_exit_code'].


> **Hinweis:** Idempotent: Mehrfachaufrufe schreiben die Ergebnisdatei nur einmal. Suiten beenden sich mit

#### `tests.lib.harness.th_slug`
Normalisiert Suite-Namen fuer Dateinamen.


#### `tests.lib.harness.th_exit_code`
Liefert den von th_finish gesetzten Exit-Code.


---

## Modul: `tests.lib.http` (test-library)
**Datei:** `tests/lib/http.php`  
**Zweck:** HTTP-Client der Testsuite auf Basis von cURL, der Einzelanfragen und parallele Anfragen

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von lib/harness.php eingebunden. |
| **Eingaben (`@doc-input`)** | HTTP-Methode, URL und Optionen (Formular-/JSON-Body, Header, Cookies, Timeout, Redirect). |
| **Ausgaben (`@doc-output`)** | Ergebnisarray je Anfrage: Status, Header, Body, Dauer, Fehler und End-URL. |
| **Seiteneffekte (`@doc-side-effects`)** | Fuehrt Netzwerkanfragen aus; keine Datenbankaenderungen. |

### Funktionen
#### `tests.lib.http.th_http`
Sendet eine HTTP-Anfrage und liefert Status, Header, Body, Dauer und Fehler zurueck.


#### `tests.lib.http.th_http_multi`
Last-/Stressbaustein: schickt eine Liste von Anfragen parallel und misst jede einzeln.


> **Hinweis:** Die Nebenlaeufigkeit wird bewusst begrenzt, damit der Zielhost erreichbar bleibt.

#### `tests.lib.http.th_collect_curl_result`
Vereinheitlicht Status/Header/Body/Fehler/Dauer je Anfrage.


#### `tests.lib.http.th_curl_prepare`
Zentrale cURL-Konfiguration fuer Einzel- und Parallelanfragen.


#### `tests.lib.http.th_session`
Legt eine temporaere Cookie-Datei fuer eine logische Test-Session an.


#### `tests.lib.http.th_fetch_csrf`
Holt ein CSRF-Token aus einer HTML-Seite (hidden input) fuer authentifizierte POSTs.


#### `tests.lib.http.th_login`
Fuehrt den Login gegen Check Deck (admin.php) aus und liefert die Cookie-Session.


> **Hinweis:** Nur fuer Testumgebungen. Nutzt das Feld csrf_token der Login-Seite.

---

## Modul: `tests.lib.lanecounter` (test-library)
**Datei:** `tests/lib/lanecounter.php`  
**Zweck:** Helfer der LaneCounter-Testsuite: Login an der PHP-Variante, Absetzen von Aktions-Kommandos

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von tests/lane_counter/*.php nach lib/harness.php eingebunden. |
| **Eingaben (`@doc-input`)** | TH_LC_URL, TH_LC_USER, TH_LC_PASS sowie die Lastparameter der LaneCounter-Suiten. |
| **Ausgaben (`@doc-output`)** | Rueckgabewerte je Helferfunktion (Sessions, HTTP-Ergebnisse, Schwimmerdatensaetze, Strings). |
| **Seiteneffekte (`@doc-side-effects`)** | Fuehrt HTTP-Anfragen an die LaneCounter-Instanz aus (POST /login, POST /action, POST /admin). |

### Funktionen
#### `tests.lib.lanecounter.lc_url`
Liefert die konfigurierte LaneCounter-Basis-URL aus TH_LC_URL.


#### `tests.lib.lanecounter.lc_ts`
Liefert einen Zeitstempel; dient zugleich als Idempotenzschluessel der LaneCounter-App.


#### `tests.lib.lanecounter.lc_login`
Fuehrt den Formular-Login aus und liefert die Cookie-Session fuer Folgeanfragen.


> **Hinweis:** Erfolg wird am Fehlen des Passwortfelds in der Antwort erkannt (die Login-Seite enthaelt es sonst).

#### `tests.lib.lanecounter.lc_action`
Sendet die Kommandos (z.B. ADD/GETB/GET/VIEW) als JSON-Body an die Aktionsroute.


#### `tests.lib.lanecounter.lc_get_swimmer`
Gegenprobe: liefert den Schwimmerdatensatz (inkl. bahnanzahl) ueber die Aktionsroute.


#### `tests.lib.lanecounter.lc_delete_swimmer`
Teardown: raeumt angelegte Test-Schwimmer wieder auf.


#### `tests.lib.lanecounter.lc_admin`
Zentrale Huelle fuer Admin-Kommandos (import_schwimmer, delete_swimmer, get_checkAnzahlTable).


#### `tests.lib.lanecounter.lc_seed_swimmers`
Stellt sicher, dass alle fuer die Simulation benoetigten Schwimmer vor dem Testlauf


#### `tests.lib.lanecounter.lc_spawn_counters`
Bildet die simultanen Bahnenzaehler als eigenstaendige Sessions ab, damit das


#### `tests.lib.lanecounter.lc_click_add`
Simuliert den Live-Klick eines Bahnenzaehlers, der eine Bahn hinzufuegt.


#### `tests.lib.lanecounter.lc_get_swimmers`
Prueft die serverseitig gespeicherte bahnanzahl mehrerer Testschwimmer.


#### `tests.lib.lanecounter.lc_get_lane`
Gegenprobe der bahnbezogenen Anzeige des Bahnenzaehlers.


#### `tests.lib.lanecounter.lc_delete_swimmers`
Stellt die Wiederholbarkeit her: raeumt angelegte Testschwimmer wieder auf.


#### `tests.lib.lanecounter.lc_check_bahnanzahlen`
Gegenprobe: vergleicht actions-Summe und schwimmer.bahnanzahl je Schwimmer.


#### `tests.lib.lanecounter.lc_host_abort`
Verhindert, dass ein Lastlauf den Host ueberlastet.


---

## Modul: `tests.lib.metrics` (test-library)
**Datei:** `tests/lib/metrics.php`  
**Zweck:** Messwerkzeuge der Testsuite: Perzentile (p50/p95/p99), Systemauslastung (RAM, Load, CPU),

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | Wird von lib/harness.php eingebunden. |
| **Eingaben (`@doc-input`)** | Wertefelder (Laufzeiten) bzw. Systempfade. |
| **Ausgaben (`@doc-output`)** | Kennzahlen als skalare Werte. |
| **Seiteneffekte (`@doc-side-effects`)** | Liest /proc und das Dateisystem; keine Schreibzugriffe. |

### Funktionen
#### `tests.lib.metrics.th_percentiles`
Ermittelt p50/p90/p95/p99, Min/Max/Mittel und Anzahl aus Laufzeiten.


#### `tests.lib.metrics.th_ram_percent`
Liest die Speicherauslastung fuer die 1-GB-Budgetpruefung.


#### `tests.lib.metrics.th_ram_total_mb`
Liefert den Gesamtspeicher fuer Budgetbetrachtungen.


#### `tests.lib.metrics.th_load1`
Liest die Systemlast fuer Belastungsgrenzen.


#### `tests.lib.metrics.th_disk_free_mb`
Ueberwacht das 10-GB-Budget und das FS-Wachstum.


#### `tests.lib.metrics.th_disk_used_percent`
Abort-Kriterium fuer Stresslaeufe (FS-Fuellung).


#### `tests.lib.metrics.th_cpu_percent`
Beobachtet die CPU unter Last (Linux).


#### `tests.lib.metrics.th_throughput`
Verdichtet Anfragezahl, Dauer und Fehler zu RPS und Fehlerquote.


---

## Modul: `tests.load.l1_read_mix` (test-suite)
**Datei:** `tests/load/l1_read_mix.php`  
**Zweck:** Lasttest fuer den Lese-Mix der oeffentlichen Seiten (index.php, impressum.php): parallele

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/load/l1_read_mix.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, TH_LOAD_CONCURRENCY, TH_LOAD_REQUESTS, TH_LOAD_P95_MS, TH_LOAD_MAX_ERROR_PERCENT. |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP. |
| **Seiteneffekte (`@doc-side-effects`)** | Fuehrt zahlreiche oeffentliche HTTP-GETs aus; keine Datenbankaenderungen. |

---

## Modul: `tests.load.l2_login_flow` (test-suite)
**Datei:** `tests/load/l2_login_flow.php`  
**Zweck:** Lasttest fuer wiederholte Login-/Logout-Zyklen mit einem gueltigen Testkonto; misst die

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/load/l2_login_flow.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, TH_USER_VIEWER/TH_PASS_VIEWER, TH_LOAD_LOGIN_CYCLES, TH_LOAD_LOGIN_P95_MS. |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP. |
| **Seiteneffekte (`@doc-side-effects`)** | Erzeugt und beendet HTTP-Sessions (Cookie-Jars) gegen das Zielsystem. |

---

## Modul: `tests.load.l3_json_live` (test-suite)
**Datei:** `tests/load/l3_json_live.php`  
**Zweck:** Lasttest fuer das angemeldete Polling von dashboard/json_live.php?format=json mit begrenzter

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/load/l3_json_live.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, TH_USER_VIEWER/TH_PASS_VIEWER, TH_LOAD_CONCURRENCY, TH_LOAD_REQUESTS, |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP. |
| **Seiteneffekte (`@doc-side-effects`)** | Meldet Test-Sessions an und fragt die JSON-Route mehrfach ab. |

---

## Modul: `tests.reset_test_data` (test-tool)
**Datei:** `tests/reset_test_data.php`  
**Zweck:** Reset-/Teardown-Werkzeug der Testsuite: leert die Testdatenbank kontrolliert, spielt

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/reset_test_data.php --mode=truncate|seed|verify |
| **Eingaben (`@doc-input`)** | tests/.env.test bzw. Umgebungsvariablen; Guardrail erlaubt nur Test-/Staging-DBs. |
| **Ausgaben (`@doc-output`)** | Konsolenbericht; Exit 0 = OK, 2 = Setup/Guard-Fehler. |
| **Seiteneffekte (`@doc-side-effects`)** | Loescht und erzeugt Daten ausschliesslich in der (guarded) Testdatenbank. |

### Funktionen
#### `tests.reset_test_data.th_reset_mode`
Ermittelt den gewuenschten Modus (Default: verify).


#### `tests.reset_test_data.th_truncate_tables`
Entfernt alle Zeilen der genannten Tabellen rollback-sicher (FK-Checks aus).


#### `tests.reset_test_data.th_verify`
Prueft Kernzahlen und Referenzintegritaet der Testdatenbank.


---

## Modul: `tests.run-all` (test-runner)
**Datei:** `tests/run-all.php`  
**Zweck:** Orchestriert alle Test-Suiten (functional, load, stress, security, infra), fuehrt sie

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/run-all.php [--category=security] [--only=sec1] [--list] [--help] [--strict] |
| **Eingaben (`@doc-input`)** | tests/.env.test bzw. Umgebungsvariablen (siehe tests/.env.test.example). |
| **Ausgaben (`@doc-output`)** | Konsolen-Zusammenfassung und tests/_results/aggregate.json. |
| **Seiteneffekte (`@doc-side-effects`)** | Startet Kindprozesse (php), schreibt Ergebnisdateien. |

### Funktionen
#### `tests.run-all.th_discover_suites`
Findet alle ausfuehrbaren Suiten unter tests/<kategorie>/*.php.


#### `tests.run-all.th_run_suite`
Startet eine Suite, misst die Dauer und liefert Exit-Code samt Ergebnis-JSON.


#### `tests.run-all.th_print_help`
Beschreibt die Aufrufvarianten des Runners.


#### `tests.run-all.th_parse_args`
Wandelt --key=value-Argumente in ein Optionsarray.


---

## Modul: `tests.security.sec1_headers_csp` (test-suite)
**Datei:** `tests/security/sec1_headers_csp.php`  
**Zweck:** Prueft die HTTP-Sicherheits-Header (X-Frame-Options/CSP frame-ancestors, nosniff, CSP) auf

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/security/sec1_headers_csp.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonten fuer die no-store-Gegenprobe (TH_USER_VIEWER/TH_USER_ADMIN). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/security_sec1_headers_csp.json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Fuehrt nur lesende HTTP-Anfragen aus; keine Datenbankaenderungen. |

### Funktionen
#### `tests.security.sec1.header`
Robustes Auslesen eines Header-Werts.


#### `tests.security.sec1.logged_in`
Unterscheidet Login-Formular von authentifizierter Ansicht.


---

## Modul: `tests.security.sec2_csrf_methods` (test-suite)
**Datei:** `tests/security/sec2_csrf_methods.php`  
**Zweck:** Prueft CSRF-Schutz und HTTP-Methodenbeschraenkung schreibender Endpunkte (update_participant,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/security/sec2_csrf_methods.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Admin-Testkonto (TH_USER_ADMIN/TH_PASS_ADMIN). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/security_sec2_csrf_methods.json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Sendet absichtlich ungueltige Schreibversuche; erwartet werden Abwehrantworten ohne |

### Funktionen
#### `tests.security.sec2.logged_in`
Unterscheidet Login-Formular von authentifizierter Ansicht.


#### `tests.security.sec2.blocked`
Blockiert = Abwehrstatus ODER Erfolgsmarker fehlt im Body.


---

## Modul: `tests.security.sec3_authz_roles` (test-suite)
**Datei:** `tests/security/sec3_authz_roles.php`  
**Zweck:** Prueft die rollenbasierte Autorisierung ("Deny by Default") fuer Admin-AJAX, Startnummern-,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/security/sec3_authz_roles.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonten TH_USER_VIEWER/CASHIER/ORGA (jeweils mit TH_PASS_*), optional Test-DB. |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/security_sec3_authz_roles.json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt bei vorhandener Test-DB einen Fixture-Teilnehmer an und entfernt ihn wieder. |

### Funktionen
#### `tests.security.sec3.logged_in`
Unterscheidet Login-Formular von authentifizierter Ansicht.


#### `tests.security.sec3.login_role`
Robuster Rollen-Login fuer Autorisierungstests.


---

## Modul: `tests.security.sec4_sqli_input` (test-suite)
**Datei:** `tests/security/sec4_sqli_input.php`  
**Zweck:** Prueft auf SQL-Injection-Resistenz: Injection-Payloads an participant_search, search,

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/security/sec4_sqli_input.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Admin-Testkonto (TH_USER_ADMIN/TH_PASS_ADMIN), optional Test-DB. |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/security_sec4_sqli_input.json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Fuehrt bewusst fehlschlagende Login-Versuche und ungueltige Schreibversuche aus. |

### Funktionen
#### `tests.security.sec4.has_sql_leak`
Sucht typische SQL-/Stacktrace-Fragmente in der Antwort.


#### `tests.security.sec4.logged_in`
Unterscheidet Login-Formular von authentifizierter Ansicht.


---

## Modul: `tests.security.sec5_xss_output` (test-suite)
**Datei:** `tests/security/sec5_xss_output.php`  
**Zweck:** Prueft Reflected-/Stored-XSS-Schutz: Ein Teilnehmer mit HTML/JS im Nachnamen darf in

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/security/sec5_xss_output.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Admin-Testkonto, Test-DB (fuer das Fixture). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/security_sec5_xss_output.json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt einen Fixture-Teilnehmer an und entfernt ihn wieder. |

### Funktionen
#### `tests.security.sec5.logged_in`
Unterscheidet Login-Formular von authentifizierter Ansicht.


---

## Modul: `tests.security.sec6_session` (test-suite)
**Datei:** `tests/security/sec6_session.php`  
**Zweck:** Prueft die Session-Haertung: Session-Cookie mit HttpOnly und SameSite (sowie Secure bei HTTPS),

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/security/sec6_session.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Admin-Testkonto (TH_USER_ADMIN/TH_PASS_ADMIN). |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/security_sec6_session.json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Fuehrt Login und Logout auf einer Wegwerf-Session aus. |

### Funktionen
#### `tests.security.sec6.session_cookie`
Extrahiert das Session-Cookie (http.php liefert lowercase-Header-Schluessel).


---

## Modul: `tests.security.sec7_payload_limits` (test-suite)
**Datei:** `tests/security/sec7_payload_limits.php`  
**Zweck:** Prueft den Payload-/Groessen-Schutz: uebergrosse POST-Bodies (>262144 Byte) muessen mit 413

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/security/sec7_payload_limits.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL. |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/security_sec7_payload_limits.json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Sendet absichtlich grosse, aber wirkungslose Anfragen. |

---

## Modul: `tests.security.sec8_datenschutz_dsgvo` (test-suite)
**Datei:** `tests/security/sec8_datenschutz_dsgvo.php`  
**Zweck:** Prueft Datensparsamkeit und DSGVO-relevante Zugriffsschranken: json_live.php darf Volllisten

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/security/sec8_datenschutz_dsgvo.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, Testkonto TH_USER_VIEWER/TH_PASS_VIEWER. |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/security_sec8_datenschutz_dsgvo.json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Fuehrt nur lesende HTTP-Anfragen aus; keine Datenbankaenderungen. |

### Funktionen
#### `tests.security.sec8.header`
Robustes Auslesen eines Header-Werts.


#### `tests.security.sec8.full_filled`
Erkennt nicht-leere Volllisten (Datensparsamkeitsverstoss).


#### `tests.security.sec8.logged_in`
Unterscheidet Login-Formular von authentifizierter Ansicht.


---

## Modul: `tests.security.sec9_tls_cookies` (test-suite)
**Datei:** `tests/security/sec9_tls_cookies.php`  
**Zweck:** Prueft Transport- und Server-Header: HSTS ueber HTTPS, kein Versionsleck ueber X-Powered-By

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/security/sec9_tls_cookies.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL. |
| **Ausgaben (`@doc-output`)** | JSON-Ergebnis (tests/_results/security_sec9_tls_cookies.json) inkl. Findings. |
| **Seiteneffekte (`@doc-side-effects`)** | Fuehrt nur lesende HTTP-Anfragen aus; keine Datenbankaenderungen. |

### Funktionen
#### `tests.security.sec9.header`
Robustes Auslesen eines Header-Werts.


---

## Modul: `tests.stress.s1_ramp_concurrency` (test-suite)
**Datei:** `tests/stress/s1_ramp_concurrency.php`  
**Zweck:** Ramp-Test: erhoeht die Nebenlaeufigkeit stufenweise und sucht den Punkt, ab dem Fehlerrate

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/stress/s1_ramp_concurrency.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, TH_STRESS_MAX_CONCURRENCY, TH_STRESS_MAX_SECONDS, TH_STRESS_REQUESTS_PER_LEVEL, |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP. |
| **Seiteneffekte (`@doc-side-effects`)** | Belastet das oeffentliche index.php mit steigender Nebenlaeufigkeit. |

### Funktionen
#### `tests.stress.s1.th_stress_host_abort`
Verhindert, dass der Stresslauf den Host ueberlastet.


---

## Modul: `tests.stress.s2_burst_numbers` (test-suite)
**Datei:** `tests/stress/s2_burst_numbers.php`  
**Zweck:** Burst-/Atomicity-Test: mehrere parallele schreibende Startnummern-Operationen auf

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/stress/s2_burst_numbers.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, TH_DB_*, TH_USER_ADMIN/TH_PASS_ADMIN, TH_STRESS_NUMBER_BURST, |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP. |
| **Seiteneffekte (`@doc-side-effects`)** | Legt Teilnehmer-Fixtures an, schreibt Startnummern und raeumt im Teardown auf. |

---

## Modul: `tests.stress.s3_soak` (test-suite)
**Datei:** `tests/stress/s3_soak.php`  
**Zweck:** Dauerlauf (Soak): pollt ueber ca. TH_SOAK_SECONDS die Live-JSON-Route, protokolliert die

| Eigenschaft | Beschreibung |
| :--- | :--- |
| **Einstieg (`@doc-entry`)** | CLI: php tests/stress/s3_soak.php |
| **Eingaben (`@doc-input`)** | TH_BASE_URL, TH_USER_VIEWER/TH_PASS_VIEWER, TH_SOAK_SECONDS, TH_STRESS_SOAK_INTERVAL_MS, |
| **Ausgaben (`@doc-output`)** | PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP. |
| **Seiteneffekte (`@doc-side-effects`)** | Fragt die JSON-Route wiederholt mit einer angemeldeten Session ab. |

---
