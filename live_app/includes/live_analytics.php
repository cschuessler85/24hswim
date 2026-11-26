<?php
/**
 * @doc-file
 * @doc-id live_app.includes.live_analytics
 * @doc-kind shared-library
 * @doc-purpose Liest die Live-Daten aus den LaneCounter-Tabellen und berechnet Kennzahlen fuer Dashboard und Kiosk.
 * @doc-entry Wird von includes/functions.php per require_once eingebunden.
 * @doc-input LaneCounter-Verbindung (PDO), Rohpayload und Cachedateien.
 * @doc-output Normalisierte Uebersichtsmodelle mit Bahnen-, Zeitfenster- und Highlight-Kennzahlen.
 * @doc-side-effects Liest die gemeinsame Datenbank und schreibt/liest den Dateicache storage/.live_overview.cache.json.
 * @doc-note ARCH-01: Aus der frueheren Monolithdatei includes/functions.php ausgelagertes Themenmodul;
 *           functions.php bindet es per require_once ein (abwaertskompatibel).
 */
declare(strict_types=1);

// @doc-section json-live-data
// @doc-purpose Liest die Live-Schwimmdaten aus den LaneCounter-Tabellen der gemeinsamen MySQL-Datenbank und
//             bereitet daraus Kennzahlen fuer Dashboard- und Kioskansichten auf.
/**
 * @doc-function live_app.includes.live_analytics.live_decode_parameter
 * @doc-purpose Normalisiert den Parameterwert einer Action zu einer Werteliste.
 * @doc-param mixed $rawValue Rohwert (Array, JSON-String oder CSV-String).
 * @doc-return array Liste der dekodierten Parameterwerte.
 *
 * @param mixed $rawValue Rohwert (Array, JSON-String oder CSV-String).
 * @return array Liste der dekodierten Parameterwerte.
 */
function live_decode_parameter($rawValue): array
{
    if (is_array($rawValue)) {
        return array_values($rawValue);
    }

    if (!is_string($rawValue) || trim($rawValue) === '') {
        return [];
    }

    $decoded = json_decode($rawValue, true);
    if (is_array($decoded)) {
        return array_values($decoded);
    }

    $parts = array_map('trim', explode(',', trim($rawValue, "[]() \t\r\n")));
    $values = [];
    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }
        $values[] = is_numeric($part) ? (int)$part : $part;
    }

    return $values;
}

/**
 * @doc-function live_app.includes.live_analytics.live_mysql_read_action_stats
 * @doc-purpose Ermittelt die leichtgewichtigen Action-Kennzahlen (5m/15m-Takt, letzter ADD, Gesamtzahl) per SQL-Aggregat.
 * @doc-param PDO $lcPdo LaneCounter-Verbindung zur gemeinsamen Datenbank.
 * @doc-return array{recent_5m:int,recent_15m:int,last_add_at:int|null,total:int} Aggregatwerte ohne Rohdatentransfer.
 * @doc-note ARCH-02: Ersetzt den frueheren Full-Table-Scan in live_mysql_read_payload(). Es werden nur noch
 *           aggregierte Kennzahlen gelesen; die Top-Listen stammen direkt aus der bereits aggregierten
 *           Tabelle schwimmer. Die Zeitgrenzen werden als ISO-8601-UTC-String formatiert, weil LaneCounter
 *           actions.zeitstempel ueber new Date().toISOString() (z. B. 2026-11-25T21:15:00Z) schreibt und
 *           diese Schreibweise lexikografisch sortierbar ist.
 *
 * @param PDO $lcPdo LaneCounter-Verbindung zur gemeinsamen Datenbank.
 * @return array{recent_5m:int,recent_15m:int,last_add_at:int|null,total:int}
 */
function live_mysql_read_action_stats(PDO $lcPdo): array
{
    $stats = [
        'recent_5m' => 0,
        'recent_15m' => 0,
        'last_add_at' => null,
        'total' => 0,
    ];

    try {
        $cut5 = gmdate('Y-m-d\TH:i:s\Z', time() - 300);
        $cut15 = gmdate('Y-m-d\TH:i:s\Z', time() - 900);
        $stmt = $lcPdo->prepare(
            "SELECT
                COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN zeitstempel >= ? THEN 1 ELSE 0 END), 0) AS recent_5m,
                COALESCE(SUM(CASE WHEN zeitstempel >= ? THEN 1 ELSE 0 END), 0) AS recent_15m,
                MAX(zeitstempel) AS last_add_at
             FROM actions
             WHERE kommando = 'ADD'"
        );
        $stmt->execute([$cut5, $cut15]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $stats['total'] = (int)($row['total'] ?? 0);
        $stats['recent_5m'] = (int)($row['recent_5m'] ?? 0);
        $stats['recent_15m'] = (int)($row['recent_15m'] ?? 0);
        $rawLast = $row['last_add_at'] ?? null;
        if (is_string($rawLast) && trim($rawLast) !== '') {
            $parsed = strtotime($rawLast);
            $stats['last_add_at'] = $parsed !== false ? $parsed : null;
        }
    } catch (Throwable $e) {
        // @doc-note Fehler duerfen den Live-Betrieb nicht stoppen: Kennzahlen bleiben dann bei 0/null.
        if (function_exists('app_log_error')) {
            app_log_error('Live-Action-Statistik fehlgeschlagen: ' . $e->getMessage());
        }
    }

    return $stats;
}

/**
 * @doc-function live_app.includes.live_analytics.live_mysql_read_payload
 * @doc-purpose Liest die aggregierten Schwimmerdaten aus der gemeinsamen MySQL-Datenbank und ergaenzt leichtgewichtige Action-Kennzahlen.
 * @doc-param PDO $lcPdo LaneCounter-Verbindung zur gemeinsamen Datenbank.
 * @doc-return array Payload mit 'alleSchwimmer', 'actions', 'statMessages' und 'action_stats'.
 * @doc-note ARCH-02: Die fruehere Vollabfrage von actions (Full-Table-Scan bei jedem 15s-Poll) entfaellt.
 *           topListen basieren auf der bereits aggregierten Tabelle schwimmer; 'actions' bleibt als leere
 *           Liste erhalten, damit json_live_apply_action_stats() weiterhin abwaertskompatibel arbeitet.
 *
 * @param PDO $lcPdo LaneCounter-Verbindung zur gemeinsamen Datenbank.
 * @return array Payload mit 'alleSchwimmer', 'actions', 'statMessages' und 'action_stats'.
 */
function live_mysql_read_payload(PDO $lcPdo): array
{
    $swimmers = $lcPdo
        ->query('SELECT nummer, vorname, nachname, istKind, gruppe, bahnanzahl, strecke, auf_bahn, aktiv FROM schwimmer ORDER BY nummer ASC')
        ->fetchAll() ?: [];

    return [
        'alleSchwimmer' => array_values(array_filter($swimmers, 'is_array')),
        'actions' => [],
        'statMessages' => [],
        'action_stats' => live_mysql_read_action_stats($lcPdo),
    ];
}

/**
 * @doc-function live_app.includes.live_analytics.json_live_normalize_name
 * @doc-purpose Bildet einen anzeigbaren Namen aus Vor-, Nachname oder Nummer.
 * @doc-param array $row Rohe Schwimmerdaten.
 * @doc-return string Anzeigename oder Fallback wie 'Schwimmer <Nummer>' bzw. 'Unbekannt'.
 *
 * @param array $row Rohe Schwimmerdaten.
 * @return string Anzeigename oder Fallback wie 'Schwimmer <Nummer>' bzw. 'Unbekannt'.
 */
function json_live_normalize_name(array $row): string
{
    $first = trim((string)($row['vorname'] ?? ''));
    $last = trim((string)($row['nachname'] ?? ''));
    $full = trim($first . ' ' . $last);
    if ($full !== '' && $full !== '-') {
        return $full;
    }

    $nummer = isset($row['nummer']) ? (string)$row['nummer'] : '';
    return $nummer !== '' ? ('Schwimmer ' . $nummer) : 'Unbekannt';
}

/**
 * @doc-function live_app.includes.live_analytics.json_live_normalize_swimmer_map
 * @doc-purpose Vereinheitlicht die unterschiedlichen Schwimmerquellen der JSON zu einer Map nach Nummer.
 * @doc-param array $payload Roh-Payload der Schwimm-JSON.
 * @doc-return array Nach Schwimmernummer sortierte, normalisierte Schwimmerdaten.
 *
 * @param array $payload Roh-Payload der Schwimm-JSON.
 * @return array Nach Schwimmernummer sortierte, normalisierte Schwimmerdaten.
 */
function json_live_normalize_swimmer_map(array $payload): array
{
    $normalized = [];

    if (isset($payload['alleSchwimmer']) && is_array($payload['alleSchwimmer'])) {
        foreach ($payload['alleSchwimmer'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $nummer = (int)($row['nummer'] ?? 0);
            if ($nummer <= 0) {
                continue;
            }

            $normalized[$nummer] = [
                'nummer' => $nummer,
                'name' => json_live_normalize_name($row),
                'vorname' => trim((string)($row['vorname'] ?? '')),
                'nachname' => trim((string)($row['nachname'] ?? '')),
                'gruppe' => trim((string)($row['gruppe'] ?? '')),
                'bahnen' => (int)($row['bahnanzahl'] ?? $row['bahnen'] ?? 0),
                'aktiv' => (int)($row['aktiv'] ?? 0) === 1,
                'auf_bahn' => (int)($row['auf_bahn'] ?? $row['aufBahn'] ?? 0),
                'ist_kind' => (int)($row['istKind'] ?? 0) === 1,
            ];
        }
    }

    if (isset($payload['schwimmer']) && is_array($payload['schwimmer'])) {
        foreach ($payload['schwimmer'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $nummer = (int)($row['nummer'] ?? 0);
            if ($nummer <= 0) {
                continue;
            }

            $base = $normalized[$nummer] ?? [
                'nummer' => $nummer,
                'name' => json_live_normalize_name($row),
                'vorname' => trim((string)($row['vorname'] ?? '')),
                'nachname' => trim((string)($row['nachname'] ?? '')),
                'gruppe' => '',
                'bahnen' => 0,
                'aktiv' => false,
                'auf_bahn' => 0,
                'ist_kind' => false,
            ];

            $base['name'] = json_live_normalize_name($row);
            $base['vorname'] = trim((string)($row['vorname'] ?? $base['vorname']));
            $base['nachname'] = trim((string)($row['nachname'] ?? $base['nachname']));
            $base['bahnen'] = (int)($row['bahnen'] ?? $base['bahnen']);
            $base['aktiv'] = !empty($row['aktiv']) || $base['aktiv'];
            $base['auf_bahn'] = (int)($row['aufBahn'] ?? $row['auf_bahn'] ?? $base['auf_bahn']);
            $normalized[$nummer] = $base;
        }
    }

    ksort($normalized);
    return $normalized;
}

/**
 * @doc-function live_app.includes.live_analytics.json_live_action_timestamp
 * @doc-purpose Ermittelt den Zeitstempel einer Action aus verschiedenen moeglichen Feldern.
 * @doc-param array $action Action-Datensatz.
 * @doc-return int|null Unix-Zeitstempel oder null, wenn keiner ermittelbar ist.
 *
 * @param array $action Action-Datensatz.
 * @return int|null Unix-Zeitstempel oder null, wenn keiner ermittelbar ist.
 */
function json_live_action_timestamp(array $action): ?int
{
    $keys = ['timestamp', 'created_at', 'createdAt', 'time', 'datetime', 'date'];
    foreach ($keys as $key) {
        if (!isset($action[$key])) {
            continue;
        }
        $value = $action[$key];
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $ts = (int)$value;
            if ($ts > 0) {
                return $ts;
            }
        }
        if (is_string($value) && trim($value) !== '') {
            $ts = strtotime($value);
            if ($ts !== false) {
                return $ts;
            }
        }
    }

    return null;
}

/**
 * @doc-function live_app.includes.live_analytics.json_live_action_command
 * @doc-purpose Liest das Kommando einer Action in Normalform (Grossbuchstaben).
 * @doc-param array $action Action-Datensatz.
 * @doc-return string Kommando in Grossbuchstaben oder leerer String.
 *
 * @param array $action Action-Datensatz.
 * @return string Kommando in Grossbuchstaben oder leerer String.
 */
function json_live_action_command(array $action): string
{
    $command = $action['command'] ?? $action['kommando'] ?? $action['aktion'] ?? '';
    return strtoupper(trim((string)$command));
}

/**
 * @doc-function live_app.includes.live_analytics.json_live_prepare_actions
 * @doc-purpose Reichert Actions um Kommando und Zeitstempel an und sortiert sie chronologisch.
 * @doc-param array $payload Roh-Payload der Schwimm-JSON.
 * @doc-return array Sortierte Actions mit internen Feldern '_command' und '_timestamp'.
 *
 * @param array $payload Roh-Payload der Schwimm-JSON.
 * @return array Sortierte Actions mit internen Feldern '_command' und '_timestamp'.
 */
function json_live_prepare_actions(array $payload): array
{
    $rawActions = $payload['actions'] ?? [];
    if (!is_array($rawActions)) {
        return [];
    }

    $actions = [];
    foreach ($rawActions as $action) {
        if (!is_array($action)) {
            continue;
        }
        $action['_command'] = json_live_action_command($action);
        $action['_timestamp'] = json_live_action_timestamp($action);
        $actions[] = $action;
    }

    usort($actions, static function (array $a, array $b): int {
        $timeCmp = (int)($a['_timestamp'] ?? 0) <=> (int)($b['_timestamp'] ?? 0);
        if ($timeCmp !== 0) {
            return $timeCmp;
        }
        return (int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0);
    });

    return $actions;
}

/**
 * @doc-function live_app.includes.live_analytics.json_live_apply_action_stats
 * @doc-purpose Aggregiert Bahnen und Aktivstatus aus den Actions in die Schwimmerkarte.
 * @doc-param array<int, array<string, mixed>> $swimmerMap Schwimmerdaten nach Nummer.
 * @doc-param list<array<string, mixed>> $actions Vorbereitete Action-Datensaetze.
 * @doc-return array<int, array<string, mixed>> Aktualisierte Schwimmerkarte inkl. Actions ohne Stammdaten.
 *
 * @param array<int, array<string, mixed>> $swimmerMap Schwimmerdaten nach Nummer.
 * @param list<array<string, mixed>> $actions Vorbereitete Action-Datensaetze.
 * @return array<int, array<string, mixed>> Aktualisierte Schwimmerkarte inkl. Actions ohne Stammdaten.
 */
function json_live_apply_action_stats(array $swimmerMap, array $actions): array
{
    $statsByNumber = [];

    foreach ($actions as $action) {
        $nummer = (int)($action['nummer'] ?? $action['startnummer'] ?? 0);
        if ($nummer <= 0) {
            continue;
        }

        if (!isset($statsByNumber[$nummer])) {
            $statsByNumber[$nummer] = [
                'bahnen' => 0,
                'aktiv' => null,
                'action_lane' => 0,
                'last_add_at' => null,
                'last_action_at' => null,
                'add_events' => 0,
            ];
        }

        $command = (string)($action['_command'] ?? '');
        $timestamp = $action['_timestamp'] ?? null;
        if (is_int($timestamp)) {
            $statsByNumber[$nummer]['last_action_at'] = $timestamp;
        }

        if ($command === 'ADD') {
            $delta = (int)($action['delta'] ?? 1);
            $statsByNumber[$nummer]['bahnen'] += $delta;
            $statsByNumber[$nummer]['add_events']++;
            if (is_int($timestamp)) {
                $statsByNumber[$nummer]['last_add_at'] = $timestamp;
            }
            $laneValue = (int)($action['lane'] ?? 0);
            if ($laneValue > 0) {
                $statsByNumber[$nummer]['action_lane'] = $laneValue;
            }
            continue;
        }

        if ($command === 'ACT') {
            $statsByNumber[$nummer]['aktiv'] = ((int)($action['delta'] ?? 0)) === 1;
        }
    }

    foreach ($swimmerMap as $nummer => &$swimmer) {
        $stats = $statsByNumber[$nummer] ?? null;
        if (!is_array($stats)) {
            // @doc-note ARCH-02: Ohne Action-Daten bleiben die aus der Tabelle schwimmer stammenden
            //           Aggregatwerte (bahnanzahl/aktiv/auf_bahn) erhalten. Ein Nullsetzen wuerde die
            //           Live-Listen zerstoeren, sobald actions nicht mehr vollstaendig eingelesen wird.
            continue;
        }

        if ((int)($stats['add_events'] ?? 0) > 0) {
            $swimmer['bahnen'] = max(0, (int)($stats['bahnen'] ?? 0));
        }
        if ($stats['aktiv'] !== null) {
            $swimmer['aktiv'] = (bool)$stats['aktiv'];
        }
        $swimmer['action_lane'] = (int)($stats['action_lane'] ?? 0);
        $swimmer['last_add_at'] = $stats['last_add_at'];
        $swimmer['last_action_at'] = $stats['last_action_at'];
        $swimmer['add_events'] = (int)($stats['add_events'] ?? 0);
    }
    unset($swimmer);

    foreach ($statsByNumber as $nummer => $stats) {
        if (isset($swimmerMap[$nummer])) {
            continue;
        }

        $swimmerMap[$nummer] = [
            'nummer' => $nummer,
            'name' => 'Schwimmer ' . $nummer,
            'vorname' => '',
            'nachname' => '',
            'gruppe' => '',
            'bahnen' => max(0, (int)($stats['bahnen'] ?? 0)),
            'aktiv' => (bool)($stats['aktiv'] ?? false),
            'auf_bahn' => 0,
            'action_lane' => (int)($stats['action_lane'] ?? 0),
            'ist_kind' => false,
            'last_add_at' => $stats['last_add_at'],
            'last_action_at' => $stats['last_action_at'],
            'add_events' => (int)($stats['add_events'] ?? 0),
        ];
    }

    ksort($swimmerMap);
    return $swimmerMap;
}

/**
 * @doc-function live_app.includes.live_analytics.json_live_load_lane_timeframes
 * @doc-purpose Wertet aktive Zeitfenster aus und zaehlt die darin gespiegelten Bahn-Ereignisse.
 * @doc-param PDO $pdo Verbindung zur Verwaltungsdatenbank.
 * @doc-return array Liste der Zeitfenster mit Bahnen und eindeutigen Schwimmern.
 * @doc-note ARCH-02: Statt alle rohen actions in PHP durchzugehen, aggregiert diese Funktion direkt
 *           gegen den bereits personenbezogenen und indexierten Spiegel bahn_ereignisse (je Zeitfenster
 *           eine COUNT-Abfrage). Damit bleibt der Aufwand unabhaengig von der Gesamtzahl der actions.
 *
 * @param PDO $pdo Verbindung zur Verwaltungsdatenbank.
 * @return array Liste der Zeitfenster mit Bahnen und eindeutigen Schwimmern.
 */
function json_live_load_lane_timeframes(PDO $pdo): array
{
    $rows = [];
    try {
        $stmt = $pdo->query('SELECT id, name, start_at, end_at, active, sort_order FROM lane_timeframes WHERE active = 1 ORDER BY sort_order ASC, start_at ASC, end_at ASC, id ASC');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }

    $items = [];
    $agg = null;
    try {
        $agg = $pdo->prepare('SELECT COUNT(*) AS laps, COUNT(DISTINCT teilnehmer_id) AS unique_swimmers FROM bahn_ereignisse WHERE zeitstempel >= ? AND zeitstempel <= ?');
    } catch (Throwable $e) {
        $agg = null;
    }

    foreach ($rows as $row) {
        $start = trim((string)($row['start_at'] ?? ''));
        $end = trim((string)($row['end_at'] ?? ''));
        $laps = 0;
        $uniqueSwimmers = 0;

        // @doc-note Zeitfenster zaehlen die gespiegelten Ereignisse, deren Zeitstempel in den aktiven Bereich fallen.
        if ($agg instanceof PDOStatement && strtotime($start) !== false && strtotime($end) !== false) {
            try {
                $agg->execute([$start, $end]);
                $counts = $agg->fetch(PDO::FETCH_ASSOC) ?: [];
                $laps = (int)($counts['laps'] ?? 0);
                $uniqueSwimmers = (int)($counts['unique_swimmers'] ?? 0);
            } catch (Throwable $e) {
                $laps = 0;
                $uniqueSwimmers = 0;
            }
        }

        $items[] = [
            'name' => trim((string)($row['name'] ?? 'Zeitfenster')),
            'start_at' => $start,
            'end_at' => $end,
            'laps' => $laps,
            'unique_swimmers' => $uniqueSwimmers,
        ];
    }

    return $items;
}

/**
 * @doc-function live_app.includes.live_analytics.participant_lane_windows
 * @doc-purpose Ordnet die gespiegelten Bahn-Ereignisse eines Teilnehmers den Zeitfenstern zu (Urkundengrundlage).
 * @doc-param PDO $pdo Verbindung zur Verwaltungsdatenbank.
 * @doc-param int $teilnehmerId ID des Teilnehmers.
 * @doc-return array{event_total:int,window_total:int,outside:int,windows:list<array{id:int,name:string,start_at:string,end_at:string,bahnen:int}>}
 *         Gesamtzahl der gespiegelten Bahnen, Summe je Fenster, Bahnen ausserhalb aller Fenster und die Fensterliste.
 * @doc-note Die Ereignisse stammen aus bahn_ereignisse (dauerhafter Spiegel) und werden anhand ihres Zeitstempels
 *           den aktiven Fenstern aus lane_timeframes zugeordnet. Ueberlappen sich Fenster, zaehlt das erste
 *           passende; Ereignisse ausserhalb aller Fenster landen in outside.
 *
 * @param PDO $pdo Verbindung zur Verwaltungsdatenbank.
 * @param int $teilnehmerId ID des Teilnehmers.
 * @return array{event_total:int,window_total:int,outside:int,windows:list<array{id:int,name:string,start_at:string,end_at:string,bahnen:int}>}
 */
function participant_lane_windows(PDO $pdo, int $teilnehmerId): array
{
    $result = [
        'event_total'  => 0,
        'window_total' => 0,
        'outside'      => 0,
        'windows'      => [],
    ];
    if ($teilnehmerId <= 0) {
        return $result;
    }

    $windows = $pdo->query('SELECT id, name, start_at, end_at FROM lane_timeframes WHERE active = 1 ORDER BY sort_order ASC, start_at ASC, end_at ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $stmt = $pdo->prepare('SELECT zeitstempel, bahnen FROM bahn_ereignisse WHERE teilnehmer_id = ? ORDER BY zeitstempel ASC, id ASC');
    $stmt->execute([$teilnehmerId]);
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // @doc-note Fenstergrenzen einmal vorberechnen, damit pro Ereignis nur verglichen wird.
    $bounds = [];
    $buckets = [];
    foreach ($windows as $index => $window) {
        $bounds[$index] = [strtotime((string)$window['start_at']), strtotime((string)$window['end_at'])];
        $buckets[$index] = 0;
    }

    foreach ($events as $event) {
        $bahnen = (int)$event['bahnen'];
        $result['event_total'] += $bahnen;
        $ts = strtotime((string)$event['zeitstempel']);
        $matched = false;
        if ($ts !== false) {
            foreach ($bounds as $index => $bound) {
                if ($bound[0] !== false && $bound[1] !== false && $ts >= $bound[0] && $ts <= $bound[1]) {
                    $buckets[$index] += $bahnen;
                    $matched = true;
                    break;
                }
            }
        }
        if (!$matched) {
            $result['outside'] += $bahnen;
        }
    }

    foreach ($windows as $index => $window) {
        $result['windows'][] = [
            'id'       => (int)$window['id'],
            'name'     => trim((string)$window['name']),
            'start_at' => (string)$window['start_at'],
            'end_at'   => (string)$window['end_at'],
            'bahnen'   => $buckets[$index],
        ];
        $result['window_total'] += $buckets[$index];
    }

    return $result;
}

/**
 * @doc-function live_app.includes.live_analytics.json_live_build_overview
 * @doc-purpose Berechnet aus dem Live-Payload das vollstaendige Uebersichtsmodell fuer Dashboard und Kiosk.
 * @doc-param array $payload Roh-Payload der Live-Daten.
 * @doc-param PDO|null $pdo Optionale Verbindung fuer Zeitfenster-Statistiken.
 * @doc-param string $sourceMode Kennzeichnet die Datenquelle (z. B. 'mysql').
 * @doc-param string|null $sourcePath Pfad der Datenquelle fuer Metadaten.
 * @doc-return array Vollstaendiges Uebersichtsobjekt inkl. Totals, Toplisten und Highlights.
 *
 * @param array $payload Roh-Payload der Live-Daten.
 * @param PDO|null $pdo Optionale Verbindung fuer Zeitfenster-Statistiken.
 * @param string $sourceMode Kennzeichnet die Datenquelle (z. B. 'mysql').
 * @param string|null $sourcePath Pfad der Datenquelle fuer Metadaten.
 * @return array Vollstaendiges Uebersichtsobjekt inkl. Totals, Toplisten und Highlights.
 */
function json_live_build_overview(array $payload, ?PDO $pdo = null, string $sourceMode = 'mysql', ?string $sourcePath = null): array
{
    $poolLengthM = POOL_LENGTH_M;
    $laneCount = LANE_COUNT;
    $swimmerMap = json_live_normalize_swimmer_map($payload);
    $actions = json_live_prepare_actions($payload);
    $swimmerMap = json_live_apply_action_stats($swimmerMap, $actions);
    $swimmers = array_values($swimmerMap);
    $statMessages = $payload['statMessages'] ?? [];
    if (!is_array($statMessages)) {
        $statMessages = [];
    }

    $registered = count($swimmers);
    $active = 0;
    $inWater = 0;
    $kids = 0;
    $adults = 0;
    $grouped = 0;
    $ungrouped = 0;
    $lapsTotal = 0;
    $groups = [];
    $laneStats = [];

    // @doc-note Die JSON-Quellen liefern nicht immer identische Felder, daher laufen alle Berechnungen auf der normalisierten Schwimmerliste.
    foreach ($swimmers as $swimmer) {
        $laps = (int)($swimmer['bahnen'] ?? 0);
        $lane = (int)($swimmer['auf_bahn'] ?? 0);
        $group = trim((string)($swimmer['gruppe'] ?? ''));
        $isActive = !empty($swimmer['aktiv']);
        $isKid = !empty($swimmer['ist_kind']);

        $lapsTotal += $laps;
        if ($isActive) {
            $active++;
        }
        if ($lane > 0) {
            $inWater++;
            if (!isset($laneStats[$lane])) {
                $laneStats[$lane] = [
                    'lane' => $lane,
                    'count' => 0,
                    'laps' => 0,
                    'swimmers' => 0,
                    'active_swimmers' => 0,
                    'avg_laps' => 0.0,
                ];
            }
            $laneStats[$lane]['count']++;
            $laneStats[$lane]['swimmers']++;
            $laneStats[$lane]['laps'] += $laps;
            if ($isActive) {
                $laneStats[$lane]['active_swimmers']++;
            }
        }
        if ($isKid) {
            $kids++;
        } else {
            $adults++;
        }
        if ($group !== '') {
            $grouped++;
            if (!isset($groups[$group])) {
                $groups[$group] = [
                    'name' => $group,
                    'members' => 0,
                    'active_members' => 0,
                    'laps' => 0,
                ];
            }
            $groups[$group]['members']++;
            $groups[$group]['laps'] += $laps;
            if ($isActive) {
                $groups[$group]['active_members']++;
            }
        } else {
            $ungrouped++;
        }
    }

    foreach ($laneStats as &$laneRow) {
        $laneRow['avg_laps'] = $laneRow['swimmers'] > 0 ? round($laneRow['laps'] / $laneRow['swimmers'], 1) : 0.0;
        $laneRow['km'] = round(($laneRow['laps'] * $poolLengthM) / 1000, 1);
    }
    unset($laneRow);

    usort($swimmers, static function (array $a, array $b): int {
        $cmp = (int)($b['bahnen'] ?? 0) <=> (int)($a['bahnen'] ?? 0);
        if ($cmp !== 0) {
            return $cmp;
        }
        return (int)($a['nummer'] ?? 0) <=> (int)($b['nummer'] ?? 0);
    });

    $groupList = array_values($groups);
    usort($groupList, static function (array $a, array $b): int {
        $cmp = (int)($b['laps'] ?? 0) <=> (int)($a['laps'] ?? 0);
        if ($cmp !== 0) {
            return $cmp;
        }
        return strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
    });

    $laneList = array_values($laneStats);
    usort($laneList, static function (array $a, array $b): int {
        $cmp = (int)($b['active_swimmers'] ?? 0) <=> (int)($a['active_swimmers'] ?? 0);
        if ($cmp !== 0) {
            return $cmp;
        }
        return (int)($a['lane'] ?? 0) <=> (int)($b['lane'] ?? 0);
    });

    $configuredLaneList = [];
    for ($laneNumber = 1; $laneNumber <= $laneCount; $laneNumber++) {
        $laneRow = $laneStats[$laneNumber] ?? [
            'lane' => $laneNumber,
            'count' => 0,
            'laps' => 0,
            'swimmers' => 0,
            'active_swimmers' => 0,
            'avg_laps' => 0.0,
            'km' => 0.0,
        ];
        $laneRow['share_pct'] = $lapsTotal > 0 ? round((((int)$laneRow['laps']) / $lapsTotal) * 100, 1) : 0.0;
        $configuredLaneList[] = $laneRow;
    }

    $kidsList = array_values(array_filter($swimmers, static function (array $swimmer): bool {
        return !empty($swimmer['ist_kind']);
    }));
    $singlesList = array_values(array_filter($swimmers, static function (array $swimmer): bool {
        return trim((string)($swimmer['gruppe'] ?? '')) === '';
    }));

    $now = time();
    $recent5m = 0;
    $recent15m = 0;
    $lastAddAt = null;
    $actionStats = is_array($payload['action_stats'] ?? null) ? $payload['action_stats'] : null;
    if ($actionStats !== null) {
        // @doc-note ARCH-02: Kennzahlen kommen als SQL-Aggregat, ohne die actions-Tabelle in PHP zu laden.
        $recent5m = (int)($actionStats['recent_5m'] ?? 0);
        $recent15m = (int)($actionStats['recent_15m'] ?? 0);
        $statsLastAdd = $actionStats['last_add_at'] ?? null;
        $lastAddAt = is_int($statsLastAdd) ? $statsLastAdd : null;
    } else {
        // @doc-note Rueckfallpfad fuer Quellen, die weiterhin eine vollstaendige Action-Liste liefern.
        foreach ($actions as $action) {
            if ((string)($action['_command'] ?? '') !== 'ADD') {
                continue;
            }
            $ts = $action['_timestamp'] ?? null;
            if (!is_int($ts)) {
                continue;
            }
            if ($lastAddAt === null || $ts > $lastAddAt) {
                $lastAddAt = $ts;
            }
            if ($ts >= ($now - 300)) {
                $recent5m++;
            }
            if ($ts >= ($now - 900)) {
                $recent15m++;
            }
        }
    }
    $actionTotal = $actionStats !== null ? (int)($actionStats['total'] ?? 0) : count($actions);

    $topSwimmer = $swimmers[0] ?? null;
    $topGroup = $groupList[0] ?? null;
    $timeframes = $pdo instanceof PDO ? json_live_load_lane_timeframes($pdo) : [];

    $decorateSwimmer = static function (array $swimmer) use ($poolLengthM): array {
        $laps = (int)($swimmer['bahnen'] ?? 0);
        $swimmer['km'] = round(($laps * $poolLengthM) / 1000, 1);
        return $swimmer;
    };
    $decorateTeam = static function (array $team) use ($poolLengthM): array {
        $laps = (int)($team['laps'] ?? 0);
        $members = (int)($team['members'] ?? 0);
        $team['km'] = round(($laps * $poolLengthM) / 1000, 1);
        $team['avg_laps_per_member'] = $members > 0 ? round($laps / $members, 1) : 0.0;
        return $team;
    };

    $swimmersAll = array_map($decorateSwimmer, $swimmers);
    $singlesAll = array_map($decorateSwimmer, $singlesList);
    $kidsAll = array_map($decorateSwimmer, $kidsList);
    $teamsAll = array_map($decorateTeam, $groupList);
    $swimmersTop10 = array_slice($swimmersAll, 0, 10);
    $swimmersTop25 = array_slice($swimmersAll, 0, 25);
    $singlesTop10 = array_slice($singlesAll, 0, 10);
    $singlesTop25 = array_slice($singlesAll, 0, 25);
    $kidsTop10 = array_slice($kidsAll, 0, 10);
    $kidsTop25 = array_slice($kidsAll, 0, 25);
    $teamsTop10 = array_slice($teamsAll, 0, 10);
    $teamsTop25 = array_slice($teamsAll, 0, 25);

    // @doc-note Funfacts bleiben absichtlich leichtgewichtig, damit sie auch bei duennen Live-Daten sinnvoll lesbar bleiben.
    $funfacts = [];
    if ($topSwimmer) {
        $funfacts[] = $topSwimmer['name'] . ' führt aktuell mit ' . (int)$topSwimmer['bahnen'] . ' Bahnen.';
    }
    if ($topGroup) {
        $funfacts[] = $topGroup['name'] . ' ist gerade das stärkste Team mit ' . (int)$topGroup['members'] . ' Mitgliedern.';
    }
    if ($registered > 0) {
        $funfacts[] = $kids . ' Kinder/Jugendliche und ' . $adults . ' Erwachsene sind aktuell in den Live-Daten sichtbar.';
    }
    $funfacts[] = 'Geschwommen wird auf insgesamt ' . $laneCount . ' Bahnen; jede Bahn zählt mit ' . $poolLengthM . ' m.';

    return [
        'ok' => true,
        'source_mode' => $sourceMode,
        'source_path' => $sourcePath,
        'file_path' => $sourcePath,
        'file_updated_at' => is_string($sourcePath) && is_file($sourcePath) ? date('c', (int)filemtime($sourcePath)) : null,
        'loaded_at' => date('c'),
        'pool_length_m' => $poolLengthM,
        'lane_count' => $laneCount,
        'totals' => [
            'registered' => $registered,
            'active' => $active,
            'in_water' => $inWater,
            'laps_total' => $lapsTotal,
            'groups' => count($groupList),
            'kids' => $kids,
            'adults' => $adults,
            'grouped' => $grouped,
            'ungrouped' => $ungrouped,
            'avg_laps' => $registered > 0 ? round($lapsTotal / $registered, 1) : 0.0,
            'actions' => $actionTotal,
            'stat_messages' => count($statMessages),
            'recent_5m' => $recent5m,
            'recent_15m' => $recent15m,
            'km_total' => round(($lapsTotal * $poolLengthM) / 1000, 1),
        ],
        'leaders' => array_slice(array_map(static function (array $swimmer): array {
            return [
                'nummer' => $swimmer['nummer'],
                'name' => $swimmer['name'],
                'gruppe' => $swimmer['gruppe'],
                'bahnen' => $swimmer['bahnen'],
            ];
        }, $swimmers), 0, 10),
        'active_swimmers' => array_values(array_map(static function (array $swimmer): array {
            return [
                'nummer' => $swimmer['nummer'],
                'name' => $swimmer['name'],
                'gruppe' => $swimmer['gruppe'],
                'bahnen' => $swimmer['bahnen'],
                'auf_bahn' => $swimmer['auf_bahn'],
                'ist_kind' => $swimmer['ist_kind'],
            ];
        }, array_values(array_filter($swimmers, static function (array $swimmer): bool {
            return !empty($swimmer['aktiv']);
        })))),
        'groups' => array_slice($groupList, 0, 10),
        // @doc-note ARCH-09: Die zuvor nur berechneten, aber nie ausgelieferten Bahn-Statistiken werden hier
        //           sauber an das Frontend angebunden (renderLanes() konsumiert lane_stats und highlights.busiest_lane).
        'lane_stats' => $laneList,
        'lane_ranking' => $laneList,
        'lane_configured_stats' => $configuredLaneList,
        'timeframes' => $timeframes,
        'toplists' => [
            'all' => $swimmersTop10,
            'all_25' => $swimmersTop25,
            'all_full' => $swimmersAll,
            'singles' => $singlesTop10,
            'singles_25' => $singlesTop25,
            'singles_full' => $singlesAll,
            'kids' => $kidsTop10,
            'kids_25' => $kidsTop25,
            'kids_full' => $kidsAll,
            'teams' => $teamsTop10,
            'teams_25' => $teamsTop25,
            'teams_full' => $teamsAll,
        ],
        'highlights' => [
            'top_swimmer' => $topSwimmer ? [
                'nummer' => $topSwimmer['nummer'],
                'name' => $topSwimmer['name'],
                'bahnen' => $topSwimmer['bahnen'],
            ] : null,
            'top_group' => $topGroup ? [
                'name' => $topGroup['name'],
                'members' => $topGroup['members'],
                'laps' => $topGroup['laps'],
            ] : null,
            'top_team' => $topGroup ? [
                'name' => $topGroup['name'],
                'members' => $topGroup['members'],
                'laps' => $topGroup['laps'],
            ] : null,
            'busiest_lane' => $laneList[0] ?? null,
            'last_add_at' => $lastAddAt ? date('c', $lastAddAt) : null,
        ],
        'funfacts' => array_values(array_unique($funfacts)),
    ];
}

/**
 * @doc-function live_app.includes.live_analytics.live_overview_error_payload
 * @doc-purpose Erzeugt ein leeres Uebersichtsmodell mit Fehlermeldung im selben Schema.
 * @doc-param string $sourceMode Kennzeichnet die Datenquelle.
 * @doc-param string $sourcePath Pfad der Datenquelle.
 * @doc-param string $message Fehlermeldung.
 * @doc-return array Leeres Uebersichtsobjekt mit 'ok'=false und 'error'.
 *
 * @param string $sourceMode Kennzeichnet die Datenquelle.
 * @param string $sourcePath Pfad der Datenquelle.
 * @param string $message Fehlermeldung.
 * @return array Leeres Uebersichtsobjekt mit 'ok'=false und 'error'.
 */
function live_overview_error_payload(string $sourceMode, string $sourcePath, string $message): array
{
    return [
        'ok' => false,
        'source_mode' => $sourceMode,
        'source_path' => $sourcePath,
        'file_path' => $sourcePath,
        'file_updated_at' => is_file($sourcePath) ? date('c', (int)filemtime($sourcePath)) : null,
        'loaded_at' => date('c'),
        'pool_length_m' => POOL_LENGTH_M,
        'lane_count' => LANE_COUNT,
        'totals' => [
            'registered' => 0,
            'active' => 0,
            'in_water' => 0,
            'laps_total' => 0,
            'groups' => 0,
            'kids' => 0,
            'adults' => 0,
            'grouped' => 0,
            'ungrouped' => 0,
            'avg_laps' => 0.0,
            'actions' => 0,
            'stat_messages' => 0,
            'recent_5m' => 0,
            'recent_15m' => 0,
            'km_total' => 0.0,
        ],
        'leaders' => [],
        'active_swimmers' => [],
        'groups' => [],
        'lane_stats' => [],
        'lane_ranking' => [],
        'lane_configured_stats' => [],
        'timeframes' => [],
        'toplists' => [
            'all' => [],
            'all_25' => [],
            'all_full' => [],
            'singles' => [],
            'singles_25' => [],
            'singles_full' => [],
            'kids' => [],
            'kids_25' => [],
            'kids_full' => [],
            'teams' => [],
            'teams_25' => [],
            'teams_full' => [],
        ],
        'highlights' => [
            'top_swimmer' => null,
            'top_group' => null,
            'top_team' => null,
            'busiest_lane' => null,
            'last_add_at' => null,
        ],
        'funfacts' => [],
        'error' => $message,
    ];
}

/**
 * @doc-function live_app.includes.live_analytics.live_load_overview
 * @doc-purpose Laedt die Live-Uebersicht aus den LaneCounter-Tabellen der gemeinsamen MySQL-Datenbank mit Fehlerfallback.
 * @doc-param PDO|null $pdo Optionale CheckDeck-Verbindung fuer Zeitfenster-Statistiken.
 * @doc-return array Uebersichtsmodell oder Fehlerpayload.
 * @doc-note Die Live-Daten werden ueber LC_DB_USER/LC_DB_PASS gelesen. Auf dem Webspace ist das
 *           derselbe Datenbankbenutzer wie fuer CheckDeck (pro Datenbank nur ein Benutzer).
 * @doc-note Ohne gesetzte LaneCounter-Zugangsdaten liefert die Funktion einen Fehlerpayload.
 *
 * @param PDO|null $pdo Optionale CheckDeck-Verbindung fuer Zeitfenster-Statistiken.
 * @return array Uebersichtsmodell oder Fehlerpayload.
 */
function live_load_overview(?PDO $pdo = null): array
{
    if (!function_exists('lc_bridge_connect')) {
        require_once __DIR__ . '/lc_bridge.php';
    }

    if (!lc_bridge_configured()) {
        return live_overview_error_payload('mysql', '', 'LaneCounter-Datenbank ist nicht konfiguriert (LC_DB_USER/LC_DB_PASS).');
    }

    // @doc-note ARCH-02: Kurzlebiger File-Cache im privaten storage-Verzeichnis. Mehrere gleichzeitig
    //           offene Kiosk-/Beamer-Displays erzeugen so nur eine Datenbankabfrage pro TTL-Fenster.
    $cacheFile = function_exists('app_storage_dir') ? app_storage_dir('.live_overview.cache.json') : null;
    $cacheTtl = 7;
    if (is_string($cacheFile)) {
        $cached = live_overview_cache_read($cacheFile, $cacheTtl);
        if ($cached !== null) {
            return $cached;
        }
    }

    try {
        $payload = live_mysql_read_payload(lc_bridge_connect());
        $overview = json_live_build_overview($payload, $pdo, 'mysql', '');
        if (is_string($cacheFile) && ($overview['ok'] ?? false) === true) {
            live_overview_cache_write($cacheFile, $overview);
        }
        return $overview;
    } catch (Throwable $e) {
        // @doc-note Interne Fehlerdetails nur ins Log schreiben, nach aussen eine generische Meldung ausgeben (SEC-07).
        if (function_exists('app_log_error')) {
            app_log_error('Live-Übersicht fehlgeschlagen: ' . $e->getMessage());
        }
        return live_overview_error_payload('mysql', '', 'Live-Daten konnten nicht geladen werden.');
    }
}

/**
 * @doc-function live_app.includes.live_analytics.live_overview_cache_read
 * @doc-purpose Liest die zwischengespeicherte Live-Uebersicht, sofern sie innerhalb der TTL noch gueltig ist.
 * @doc-param string $cacheFile Absoluter Pfad der Cache-Datei.
 * @doc-param int $ttl Gueltigkeitsdauer in Sekunden.
 * @doc-return array|null Zwischengespeicherte Uebersicht oder null bei fehlendem/abgelaufenem/unlesbarem Cache.
 *
 * @param string $cacheFile Absoluter Pfad der Cache-Datei.
 * @param int $ttl Gueltigkeitsdauer in Sekunden.
 * @return array|null Zwischengespeicherte Uebersicht oder null.
 */
function live_overview_cache_read(string $cacheFile, int $ttl): ?array
{
    if (!is_file($cacheFile)) {
        return null;
    }
    $raw = @file_get_contents($cacheFile);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !isset($decoded['ts'], $decoded['data']) || !is_array($decoded['data'])) {
        return null;
    }
    if ((time() - (int)$decoded['ts']) >= $ttl) {
        return null;
    }

    return $decoded['data'];
}

/**
 * @doc-function live_app.includes.live_analytics.live_overview_cache_write
 * @doc-purpose Schreibt die Live-Uebersicht atomar in die Cache-Datei.
 * @doc-param string $cacheFile Absoluter Pfad der Cache-Datei.
 * @doc-param array $overview Fertig berechnetes Uebersichtsmodell.
 * @doc-return void
 * @doc-note Der Schreibvorgang erfolgt ueber eine temporaere Datei und rename(), damit parallele Leser
 *           nie eine halb geschriebene JSON-Datei sehen.
 *
 * @param string $cacheFile Absoluter Pfad der Cache-Datei.
 * @param array $overview Fertig berechnetes Uebersichtsmodell.
 * @return void
 */
function live_overview_cache_write(string $cacheFile, array $overview): void
{
    $json = json_encode(
        ['ts' => time(), 'data' => $overview],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if ($json === false) {
        return;
    }
    $tmp = $cacheFile . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return;
    }
    if (!@rename($tmp, $cacheFile)) {
        @unlink($tmp);
    }
}

/**
 * @doc-function live_app.includes.live_analytics.event_live_load_overview
 * @doc-purpose Laedt die Veranstaltungs-Uebersicht ueber die allgemeine Live-Quelle.
 * @doc-param PDO $pdo Verbindung fuer Zeitfenster-Statistiken.
 * @doc-return array Uebersichtsmodell oder Fehlerpayload.
 *
 * @param PDO $pdo Verbindung fuer Zeitfenster-Statistiken.
 * @return array Uebersichtsmodell oder Fehlerpayload.
 */
function event_live_load_overview(PDO $pdo): array
{
    return live_load_overview($pdo);
}
