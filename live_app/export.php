<?php
/**
 * @doc-file
 * @doc-id live_app.export
 * @doc-kind page-controller
 * @doc-purpose Erzeugt Exportansichten und Dateiausgaben fuer Teilnehmer- und Eventdaten.
 * @doc-entry HTTP-Aufruf durch berechtigte Benutzer.
 * @doc-input Session, Berechtigungen, Datenbank und Exportparameter.
 * @doc-output Dateidownload oder HTML-Vorschau.
 * @doc-side-effects Liest Daten und kann Download-Header senden.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/functions.php';

if (!auth_can($pdo, 'exports.participants')) {
    http_response_code(403);
    echo 'Zugriff verweigert.';
    exit;
}

$currentUser = auth_current_user($pdo);
$currentUsername = (string)($currentUser['username'] ?? ($_SESSION['username'] ?? 'Admin'));
$currentRole = (string)($currentUser['role'] ?? ($_SESSION['role'] ?? 'admin'));
$canDashboardPage = auth_can($pdo, 'participants.read');
$canNumbersPage = auth_can($pdo, 'numbers.read');

/**
 * @doc-function live_app.export.export_get_team_options
 * @doc-purpose Laedt alle Teams als Auswahlliste fuer die Exportfilter.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-return list<array{id:int,name:string}> Liste der Teams mit ID und Name, sortiert nach Name.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @return list<array{id:int,name:string}>
 */
function export_get_team_options(PDO $pdo): array
{
    $stmt = $pdo->query('SELECT id, name FROM teams ORDER BY name ASC, id ASC');
    $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    $teams = [];

    foreach ($rows as $row) {
        $teams[] = [
            'id' => (int)($row['id'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
        ];
    }

    return $teams;
}

/**
 * @doc-function live_app.export.export_build_team_filter_options
 * @doc-purpose Baut die Auswahloptionen fuer den Teamfilter inklusive "Alle" und optional "Ohne Team".
 * @doc-param list<array{id:int,name:string}> $teamOptions Liste der Teams mit ID und Name.
 * @doc-param bool $withNone Fuegt die Option "Ohne Team" hinzu, Standard true.
 * @doc-return list<array{value:string,label:string}> Liste der Filteroptionen aus Wert und Beschriftung.
 *
 * @param list<array{id:int,name:string}> $teamOptions Liste der Teams mit ID und Name.
 * @param bool $withNone Fuegt die Option "Ohne Team" hinzu, Standard true.
 * @return list<array{value:string,label:string}> Liste der Filteroptionen aus Wert und Beschriftung.
 */
function export_build_team_filter_options(array $teamOptions, bool $withNone = true): array
{
    $options = [
        ['value' => '', 'label' => 'Alle Teams'],
    ];

    if ($withNone) {
        $options[] = ['value' => '__none__', 'label' => 'Ohne Team'];
    }

    foreach ($teamOptions as $team) {
        $options[] = [
            'value' => (string)$team['id'],
            'label' => $team['name'],
        ];
    }

    return $options;
}

/**
 * @doc-function live_app.export.export_get_sources
 * @doc-purpose Liefert die Konfiguration aller Exportquellen samt Spalten, Filtern und Standardwerten.
 * @doc-param list<array{id:int,name:string}> $teamOptions Liste der Teams fuer die Teamfilteroptionen.
 * @doc-return array<string, array<string, mixed>> Konfigurationsarray je Datenquelle.
 *
 * @param list<array{id:int,name:string}> $teamOptions Liste der Teams fuer die Teamfilteroptionen.
 * @return array<string, array<string, mixed>> Konfigurationsarray je Datenquelle.
 */
function export_get_sources(array $teamOptions): array
{
    return [
        'participants' => [
            'label' => 'Teilnehmer',
            'filename' => 'teilnehmer',
            'from' => '
                teilnehmer t
                LEFT JOIN teams te ON te.id = t.team_id
            ',
            'default_sort_1' => 'nachname',
            'default_dir_1' => 'ASC',
            'default_sort_2' => 'vorname',
            'default_dir_2' => 'ASC',
            'default_columns' => [
                'id',
                'code',
                'vorname',
                'nachname',
                'geschlecht',
                'teamname',
                'startnummer',
                'bezahlt',
                'bezahlt_am',
                'registriert_am',
            ],
            'columns' => [
                'id' => [
                    'label' => 'ID',
                    'sql' => 't.id',
                ],
                'code' => [
                    'label' => 'Code',
                    'sql' => 't.code',
                    'formatter' => static fn ($value): string => registration_code_format((string)$value),
                ],
                'vorname' => [
                    'label' => 'Vorname',
                    'sql' => 't.vorname',
                ],
                'nachname' => [
                    'label' => 'Nachname',
                    'sql' => 't.nachname',
                ],
                'volljaehrig' => [
                    'label' => 'Volljährig?',
                    'sql' => 't.volljaehrig',
                    'formatter' => static fn ($value): string => ((int)$value === 1) ? 'Ja' : 'Nein',
                ],
                'geschlecht' => [
                    'label' => 'Geschlecht',
                    'sql' => 't.geschlecht',
                ],
                'teamname' => [
                    'label' => 'Team',
                    'sql' => "COALESCE(te.name, t.teamname, '')",
                ],
                'startnummer' => [
                    'label' => 'Startnummer',
                    'sql' => 't.startnummer',
                ],
                'teilnahmebedingungen_akzeptiert' => [
                    'label' => 'Teilnahmebedingungen akzeptiert',
                    'sql' => 't.teilnahmebedingungen_akzeptiert',
                    'formatter' => static fn ($value): string => ((int)$value === 1) ? 'Ja' : 'Nein',
                ],
                'dsgvo_akzeptiert' => [
                    'label' => 'DSGVO akzeptiert',
                    'sql' => 't.dsgvo_akzeptiert',
                    'formatter' => static fn ($value): string => ((int)$value === 1) ? 'Ja' : 'Nein',
                ],
                'bild_ton_akzeptiert' => [
                    'label' => 'Bild/Ton akzeptiert',
                    'sql' => 't.bild_ton_akzeptiert',
                    'formatter' => static fn ($value): string => ((int)$value === 1) ? 'Ja' : 'Nein',
                ],
                'bezahlt' => [
                    'label' => 'Bezahlt?',
                    'sql' => 't.bezahlt',
                    'formatter' => static fn ($value): string => ((int)$value === 1) ? 'Ja' : 'Nein',
                ],
                'bezahlt_am' => [
                    'label' => 'Bezahlt am',
                    'sql' => 't.bezahlt_am',
                ],
                'registriert_am' => [
                    'label' => 'Registriert am',
                    'sql' => 't.registriert_am',
                ],
            ],
            'filters' => [
                'search' => [
                    'label' => 'Suche',
                    'type' => 'text',
                    'placeholder' => 'Name oder Code',
                    'default' => '',
                    'max_length' => 100,
                    'apply' => static function (string $value): ?array {
                        if ($value === '') {
                            return null;
                        }

                        return [
                            'sql' => '(t.vorname LIKE :f_participants_search OR t.nachname LIKE :f_participants_search OR t.code LIKE :f_participants_search)',
                            'params' => [':f_participants_search' => '%' . db_escape_like($value) . '%'],
                        ];
                    },
                ],
                'team' => [
                    'label' => 'Team',
                    'type' => 'select',
                    'default' => '',
                    'options' => export_build_team_filter_options($teamOptions),
                    'apply' => static function (string $value): ?array {
                        if ($value === '') {
                            return null;
                        }

                        if ($value === '__none__') {
                            return [
                                'sql' => '(t.team_id IS NULL OR t.team_id = 0)',
                                'params' => [],
                            ];
                        }

                        if (!ctype_digit($value)) {
                            return null;
                        }

                        return [
                            'sql' => 't.team_id = :f_participants_team',
                            'params' => [':f_participants_team' => (int)$value],
                        ];
                    },
                ],
                'bezahlt' => [
                    'label' => 'Bezahlt',
                    'type' => 'select',
                    'default' => '',
                    'options' => [
                        ['value' => '', 'label' => 'Alle'],
                        ['value' => '1', 'label' => 'Ja'],
                        ['value' => '0', 'label' => 'Nein'],
                    ],
                    'apply' => static function (string $value): ?array {
                        if ($value !== '0' && $value !== '1') {
                            return null;
                        }

                        return [
                            'sql' => 't.bezahlt = :f_participants_paid',
                            'params' => [':f_participants_paid' => (int)$value],
                        ];
                    },
                ],
                'volljaehrig' => [
                    'label' => 'Volljährig',
                    'type' => 'select',
                    'default' => '',
                    'options' => [
                        ['value' => '', 'label' => 'Alle'],
                        ['value' => '1', 'label' => 'Ja'],
                        ['value' => '0', 'label' => 'Nein'],
                    ],
                    'apply' => static function (string $value): ?array {
                        if ($value !== '0' && $value !== '1') {
                            return null;
                        }

                        return [
                            'sql' => 't.volljaehrig = :f_participants_adult',
                            'params' => [':f_participants_adult' => (int)$value],
                        ];
                    },
                ],
                'startnummer' => [
                    'label' => 'Startnummer',
                    'type' => 'select',
                    'default' => '',
                    'options' => [
                        ['value' => '', 'label' => 'Alle'],
                        ['value' => '1', 'label' => 'Mit Startnummer'],
                        ['value' => '0', 'label' => 'Ohne Startnummer'],
                    ],
                    'apply' => static function (string $value): ?array {
                        if ($value === '1') {
                            return [
                                'sql' => '(t.startnummer IS NOT NULL AND t.startnummer <> 0)',
                                'params' => [],
                            ];
                        }

                        if ($value === '0') {
                            return [
                                'sql' => '(t.startnummer IS NULL OR t.startnummer = 0)',
                                'params' => [],
                            ];
                        }

                        return null;
                    },
                ],
            ],
        ],
        'teams' => [
            'label' => 'Teams',
            'filename' => 'teams',
            'from' => 'teams te',
            'default_sort_1' => 'name',
            'default_dir_1' => 'ASC',
            'default_sort_2' => 'id',
            'default_dir_2' => 'ASC',
            'default_columns' => [
                'id',
                'name',
                'created_at',
            ],
            'columns' => [
                'id' => [
                    'label' => 'ID',
                    'sql' => 'te.id',
                ],
                'name' => [
                    'label' => 'Name',
                    'sql' => 'te.name',
                ],
                'created_at' => [
                    'label' => 'Angelegt am',
                    'sql' => 'te.created_at',
                ],
            ],
            'filters' => [
                'search' => [
                    'label' => 'Teamsuche',
                    'type' => 'text',
                    'placeholder' => 'Teamname',
                    'default' => '',
                    'max_length' => 100,
                    'apply' => static function (string $value): ?array {
                        if ($value === '') {
                            return null;
                        }

                        return [
                            'sql' => 'te.name LIKE :f_teams_search',
                            'params' => [':f_teams_search' => '%' . db_escape_like($value) . '%'],
                        ];
                    },
                ],
            ],
        ],
        'start_numbers' => [
            'label' => 'Startnummern',
            'filename' => 'startnummern',
            'from' => '
                startnummern s
                LEFT JOIN teilnehmer t ON t.id = s.teilnehmer_id
                LEFT JOIN teams ts ON ts.id = s.team_id
                LEFT JOIN teams tp ON tp.id = t.team_id
            ',
            'default_sort_1' => 'nummer',
            'default_dir_1' => 'ASC',
            'default_sort_2' => 'status',
            'default_dir_2' => 'ASC',
            'default_columns' => [
                'nummer',
                'status',
                'reserviert_fuer',
                'teamname',
                'teilnehmer_code',
                'teilnehmer_vorname',
                'teilnehmer_nachname',
            ],
            'columns' => [
                'nummer' => [
                    'label' => 'Nummer',
                    'sql' => 's.nummer',
                ],
                'status' => [
                    'label' => 'Status',
                    'sql' => 's.status',
                ],
                'reserviert_fuer' => [
                    'label' => 'Reserviert für',
                    'sql' => 's.reserviert_fuer',
                ],
                'team_id' => [
                    'label' => 'Team-ID',
                    'sql' => 's.team_id',
                ],
                'teamname' => [
                    'label' => 'Team',
                    'sql' => "COALESCE(ts.name, tp.name, t.teamname, '')",
                ],
                'teilnehmer_id' => [
                    'label' => 'Teilnehmer-ID',
                    'sql' => 's.teilnehmer_id',
                ],
                'teilnehmer_code' => [
                    'label' => 'Teilnehmer-Code',
                    'sql' => 't.code',
                    'formatter' => static fn ($value): string => $value === null || $value === '' ? '' : registration_code_format((string)$value),
                ],
                'teilnehmer_vorname' => [
                    'label' => 'Teilnehmer Vorname',
                    'sql' => 't.vorname',
                ],
                'teilnehmer_nachname' => [
                    'label' => 'Teilnehmer Nachname',
                    'sql' => 't.nachname',
                ],
            ],
            'filters' => [
                'search' => [
                    'label' => 'Suche',
                    'type' => 'text',
                    'placeholder' => 'Nummer, Name, Code oder Reservierung',
                    'default' => '',
                    'max_length' => 100,
                    'apply' => static function (string $value): ?array {
                        if ($value === '') {
                            return null;
                        }

                        return [
                            'sql' => '(CAST(s.nummer AS CHAR) LIKE :f_numbers_search OR s.reserviert_fuer LIKE :f_numbers_search OR t.vorname LIKE :f_numbers_search OR t.nachname LIKE :f_numbers_search OR t.code LIKE :f_numbers_search)',
                            'params' => [':f_numbers_search' => '%' . db_escape_like($value) . '%'],
                        ];
                    },
                ],
                'status' => [
                    'label' => 'Status',
                    'type' => 'select',
                    'default' => '',
                    'options' => [
                        ['value' => '', 'label' => 'Alle'],
                        ['value' => 'frei', 'label' => 'Frei'],
                        ['value' => 'reserviert', 'label' => 'Reserviert'],
                        ['value' => 'vergeben', 'label' => 'Vergeben'],
                    ],
                    'apply' => static function (string $value): ?array {
                        if (!in_array($value, ['frei', 'reserviert', 'vergeben'], true)) {
                            return null;
                        }

                        return [
                            'sql' => 's.status = :f_numbers_status',
                            'params' => [':f_numbers_status' => $value],
                        ];
                    },
                ],
                'team' => [
                    'label' => 'Team',
                    'type' => 'select',
                    'default' => '',
                    'options' => export_build_team_filter_options($teamOptions),
                    'apply' => static function (string $value): ?array {
                        if ($value === '') {
                            return null;
                        }

                        if ($value === '__none__') {
                            return [
                                'sql' => '(s.team_id IS NULL OR s.team_id = 0) AND (t.team_id IS NULL OR t.team_id = 0)',
                                'params' => [],
                            ];
                        }

                        if (!ctype_digit($value)) {
                            return null;
                        }

                        return [
                            'sql' => '(s.team_id = :f_numbers_team OR t.team_id = :f_numbers_team)',
                            'params' => [':f_numbers_team' => (int)$value],
                        ];
                    },
                ],
                'zugewiesen' => [
                    'label' => 'Zugewiesen',
                    'type' => 'select',
                    'default' => '',
                    'options' => [
                        ['value' => '', 'label' => 'Alle'],
                        ['value' => '1', 'label' => 'Mit Teilnehmer'],
                        ['value' => '0', 'label' => 'Ohne Teilnehmer'],
                    ],
                    'apply' => static function (string $value): ?array {
                        if ($value === '1') {
                            return [
                                'sql' => 's.teilnehmer_id IS NOT NULL',
                                'params' => [],
                            ];
                        }

                        if ($value === '0') {
                            return [
                                'sql' => 's.teilnehmer_id IS NULL',
                                'params' => [],
                            ];
                        }

                        return null;
                    },
                ],
            ],
        ],
    ];
}

/**
 * @doc-function live_app.export.export_html
 * @doc-purpose Wandelt einen Rohwert HTML-sicher fuer die Exportansicht um.
 * @doc-param string $value Rohwert.
 * @doc-return string HTML-escaped Wert.
 *
 * @param string $value Rohwert.
 * @return string HTML-escaped Wert.
 */
function export_html(string $value): string
{
    // @doc-note SEC-17: Zentrale HTML-Ausgabe (ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5) verwenden.
    if (function_exists('escape')) {
        return escape($value);
    }
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/**
 * @doc-function live_app.export.export_csv_safe
 * @doc-purpose Neutralisiert CSV-Formeleinschleusung, indem Werte mit fuehrendem =, +, - oder @ entschaerft werden.
 * @doc-param string $value Rohwert fuer die CSV-Zelle.
 * @doc-return string Abgesicherter Wert ohne Formelinjektion.
 *
 * @param string $value Rohwert fuer die CSV-Zelle.
 * @return string Abgesicherter Wert ohne Formelinjektion.
 */
function export_csv_safe(string $value): string
{
    // @doc-note Zentrale, erweiterte CSV-Absicherung aus security_bootstrap.php verwenden (SEC-09).
    if (function_exists('app_csv_safe')) {
        return app_csv_safe($value);
    }

    if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
        return "'" . $value;
    }

    return $value;
}

/**
 * @doc-function live_app.export.export_format_value
 * @doc-purpose Formatiert einen Zellwert anhand der Spaltenkonfiguration und eines optionalen Formatters.
 * @doc-param array<string, mixed> $column Spaltenkonfiguration mit optionalem formatter.
 * @doc-param array<string, mixed> $row Datenzeile mit allen Rohwerten.
 * @doc-param string $key Schluessel der Spalte in der Datenzeile.
 * @doc-return string Formatierter Wert als String.
 *
 * @param array<string, mixed> $column Spaltenkonfiguration mit optionalem formatter.
 * @param array<string, mixed> $row Datenzeile mit allen Rohwerten.
 * @param string $key Schluessel der Spalte in der Datenzeile.
 * @return string Formatierter Wert als String.
 */
function export_format_value(array $column, array $row, string $key): string
{
    $value = $row[$key] ?? '';

    if (isset($column['formatter']) && is_callable($column['formatter'])) {
        return (string)call_user_func($column['formatter'], $value, $row);
    }

    if ($value === null) {
        return '';
    }

    return (string)$value;
}

/**
 * @doc-function live_app.export.export_pick_source
 * @doc-purpose Waehlt die angeforderte Datenquelle oder faellt auf die erste verfuegbare zurueck.
 * @doc-param array<string, array<string, mixed>> $sources Konfiguration aller verfuegbaren Datenquellen.
 * @doc-param string|null $requested Angeforderter Quellenschluessel oder null.
 * @doc-return string Gueltiger Quellenschluessel.
 *
 * @param array<string, array<string, mixed>> $sources Konfiguration aller verfuegbaren Datenquellen.
 * @param string|null $requested Angeforderter Quellenschluessel oder null.
 * @return string Gueltiger Quellenschluessel.
 */
function export_pick_source(array $sources, ?string $requested): string
{
    if ($requested !== null && isset($sources[$requested])) {
        return $requested;
    }

    return (string)array_key_first($sources);
}

/**
 * @doc-function live_app.export.export_pick_columns
 * @doc-purpose Ermittelt die gueltigen, deduplizierten und in Wunschreihenfolge sortierten Exportspalten.
 * @doc-param array<string, mixed> $source Konfiguration der gewaehlten Quelle.
 * @doc-param list<string> $requestedColumns Vom Benutzer angeforderte Spaltenschluessel.
 * @doc-param string|null $columnOrder Kommaseparierte Wunschreihenfolge oder null.
 * @doc-return list<string> Gueltige Spaltenschluessel in Ausgabereihenfolge.
 *
 * @param array<string, mixed> $source Konfiguration der gewaehlten Quelle.
 * @param list<string> $requestedColumns Vom Benutzer angeforderte Spaltenschluessel.
 * @param string|null $columnOrder Kommaseparierte Wunschreihenfolge oder null.
 * @return list<string> Gueltige Spaltenschluessel in Ausgabereihenfolge.
 */
function export_pick_columns(array $source, array $requestedColumns, ?string $columnOrder): array
{
    $allowed = array_keys($source['columns']);
    $requested = [];

    foreach ($requestedColumns as $columnKey) {
        if (in_array($columnKey, $allowed, true) && !in_array($columnKey, $requested, true)) {
            $requested[] = $columnKey;
        }
    }

    if ($requested === []) {
        $requested = $source['default_columns'];
    }

    $ordered = [];
    $orderKeys = array_filter(array_map('trim', explode(',', (string)$columnOrder)));
    foreach ($orderKeys as $columnKey) {
        if (in_array($columnKey, $requested, true) && !in_array($columnKey, $ordered, true)) {
            $ordered[] = $columnKey;
        }
    }

    foreach ($requested as $columnKey) {
        if (!in_array($columnKey, $ordered, true)) {
            $ordered[] = $columnKey;
        }
    }

    return $ordered;
}

/**
 * @doc-function live_app.export.export_pick_sort_field
 * @doc-purpose Waehlt ein gueltiges Sortierfeld der Quelle oder faellt auf den Standard-Schluessel zurueck.
 * @doc-param array<string, mixed> $source Konfiguration der gewaehlten Quelle.
 * @doc-param string|null $requested Angefordertes Sortierfeld oder null.
 * @doc-param string $fallbackKey Standard-Sortierfeld bei ungueltiger Angabe.
 * @doc-return string Gueltiger Spaltenschluessel fuer die Sortierung.
 *
 * @param array<string, mixed> $source Konfiguration der gewaehlten Quelle.
 * @param string|null $requested Angefordertes Sortierfeld oder null.
 * @param string $fallbackKey Standard-Sortierfeld bei ungueltiger Angabe.
 * @return string Gueltiger Spaltenschluessel fuer die Sortierung.
 */
function export_pick_sort_field(array $source, ?string $requested, string $fallbackKey): string
{
    $columns = $source['columns'];
    if ($requested !== null && $requested !== '' && isset($columns[$requested])) {
        return $requested;
    }

    return $fallbackKey;
}

/**
 * @doc-function live_app.export.export_pick_sort_direction
 * @doc-purpose Normalisiert die Sortierrichtung auf ASC oder DESC und nutzt sonst den Standardwert.
 * @doc-param string|null $requested Angeforderte Richtung oder null.
 * @doc-param string $fallback Standardrichtung bei ungueltiger Angabe.
 * @doc-return string 'ASC' oder 'DESC'.
 *
 * @param string|null $requested Angeforderte Richtung oder null.
 * @param string $fallback Standardrichtung bei ungueltiger Angabe.
 * @return string 'ASC' oder 'DESC'.
 */
function export_pick_sort_direction(?string $requested, string $fallback): string
{
    $value = strtoupper((string)$requested);
    if ($value === 'ASC' || $value === 'DESC') {
        return $value;
    }

    return $fallback;
}

/**
 * @doc-function live_app.export.export_pick_filters
 * @doc-purpose Bereinigt die angefragten Filterwerte durch Auswahlpruefung bzw. Laengenbegrenzung und liefert die aktiven Filter.
 * @doc-param array<string, mixed> $source Konfiguration der gewaehlten Quelle.
 * @doc-param array<string, mixed> $requestFilters Vom Benutzer uebergebene Filterwerte.
 * @doc-return array<string, string> Bereinigte Filterwerte je Filterschluessel.
 *
 * @param array<string, mixed> $source Konfiguration der gewaehlten Quelle.
 * @param array<string, mixed> $requestFilters Vom Benutzer uebergebene Filterwerte.
 * @return array<string, string> Bereinigte Filterwerte je Filterschluessel.
 */
function export_pick_filters(array $source, array $requestFilters): array
{
    $picked = [];
    $filters = $source['filters'] ?? [];

    foreach ($filters as $filterKey => $filter) {
        $value = isset($requestFilters[$filterKey]) ? trim((string)$requestFilters[$filterKey]) : (string)($filter['default'] ?? '');

        if (($filter['type'] ?? '') === 'select') {
            $allowedValues = array_map(
                static fn (array $option): string => (string)$option['value'],
                $filter['options'] ?? []
            );
            if (!in_array($value, $allowedValues, true)) {
                $value = (string)($filter['default'] ?? '');
            }
        } else {
            $maxLength = (int)($filter['max_length'] ?? 100);
            if ($maxLength > 0 && strlen($value) > $maxLength) {
                $value = substr($value, 0, $maxLength);
            }
        }

        $picked[$filterKey] = $value;
    }

    return $picked;
}

/**
 * @doc-function live_app.export.export_build_query
 * @doc-purpose Baut aus Quelle, Spalten, Filtern und Sortierung das parametrisierte SELECT-Statement.
 * @doc-param array<string, mixed> $source Konfiguration der gewaehlten Quelle.
 * @doc-param list<string> $selectedColumns Auszugebende Spaltenschluessel.
 * @doc-param array<string, string> $selectedFilters Aktive Filterwerte je Filterschluessel.
 * @doc-param string|null $sort1 Primaeres Sortierfeld oder null.
 * @doc-param string $dir1 Sortierrichtung des ersten Feldes.
 * @doc-param string|null $sort2 Sekundaeres Sortierfeld oder null.
 * @doc-param string $dir2 Sortierrichtung des zweiten Feldes.
 * @doc-param int|null $limit Optionale Zeilenbegrenzung.
 * @doc-return array{sql:string,params:array<string,mixed>} SQL-String und zugehoerige Parameter.
 *
 * @param array<string, mixed> $source Konfiguration der gewaehlten Quelle.
 * @param list<string> $selectedColumns Auszugebende Spaltenschluessel.
 * @param array<string, string> $selectedFilters Aktive Filterwerte je Filterschluessel.
 * @param string|null $sort1 Primaeres Sortierfeld oder null.
 * @param string $dir1 Sortierrichtung des ersten Feldes.
 * @param string|null $sort2 Sekundaeres Sortierfeld oder null.
 * @param string $dir2 Sortierrichtung des zweiten Feldes.
 * @param int|null $limit Optionale Zeilenbegrenzung.
 * @return array{sql:string,params:array<string,mixed>} SQL-String und zugehoerige Parameter.
 */
function export_build_query(array $source, array $selectedColumns, array $selectedFilters, ?string $sort1, string $dir1, ?string $sort2, string $dir2, ?int $limit = null): array
{
    $selectParts = [];
    foreach ($selectedColumns as $columnKey) {
        $column = $source['columns'][$columnKey];
        $selectParts[] = $column['sql'] . ' AS `' . $columnKey . '`';
    }

    $conditions = [];
    $params = [];
    foreach (($source['filters'] ?? []) as $filterKey => $filter) {
        $apply = $filter['apply'] ?? null;
        if (!is_callable($apply)) {
            continue;
        }

        $result = $apply((string)($selectedFilters[$filterKey] ?? ''));
        if (!is_array($result) || ($result['sql'] ?? '') === '') {
            continue;
        }

        $conditions[] = (string)$result['sql'];
        foreach (($result['params'] ?? []) as $paramName => $paramValue) {
            $params[(string)$paramName] = $paramValue;
        }
    }

    $orderParts = [];
    if ($sort1 !== null && isset($source['columns'][$sort1])) {
        $orderParts[] = $source['columns'][$sort1]['sql'] . ' ' . $dir1;
    }
    if ($sort2 !== null && $sort2 !== $sort1 && isset($source['columns'][$sort2])) {
        $orderParts[] = $source['columns'][$sort2]['sql'] . ' ' . $dir2;
    }

    $sql = "SELECT\n    " . implode(",\n    ", $selectParts) . "\nFROM " . trim((string)$source['from']);
    if ($conditions !== []) {
        $sql .= "\nWHERE " . implode("\n  AND ", $conditions);
    }
    if ($orderParts !== []) {
        $sql .= "\nORDER BY " . implode(', ', $orderParts);
    }
    if ($limit !== null) {
        $sql .= "\nLIMIT " . max(1, (int)$limit);
    }

    return [
        'sql' => $sql,
        'params' => $params,
    ];
}

/**
 * @doc-function live_app.export.export_execute_query
 * @doc-purpose Fuehrt die vorbereitete Exportabfrage aus und liefert das Ergebnisstatement.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array<string, mixed> $query Abfrage mit den Schluesseln sql und params.
 * @doc-return PDOStatement Ausgefuehrtes Statement zum Abrufen der Zeilen.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array<string, mixed> $query Abfrage mit den Schluesseln sql und params.
 * @return PDOStatement Ausgefuehrtes Statement zum Abrufen der Zeilen.
 */
function export_execute_query(PDO $pdo, array $query): PDOStatement
{
    $stmt = $pdo->prepare((string)$query['sql']);
    $stmt->execute($query['params'] ?? []);
    return $stmt;
}

$teamOptions = export_get_team_options($pdo);
$sources = export_get_sources($teamOptions);
$sourceKey = export_pick_source($sources, isset($_GET['source']) ? (string)$_GET['source'] : null);
$source = $sources[$sourceKey];
$selectedColumns = export_pick_columns(
    $source,
    array_values(array_filter((array)($_GET['columns'] ?? []), 'is_string')),
    isset($_GET['column_order']) ? (string)$_GET['column_order'] : null
);
$selectedFilters = export_pick_filters($source, (array)($_GET['filters'] ?? []));

$sort1 = export_pick_sort_field($source, isset($_GET['sort1']) ? (string)$_GET['sort1'] : null, (string)$source['default_sort_1']);
$dir1 = export_pick_sort_direction(isset($_GET['dir1']) ? (string)$_GET['dir1'] : null, (string)$source['default_dir_1']);

$sort2Raw = isset($_GET['sort2']) ? trim((string)$_GET['sort2']) : '';
$sort2 = $sort2Raw === '' ? null : export_pick_sort_field($source, $sort2Raw, (string)$source['default_sort_2']);
$dir2 = export_pick_sort_direction(isset($_GET['dir2']) ? (string)$_GET['dir2'] : null, (string)$source['default_dir_2']);

$action = isset($_GET['action']) ? (string)$_GET['action'] : '';
$previewRows = [];
$previewLimit = 50;
$errorMessage = '';
$assetBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$assetBase = $assetBase === '' ? '' : $assetBase;
$is_standalone = isset($_GET['standalone']) && (string)$_GET['standalone'] === '1';

if ($selectedColumns === []) {
    $errorMessage = 'Bitte mindestens eine Spalte auswählen.';
}

try {
    if ($errorMessage === '' && $action === 'export') {
        $query = export_build_query($source, $selectedColumns, $selectedFilters, $sort1, $dir1, $sort2, $dir2);
        $stmt = export_execute_query($pdo, $query);

        header('Content-Type: text/csv; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Content-Disposition: attachment; filename="' . $source['filename'] . '_' . date('Y-m-d_H-i') . '.csv"');

        $out = fopen('php://output', 'wb');
        fwrite($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

        $headerRow = [];
        foreach ($selectedColumns as $columnKey) {
            $headerRow[] = export_csv_safe((string)$source['columns'][$columnKey]['label']);
        }
        fputcsv($out, $headerRow, ';');

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $csvRow = [];
            foreach ($selectedColumns as $columnKey) {
                $csvRow[] = export_csv_safe(export_format_value($source['columns'][$columnKey], $row, $columnKey));
            }
            fputcsv($out, $csvRow, ';');
        }

        fclose($out);
        exit;
    }

    if ($errorMessage === '' && $action === 'preview') {
        $query = export_build_query($source, $selectedColumns, $selectedFilters, $sort1, $dir1, $sort2, $dir2, $previewLimit);
        $stmt = export_execute_query($pdo, $query);
        $previewRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
} catch (Throwable $e) {
    $errorMessage = 'Die Exportdaten konnten nicht geladen werden.';
}
?>
<!doctype html>
<html lang="de" data-theme="light">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Daten exportieren</title>
  <link rel="stylesheet" href="<?= export_html($assetBase . '/assets/style.css') ?>?v=<?= export_html(app_asset_version('assets/style.css')) ?>">
  <meta name="csrf-token" content="<?= export_html(csrf_token_get()) ?>">
  <?php echo user_prefs_island_html($pdo, $currentUser ?? null); ?>
  <script src="<?= export_html($assetBase . '/assets/theme-init.js') ?>?v=<?= export_html(app_asset_version('assets/theme-init.js')) ?>"></script>
  <link rel="stylesheet" href="<?= export_html($assetBase . '/assets/export.css') ?>?v=<?= export_html(app_asset_version('assets/export.css')) ?>">
</head>
<body>
  <div class="page">
    <div class="container">
      <div class="app-logo-bar">
        <picture>
          <source type="image/webp" srcset="<?= export_html($assetBase . '/assets/check_deck_logo.webp') ?> 1600w" sizes="(max-width: 360px) 120px, 240px">
          <img src="<?= export_html($assetBase . '/assets/check_deck_logo.jpg') ?>" alt="Check Deck – Dein Eventmanager" class="reg-logo" width="1600" height="893" decoding="async">
        </picture>
      </div>
      <header class="reg-header">
        <h1 class="reg-title">
          <span>Admin</span>
          <span>Daten exportieren</span>
          <span>CSV-Vorschau und Export</span>
        </h1>
      </header>

      <div class="page-shell<?php echo $is_standalone ? ' page-shell-standalone' : ''; ?>">
      <?php if (!$is_standalone): ?>
      <aside class="page-sidebar">
        <div class="panel sidebar-panel">
          <div class="sidebar-copy">
            <p class="sidebar-label">Export</p>
            <h2 class="sidebar-title">Daten exportieren</h2>
            <p class="sidebar-subtitle">Quelle wählen, filtern, Spalten zusammenstellen, Reihenfolge festlegen und die Vorschau direkt rechts prüfen.</p>
          </div>
          <div class="hint admin-session-info u-m-0" >
            <span>Angemeldet als: <strong><?= export_html($currentUsername) ?></strong></span>
            <span class="admin-session-badge"><?= export_html($currentRole) ?></span>
          </div>
          <div class="sidebar-links">
            <button type="button" class="btn btn-secondary" id="theme_toggle" aria-pressed="false" title="Wechselt zwischen hellem und dunklem Design">Dunkelmodus</button>
            <a class="btn btn-secondary" href="admin.php" title="Wechselt zur Admin-Oberfläche">Admin</a>
            <a class="btn btn-secondary" href="dokumentation.php" target="_blank" rel="noopener noreferrer" title="Öffnet die Projekt-Dokumentation in einem neuen Tab">Dokumentation</a>
            <?php if ($canDashboardPage): ?>
              <a class="btn btn-secondary" href="dashboard/dashboard.php" title="Öffnet das Live-Dashboard">Dashboard</a>
            <?php endif; ?>
            <?php if ($canNumbersPage): ?>
              <a class="btn btn-secondary" href="numbers.php" title="Öffnet die Startnummernverwaltung">Startnummern</a>
            <?php endif; ?>
            <form method="post" action="admin.php" class="u-inline"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>"><button type="submit" class="btn btn-secondary" title="Vom Datenexport abmelden">Abmelden</button></form>
          </div>
        </div>
      </aside>
      <?php endif; ?>
      <div class="page-main">
      <?php echo app_back_button('admin.php'); ?>
      <?php if ($errorMessage !== ''): ?>
        <div class="alert alert-error"><strong>Fehler:</strong> <?= export_html($errorMessage) ?></div>
      <?php endif; ?>

      <div class="layout">
      <form class="panel" method="get" action="export.php" id="export-form" data-default-columns="<?= export_html(implode(',', $source['default_columns'])) ?>">
        <h2>Export-Einstellungen</h2>

        <div class="field">
          <label for="source">Datenquelle</label>
          <select name="source" id="source">
            <?php foreach ($sources as $key => $config): ?>
              <option value="<?= export_html($key) ?>" <?= $key === $sourceKey ? 'selected' : '' ?>>
                <?= export_html((string)$config['label']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <small>Aktuell freigegeben: Teilnehmer, Teams und Startnummern.</small>
        </div>

        <?php if (($source['filters'] ?? []) !== []): ?>
          <div class="field">
            <fieldset>
              <legend>Filter</legend>
              <div class="filter-grid">
                <?php foreach ($source['filters'] as $filterKey => $filter): ?>
                  <div>
                    <label for="filter_<?= export_html($filterKey) ?>"><?= export_html((string)$filter['label']) ?></label>
                    <?php if (($filter['type'] ?? '') === 'select'): ?>
                      <select name="filters[<?= export_html($filterKey) ?>]" id="filter_<?= export_html($filterKey) ?>">
                        <?php foreach (($filter['options'] ?? []) as $option): ?>
                          <option value="<?= export_html((string)$option['value']) ?>" <?= ((string)$option['value'] === ($selectedFilters[$filterKey] ?? '')) ? 'selected' : '' ?>>
                            <?= export_html((string)$option['label']) ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    <?php else: ?>
                      <input
                        type="text"
                        name="filters[<?= export_html($filterKey) ?>]"
                        id="filter_<?= export_html($filterKey) ?>"
                        value="<?= export_html($selectedFilters[$filterKey] ?? '') ?>"
                        placeholder="<?= export_html((string)($filter['placeholder'] ?? '')) ?>"
                      >
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            </fieldset>
          </div>
        <?php endif; ?>

        <div class="field">
          <fieldset>
            <legend>Spalten auswählen</legend>
            <div class="inline-actions">
              <button class="btn" type="button" id="select-all-columns" title="Wählt alle verfügbaren Exportspalten aus">Alle auswählen</button>
              <button class="btn" type="button" id="reset-default-columns" title="Setzt die Spaltenauswahl auf die Standardwerte zurück">Standard</button>
            </div>
            <div class="checkbox-grid">
              <?php foreach ($source['columns'] as $columnKey => $column): ?>
                <label>
                  <input
                    type="checkbox"
                    name="columns[]"
                    value="<?= export_html($columnKey) ?>"
                    <?= in_array($columnKey, $selectedColumns, true) ? 'checked' : '' ?>
                  >
                  <span><?= export_html((string)$column['label']) ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          </fieldset>
        </div>

        <div class="field">
          <label>Ausgewählte Spalten-Reihenfolge</label>
          <small class="helper">Mit den Pfeilen legst du fest, in welcher Reihenfolge die Spalten in Vorschau und CSV erscheinen.</small>
          <input type="hidden" name="column_order" id="column_order" value="<?= export_html(implode(',', $selectedColumns)) ?>">
          <div class="selected-list" id="selected-columns"></div>
        </div>

        <div class="field">
          <label>Datensätze sortieren</label>
          <div class="sort-grid">
            <select name="sort1">
              <?php foreach ($source['columns'] as $columnKey => $column): ?>
                <option value="<?= export_html($columnKey) ?>" <?= $columnKey === $sort1 ? 'selected' : '' ?>>
                  <?= export_html((string)$column['label']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <select name="dir1">
              <option value="ASC" <?= $dir1 === 'ASC' ? 'selected' : '' ?>>Aufsteigend</option>
              <option value="DESC" <?= $dir1 === 'DESC' ? 'selected' : '' ?>>Absteigend</option>
            </select>
          </div>
          <div class="sort-grid">
            <select name="sort2">
              <option value="">Keine zweite Sortierung</option>
              <?php foreach ($source['columns'] as $columnKey => $column): ?>
                <option value="<?= export_html($columnKey) ?>" <?= $columnKey === $sort2 ? 'selected' : '' ?>>
                  <?= export_html((string)$column['label']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <select name="dir2">
              <option value="ASC" <?= $dir2 === 'ASC' ? 'selected' : '' ?>>Aufsteigend</option>
              <option value="DESC" <?= $dir2 === 'DESC' ? 'selected' : '' ?>>Absteigend</option>
            </select>
          </div>
        </div>

        <div class="actions">
          <a class="btn btn-secondary" href="export.php?source=<?= urlencode($sourceKey) ?>" title="Setzt alle Exporteinstellungen auf die Standardwerte zurück">Zurücksetzen</a>
          <button class="btn btn-yellow" type="submit" name="action" value="preview" title="Zeigt eine Vorschau der ausgewählten Spalten und Daten an">Vorschau laden</button>
          <button class="btn btn-primary" type="submit" name="action" value="export" title="Exportiert die Daten im CSV-Format mit den ausgewählten Spalten">CSV exportieren</button>
        </div>
      </form>

      <div class="panel">
        <h2>Vorschau</h2>
        <?php if ($action === 'preview' && $errorMessage === ''): ?>
          <div class="preview-meta">
            <?= count($previewRows) ?> Zeilen geladen<?php if (count($previewRows) === $previewLimit): ?>, Vorschau begrenzt auf <?= $previewLimit ?> Einträge<?php endif; ?>.
          </div>
          <?php if ($previewRows === []): ?>
            <p class="empty-state">Keine Datensätze für die aktuelle Auswahl und Filterung gefunden.</p>
          <?php else: ?>
            <div class="table-wrap">
              <table id="export_preview_table" data-resize-id="export_preview_table">
                <thead>
                  <tr>
                    <?php foreach ($selectedColumns as $columnKey): ?>
                      <th><?= export_html((string)$source['columns'][$columnKey]['label']) ?></th>
                    <?php endforeach; ?>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($previewRows as $row): ?>
                    <tr>
                      <?php foreach ($selectedColumns as $columnKey): ?>
                        <td><?= export_html(export_format_value($source['columns'][$columnKey], $row, $columnKey)) ?></td>
                      <?php endforeach; ?>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        <?php else: ?>
          <p class="empty-state">Noch keine Vorschau geladen. Wähle Quelle, Filter, Spalten und Sortierung und klicke dann auf <strong>Vorschau laden</strong>.</p>
        <?php endif; ?>
      </div>
      </div>
      </div>
    </div>
  </div>

  <script src="<?= export_html($assetBase . '/assets/theme-toggle.js') ?>?v=<?= export_html(app_asset_version('assets/theme-toggle.js')) ?>"></script>
  <script src="<?= export_html($assetBase . '/assets/app.js') ?>?v=<?= export_html(app_asset_version('assets/app.js')) ?>"></script>
  <script src="<?= export_html($assetBase . '/assets/export.js') ?>?v=<?= export_html(app_asset_version('assets/export.js')) ?>"></script>
  <?php echo bug_report_fab($pdo); ?>
</body>
</html>
