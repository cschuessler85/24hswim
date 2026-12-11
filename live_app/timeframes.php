<?php
/**
 * @doc-file
 * @doc-id live_app.timeframes
 * @doc-kind page-controller
 * @doc-purpose Pflegt Zeitfenster fuer spaetere Live-Auswertungen nach Abschnitt oder Schicht.
 * @doc-entry HTTP-Aufruf durch berechtigte Benutzer.
 * @doc-input Session, Berechtigungen, Formularwerte und Datenbank.
 * @doc-output HTML oder Aktionsantworten fuer Zeitfenster.
 * @doc-side-effects Legt Zeitfenster an, aendert sie oder deaktiviert sie.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/functions.php';

$current_user = auth_current_user($pdo);
$is_logged_in = $current_user !== null;
if (!$is_logged_in) {
    header('Location: admin.php');
    exit;
}
if (!auth_can($pdo, 'timeframes.manage')) {
    http_response_code(403);
    echo 'Zugriff verweigert.';
    exit;
}

$success_msg = '';
$error_msg = '';

if (isset($_GET['format']) && (string)$_GET['format'] === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $onlyActive = isset($_GET['active']) ? (string)$_GET['active'] !== '0' : true;
    $sql = 'SELECT id, name, start_at, end_at, active, sort_order FROM lane_timeframes';
    $params = [];
    if ($onlyActive) {
        $sql .= ' WHERE active = 1';
    }
    $sql .= ' ORDER BY sort_order ASC, start_at ASC, end_at ASC, id ASC';

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        echo json_encode(['success' => true, 'timeframes' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Zeitfenster konnten nicht geladen werden.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

/**
 * @doc-function live_app.timeframes.tf_dt_local_date
 * @doc-purpose Formatiert einen Datenbank-Zeitstempel als lokales Datum fuer Formularfelder.
 * @doc-param string|null $dbValue Datenbankwert oder null.
 * @doc-return string Datum im Format Y-m-d oder Leerstring.
 *
 * @param string|null $dbValue Datenbankwert oder null.
 * @return string Datum im Format Y-m-d oder Leerstring.
 */
function tf_dt_local_date(?string $dbValue): string
{
    if (!is_string($dbValue) || trim($dbValue) === '') {
        return '';
    }
    $ts = strtotime($dbValue);
    if ($ts === false) {
        return '';
    }
    return date('Y-m-d', $ts);
}

/**
 * @doc-function live_app.timeframes.tf_dt_local_time
 * @doc-purpose Formatiert einen Datenbank-Zeitstempel als lokale Uhrzeit fuer Formularfelder.
 * @doc-param string|null $dbValue Datenbankwert oder null.
 * @doc-return string Uhrzeit im Format H:i oder Leerstring.
 *
 * @param string|null $dbValue Datenbankwert oder null.
 * @return string Uhrzeit im Format H:i oder Leerstring.
 */
function tf_dt_local_time(?string $dbValue): string
{
    if (!is_string($dbValue) || trim($dbValue) === '') {
        return '';
    }
    $ts = strtotime($dbValue);
    if ($ts === false) {
        return '';
    }
    return date('H:i', $ts);
}

/**
 * @doc-function live_app.timeframes.tf_dt_display
 * @doc-purpose Formatiert einen Datenbank-Zeitstempel menschenlesbar fuer die Tabellenansicht.
 * @doc-param string|null $dbValue Datenbankwert oder null.
 * @doc-return string Datum im Format d.m.Y H:i, '-' bei leerem Wert oder Originalwert bei ungueltigem Datum.
 *
 * @param string|null $dbValue Datenbankwert oder null.
 * @return string Datum im Format d.m.Y H:i, '-' bei leerem Wert oder Originalwert bei ungueltigem Datum.
 */
function tf_dt_display(?string $dbValue): string
{
    if (!is_string($dbValue) || trim($dbValue) === '') {
        return '-';
    }
    $ts = strtotime($dbValue);
    if ($ts === false) {
        return $dbValue;
    }
    return date('d.m.Y H:i', $ts);
}

/**
 * @doc-function live_app.timeframes.tf_dt_db
 * @doc-purpose Setzt Datum und Uhrzeit zu einem internen Datenbank-Zeitstempel zusammen.
 * @doc-param string $dateValue Datumswert aus dem Formular.
 * @doc-param string $timeValue Uhrzeitwert aus dem Formular.
 * @doc-param bool $isEnd Kennzeichnet die Endzeit; dann wird die letzte Minute (:59) gesetzt.
 * @doc-return string|null Zeitstempel im Format Y-m-d H:i:s oder null bei fehlenden oder ungueltigen Werten.
 *
 * @param string $dateValue Datumswert aus dem Formular.
 * @param string $timeValue Uhrzeitwert aus dem Formular.
 * @param bool $isEnd Kennzeichnet die Endzeit; dann wird die letzte Minute (:59) gesetzt.
 * @return string|null Zeitstempel im Format Y-m-d H:i:s oder null bei fehlenden oder ungueltigen Werten.
 */
function tf_dt_db(string $dateValue, string $timeValue, bool $isEnd = false): ?string
{
    $dateValue = trim($dateValue);
    $timeValue = trim($timeValue);
    if ($dateValue === '' || $timeValue === '') {
        return null;
    }
    $ts = strtotime($dateValue . ' ' . $timeValue . ':00');
    if ($ts === false) {
        return null;
    }
    if ($isEnd) {
        $ts += 59;
    }
    return date('Y-m-d H:i:s', $ts);
}

/**
 * @doc-function live_app.timeframes.tf_escape
 * @doc-purpose Wandelt einen Rohwert HTML-sicher fuer die Zeitfensteransicht um.
 * @doc-param string $value Rohwert.
 * @doc-return string HTML-escaped Wert.
 *
 * @param string $value Rohwert.
 * @return string HTML-escaped Wert.
 */
function tf_escape(string $value): string
{
    // @doc-note SEC-17: Zentrale HTML-Ausgabe (ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5) verwenden.
    if (function_exists('escape')) {
        return escape($value);
    }
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/**
 * @doc-function live_app.timeframes.tf_row_overlap
 * @doc-purpose Ermittelt Paare sich ueberlappender aktiver Zeitfenster zur Konfliktanzeige.
 * @doc-param array $rows Liste der Zeitfenster-Zeilen.
 * @doc-return array Liste der ueberlappenden Paare aus je zwei Zeitfenster-Bereichen.
 *
 * @param array $rows Liste der Zeitfenster-Zeilen.
 * @return array Liste der ueberlappenden Paare aus je zwei Zeitfenster-Bereichen.
 */
function tf_row_overlap(array $rows): array
{
    $active = array_values(array_filter($rows, static function ($row): bool {
        return (int)($row['active'] ?? 0) === 1;
    }));
    $ranges = [];
    foreach ($active as $row) {
        $startTs = strtotime((string)($row['start_at'] ?? ''));
        $endTs = strtotime((string)($row['end_at'] ?? ''));
        if ($startTs === false || $endTs === false) {
            continue;
        }
        $ranges[] = [
            'id' => (int)($row['id'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
            'start' => $startTs,
            'end' => $endTs,
        ];
    }
    usort($ranges, static function (array $a, array $b): int {
        return ($a['start'] <=> $b['start']) ?: ($a['end'] <=> $b['end']);
    });

    $overlaps = [];
    for ($i = 0; $i < count($ranges); $i++) {
        for ($j = $i + 1; $j < count($ranges); $j++) {
            if ($ranges[$j]['start'] >= $ranges[$i]['end']) {
                break;
            }
            $overlaps[] = [$ranges[$i], $ranges[$j]];
        }
    }
    return $overlaps;
}

$edit_id = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$edit_row = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        $error_msg = 'Sicherheitsprüfung fehlgeschlagen. Bitte erneut versuchen.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            $start_at = tf_dt_db((string)($_POST['start_date'] ?? ''), (string)($_POST['start_time'] ?? ''));
            $end_at = tf_dt_db((string)($_POST['end_date'] ?? ''), (string)($_POST['end_time'] ?? ''), true);
            $active = isset($_POST['active']) ? 1 : 0;
            $sort_order = (int)($_POST['sort_order'] ?? 0);

            if ($name === '' || mb_strlen($name) > 100) {
                $error_msg = 'Bitte einen Namen (max. 100 Zeichen) angeben.';
            } elseif ($start_at === null || $end_at === null) {
                $error_msg = 'Bitte Start und Ende gültig angeben.';
            } elseif (strtotime($start_at) === false || strtotime($end_at) === false || strtotime($start_at) >= strtotime($end_at)) {
                $error_msg = 'Start muss vor Ende liegen.';
            } else {
                try {
                    if ($id > 0) {
                        $stmt = $pdo->prepare('UPDATE lane_timeframes SET name = ?, start_at = ?, end_at = ?, active = ?, sort_order = ? WHERE id = ?');
                        $stmt->execute([$name, $start_at, $end_at, $active, $sort_order, $id]);
                        $success_msg = 'Zeitfenster gespeichert.';
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO lane_timeframes (name, start_at, end_at, active, sort_order) VALUES (?, ?, ?, ?, ?)');
                        $stmt->execute([$name, $start_at, $end_at, $active, $sort_order]);
                        $success_msg = 'Zeitfenster angelegt.';
                    }
                    $edit_id = 0;
                } catch (Throwable $e) {
                    $error_msg = 'Speichern fehlgeschlagen.';
                }
            }
        } elseif ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                $error_msg = 'Ungültige ID.';
            } else {
                try {
                    $stmt = $pdo->prepare('DELETE FROM lane_timeframes WHERE id = ? LIMIT 1');
                    $stmt->execute([$id]);
                    $success_msg = 'Zeitfenster gelöscht.';
                    if ($edit_id === $id) {
                        $edit_id = 0;
                    }
                } catch (Throwable $e) {
                    $error_msg = 'Löschen fehlgeschlagen.';
                }
            }
        } elseif ($action === 'toggle') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                $error_msg = 'Ungültige ID.';
            } else {
                try {
                    $stmt = $pdo->prepare('UPDATE lane_timeframes SET active = CASE WHEN active = 1 THEN 0 ELSE 1 END WHERE id = ?');
                    $stmt->execute([$id]);
                    $success_msg = 'Status aktualisiert.';
                } catch (Throwable $e) {
                    $error_msg = 'Aktualisieren fehlgeschlagen.';
                }
            }
        }
    }
}

try {
    $stmt = $pdo->query('SELECT id, name, start_at, end_at, active, sort_order, created_at, updated_at FROM lane_timeframes ORDER BY active DESC, sort_order ASC, start_at ASC, end_at ASC, id ASC');
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $rows = [];
    if ($error_msg === '') {
        $error_msg = 'Zeitfenster konnten nicht geladen werden.';
    }
}

if ($edit_id > 0) {
    foreach ($rows as $row) {
        if ((int)$row['id'] === $edit_id) {
            $edit_row = $row;
            break;
        }
    }
}

$overlaps = tf_row_overlap($rows);
$assetBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$assetBase = $assetBase === '' ? '' : $assetBase;
$current_username = (string)($current_user['username'] ?? ($_SESSION['username'] ?? 'Admin'));
$current_role = (string)($current_user['role'] ?? ($_SESSION['role'] ?? 'admin'));
$active_count = 0;
foreach ($rows as $row) {
    if ((int)($row['active'] ?? 0) === 1) {
        $active_count++;
    }
}
$can_dashboard_page = auth_can($pdo, 'participants.read');
$can_numbers_page = auth_can($pdo, 'numbers.read');
$can_export_page = auth_can($pdo, 'exports.participants');
$is_standalone = isset($_GET['standalone']) && (string)$_GET['standalone'] === '1';

?>
<!DOCTYPE html>
<html lang="de" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Zeitfenster verwalten</title>
    <link rel="stylesheet" href="<?php echo tf_escape($assetBase . '/assets/style.css'); ?>?v=<?php echo tf_escape(app_asset_version('assets/style.css')); ?>">
    <meta name="csrf-token" content="<?php echo tf_escape(csrf_token_get()); ?>">
    <?php echo user_prefs_island_html($pdo, $current_user ?? null); ?>
    <script src="<?php echo tf_escape($assetBase . '/assets/theme-init.js'); ?>?v=<?php echo tf_escape(app_asset_version('assets/theme-init.js')); ?>"></script>
    <link rel="stylesheet" href="<?php echo tf_escape($assetBase . '/assets/timeframes.css'); ?>?v=<?php echo tf_escape(app_asset_version('assets/timeframes.css')); ?>">
</head>
<body class="admin-page">
<div class="page">
    <div class="container">
        <div class="app-logo-bar">
            <picture>
                <source type="image/webp" srcset="<?php echo tf_escape($assetBase . '/assets/check_deck_logo.webp'); ?> 1600w" sizes="(max-width: 360px) 120px, 240px" />
                <img src="<?php echo tf_escape($assetBase . '/assets/check_deck_logo.jpg'); ?>" alt="Check Deck – Dein Eventmanager" class="reg-logo" width="1600" height="893" decoding="async" />
            </picture>
        </div>
        <header class="reg-header">
            <h1 class="reg-title">
                <span>Admin</span>
                <span><?php echo escape(EVENT_NAME); ?></span>
                <span>Zeitfenster und Bahnen-Zuordnung</span>
            </h1>
        </header>

        <div class="page-shell<?php echo $is_standalone ? ' page-shell-standalone' : ''; ?>">
            <?php if (!$is_standalone): ?>
            <aside class="page-sidebar">
                <div class="panel sidebar-panel">
                    <div class="sidebar-copy">
                        <p class="sidebar-label">Zeitfenster</p>
                        <h2 class="sidebar-title">Zeitfenster verwalten</h2>
                        <p class="sidebar-subtitle">Status, Navigation und Kernaktionen bleiben links sichtbar, während Formular und Tabelle rechts bearbeitet werden.</p>
                    </div>
                    <div class="admin-session-info">
                        <span>Angemeldet als: <strong><?php echo tf_escape($current_username); ?></strong></span>
                        <span class="admin-session-badge"><?php echo tf_escape($current_role); ?></span>
                        <span class="admin-session-stat"><?php echo (int)count($rows); ?> Zeitfenster</span>
                        <span class="admin-session-stat"><?php echo (int)$active_count; ?> aktiv</span>
                        <span class="admin-session-stat"><?php echo (int)count($overlaps); ?> Konflikte</span>
                    </div>
                    <div class="sidebar-links">
                        <button type="button" class="btn btn-secondary" id="theme_toggle" aria-pressed="false" title="Wechselt zwischen hellem und dunklem Design">Dunkelmodus</button>
                        <a class="btn btn-yellow" href="timeframes.php?format=json" title="Exportiert alle Zeitfenster als JSON">JSON exportieren</a>
                        <a class="btn btn-secondary" href="admin.php" title="Wechselt zur Admin-Oberfläche">Admin</a>
                        <a class="btn btn-secondary" href="dokumentation.php" target="_blank" rel="noopener noreferrer" title="Öffnet die Projekt-Dokumentation in einem neuen Tab">Dokumentation</a>
                        <?php if ($can_dashboard_page): ?>
                            <a class="btn btn-secondary" href="dashboard/dashboard.php" title="Öffnet das Live-Dashboard">Dashboard</a>
                        <?php endif; ?>
                        <?php if ($can_numbers_page): ?>
                            <a class="btn btn-secondary" href="numbers.php" title="Öffnet die Startnummernverwaltung">Startnummern</a>
                        <?php endif; ?>
                        <?php if ($can_export_page): ?>
                            <a class="btn btn-secondary" href="export.php" title="Öffnet den Datenexport">Datenexport</a>
                        <?php endif; ?>
                        <form method="post" action="admin.php" class="u-inline"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>"><button type="submit" class="btn btn-secondary" title="Von der Zeitfensterverwaltung abmelden">Abmelden</button></form>
                    </div>
                </div>
            </aside>
            <?php endif; ?>

            <div class="page-main">
                <?php echo app_back_button('admin.php'); ?>
                <?php if ($success_msg !== ''): ?>
                    <div class="alert alert-success"><strong>Erfolg:</strong> <?php echo tf_escape($success_msg); ?></div>
                <?php endif; ?>
                <?php if ($error_msg !== ''): ?>
                    <div class="alert alert-error"><strong>Fehler:</strong> <?php echo tf_escape($error_msg); ?></div>
                <?php endif; ?>
                <?php if (count($overlaps) > 0): ?>
                    <div class="alert alert-warn">
                        <strong>Hinweis:</strong> Es gibt überlappende aktive Zeitfenster. Bei der Kategorisierung zählt das erste passende Zeitfenster nach Sortierung.
                    </div>
                <?php endif; ?>

        <div class="layout">
            <div class="panel">
                <h2><?php echo $edit_row ? 'Zeitfenster bearbeiten' : 'Neues Zeitfenster'; ?></h2>
                <p class="panel-note">Start und Ende werden minutengenau eingegeben. Endzeiten speichert das System intern immer auf :59, damit die volle letzte Minute in Auswertungen erhalten bleibt. Die Sortierung legt die Priorität fest, falls sich Zeitfenster überschneiden.</p>
                <form class="timeframe-form" method="post" action="timeframes.php<?php echo $edit_row ? ('?edit=' . (int)$edit_row['id']) : ''; ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo tf_escape(csrf_token_get()); ?>">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?php echo tf_escape((string)($edit_row['id'] ?? '0')); ?>">

                    <div class="field">
                        <label for="tf_name">Name</label>
                        <input id="tf_name" name="name" type="text" maxlength="100" required value="<?php echo tf_escape((string)($edit_row['name'] ?? '')); ?>" placeholder="z. B. Nacht, Morgen, Finale">
                    </div>

                    <div class="schedule-grid">
                        <section class="schedule-card" aria-labelledby="tf_start_heading">
                            <h3 id="tf_start_heading">Start</h3>
                            <div class="schedule-fields">
                                <div class="field">
                                    <label for="tf_start_date">Datum</label>
                                    <input id="tf_start_date" name="start_date" type="date" required value="<?php echo tf_escape(tf_dt_local_date($edit_row['start_at'] ?? null)); ?>">
                                </div>
                                <div class="field">
                                    <label for="tf_start_time">Uhrzeit</label>
                                    <input id="tf_start_time" name="start_time" type="time" step="60" required value="<?php echo tf_escape(tf_dt_local_time($edit_row['start_at'] ?? null)); ?>">
                                </div>
                            </div>
                        </section>

                        <section class="schedule-card" aria-labelledby="tf_end_heading">
                            <h3 id="tf_end_heading">Ende</h3>
                            <div class="schedule-fields">
                                <div class="field">
                                    <label for="tf_end_date">Datum</label>
                                    <input id="tf_end_date" name="end_date" type="date" required value="<?php echo tf_escape(tf_dt_local_date($edit_row['end_at'] ?? null)); ?>">
                                </div>
                                <div class="field">
                                    <label for="tf_end_time">Uhrzeit</label>
                                    <input id="tf_end_time" name="end_time" type="time" step="60" required value="<?php echo tf_escape(tf_dt_local_time($edit_row['end_at'] ?? null)); ?>">
                                </div>
                            </div>
                        </section>
                    </div>

                    <div class="meta-grid">
                        <div class="field">
                            <label for="tf_sort">Sortierung</label>
                            <input id="tf_sort" name="sort_order" type="number" step="1" value="<?php echo tf_escape((string)($edit_row['sort_order'] ?? '0')); ?>">
                        </div>
                        <div class="field field-check">
                            <span class="field-caption">Status</span>
                            <label class="check-row">
                                <input type="checkbox" name="active" <?php echo ((int)($edit_row['active'] ?? 1) === 1) ? 'checked' : ''; ?>>
                                <span>Aktiv</span>
                            </label>
                        </div>
                        <div class="field field-submit">
                            <button class="btn btn-primary" type="submit" title="Speichert das Zeitfenster mit den eingegebenen Daten"><?php echo $edit_row ? 'Speichern' : 'Anlegen'; ?></button>
                        </div>
                    </div>

                    <?php if ($edit_row): ?>
                        <div class="actions">
                            <a class="btn btn-secondary" href="timeframes.php" title="Verwirft die Änderungen und kehrt zur Übersicht zurück">Abbrechen</a>
                            <button class="btn btn-yellow" type="submit" name="action" value="delete" data-confirm="Zeitfenster wirklich löschen?" formaction="timeframes.php" title="Löscht dieses Zeitfenster dauerhaft (mit Bestätigung)">Löschen</button>
                        </div>
                    <?php endif; ?>
                </form>
            </div>

            <div class="panel">
                <div class="table-panel-head">
                    <div>
                        <h2>Vorhandene Zeitfenster</h2>
                        <p class="panel-note">Die Tabelle nutzt dieselben kompakten Steuerelemente wie die übrigen Admin-Seiten.</p>
                    </div>
                    <p class="table-summary" id="timeframes_visible_count"><?php echo (int)count($rows); ?> / <?php echo (int)count($rows); ?> sichtbar</p>
                </div>

                <?php if (count($rows) === 0): ?>
                    <p class="empty-state">Noch keine Zeitfenster angelegt.</p>
                <?php else: ?>
                    <div class="table-tools">
                        <div class="field table-tool-grow u-m-0" >
                            <label for="timeframes_filter">Tabelle filtern</label>
                            <input id="timeframes_filter" type="text" placeholder="Name, Datum, Status oder Sortierung durchsuchen">
                        </div>
                        <details class="table-column-picker">
                            <summary class="btn btn-secondary">Spalten</summary>
                            <div class="table-column-options">
                                <label class="table-column-option">
                                    <input type="checkbox" data-column-toggle="start" checked>
                                    <span>Start</span>
                                </label>
                                <label class="table-column-option">
                                    <input type="checkbox" data-column-toggle="end" checked>
                                    <span>Ende</span>
                                </label>
                                <label class="table-column-option">
                                    <input type="checkbox" data-column-toggle="status" checked>
                                    <span>Status</span>
                                </label>
                                <label class="table-column-option">
                                    <input type="checkbox" data-column-toggle="sort" checked>
                                    <span>Sortierung</span>
                                </label>
                            </div>
                        </details>
                    </div>

                    <div class="table-wrap">
                        <table class="data-table timeframe-table" id="timeframes_table" data-table-managed="external">
                            <colgroup>
                                <col data-col-key="name" class="tf-col-w220">
                                <col data-col-key="start" class="tf-col-w170">
                                <col data-col-key="end" class="tf-col-w170">
                                <col data-col-key="status" class="tf-col-w120">
                                <col data-col-key="sort" class="tf-col-w110">
                                <col data-col-key="actions" class="tf-col-w280">
                            </colgroup>
                            <thead>
                            <tr>
                                <th data-col-key="name">Name<span class="col-resize-handle" data-resize-col="name" aria-hidden="true"></span></th>
                                <th data-col-key="start">Start<span class="col-resize-handle" data-resize-col="start" aria-hidden="true"></span></th>
                                <th data-col-key="end">Ende<span class="col-resize-handle" data-resize-col="end" aria-hidden="true"></span></th>
                                <th data-col-key="status">Status<span class="col-resize-handle" data-resize-col="status" aria-hidden="true"></span></th>
                                <th data-col-key="sort" class="nowrap">Sortierung<span class="col-resize-handle" data-resize-col="sort" aria-hidden="true"></span></th>
                                <th data-col-key="actions" class="nowrap">Aktionen</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td class="nowrap"><strong><?php echo tf_escape((string)$row['name']); ?></strong></td>
                                    <td class="nowrap"><?php echo tf_escape(tf_dt_display((string)$row['start_at'])); ?></td>
                                    <td class="nowrap"><?php echo tf_escape(tf_dt_display((string)$row['end_at'])); ?></td>
                                    <td>
                                        <?php if ((int)$row['active'] === 1): ?>
                                            <span class="tag tag-on">aktiv</span>
                                        <?php else: ?>
                                            <span class="tag tag-off">inaktiv</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="nowrap"><?php echo tf_escape((string)$row['sort_order']); ?></td>
                                    <td>
                                        <div class="timeframe-actions">
                                            <a class="btn btn-small btn-secondary" href="timeframes.php?edit=<?php echo (int)$row['id']; ?>" title="Öffnet dieses Zeitfenster zur Bearbeitung">Bearbeiten</a>
                                            <form method="post" action="timeframes.php" class="u-inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo tf_escape(csrf_token_get()); ?>">
                                                <input type="hidden" name="action" value="toggle">
                                                <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                                <button class="btn btn-small btn-primary" type="submit" title="<?php echo ((int)$row['active'] === 1) ? 'Deaktiviert dieses Zeitfenster' : 'Aktiviert dieses Zeitfenster'; ?>"><?php echo ((int)$row['active'] === 1) ? 'Deaktivieren' : 'Aktivieren'; ?></button>
                                            </form>
                                            <form method="post" action="timeframes.php" class="u-inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo tf_escape(csrf_token_get()); ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                                <button class="btn btn-small btn-yellow" type="submit" data-confirm="Zeitfenster wirklich löschen?" title="Löscht dieses Zeitfenster dauerhaft">Löschen</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="empty-state" id="timeframes_table_empty" hidden>Kein Zeitfenster passt zum aktuellen Filter.</p>
                <?php endif; ?>
            </div>
        </div>
            </div>
        </div>
    </div>
</div>
<script src="<?php echo tf_escape($assetBase . '/assets/theme-toggle.js'); ?>?v=<?php echo tf_escape(app_asset_version('assets/theme-toggle.js')); ?>"></script>
<script src="<?php echo tf_escape($assetBase . '/assets/timeframes.js'); ?>?v=<?php echo tf_escape(app_asset_version('assets/timeframes.js')); ?>"></script>
<script src="<?php echo tf_escape($assetBase . '/assets/app.js'); ?>?v=<?php echo tf_escape(app_asset_version('assets/app.js')); ?>"></script>
<?php echo bug_report_fab($pdo); ?>
</body>
</html>
