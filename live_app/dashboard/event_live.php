<?php
/**
 * @doc-file
 * @doc-id live_app.dashboard.event_live
 * @doc-kind page-controller
 * @doc-purpose Rendert die interne Live-Eventansicht fuer aktuelle Schwimmdaten und Highlights.
 * @doc-entry HTTP-Aufruf der Live-Dashboard-Seite.
 * @doc-input Live-Datenquellen, Hilfsfunktionen und Anzeigeparameter.
 * @doc-output HTML-Liveansicht fuer Eventbetrieb.
 * @doc-side-effects Liest Live-Daten und rendert fortlaufend aktualisierbare Inhalte.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/functions.php';

if (!auth_can($pdo, 'participants.read')) {
    http_response_code(403);
    echo 'Zugriff verweigert.';
    exit;
}

$scriptPath = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
$dir = rtrim(str_replace('\\', '/', dirname($scriptPath)), '/');
$rootBase = rtrim(str_replace('\\', '/', dirname($dir)), '/');
if ($rootBase === '/') {
    $rootBase = '';
}
$selfHref = basename($scriptPath) ?: 'event_live.php';
$isStandalone = isset($_GET['standalone']) && (string)$_GET['standalone'] === '1';

$data = event_live_load_overview($pdo);

// @doc-note SEC-11: Datensparsamkeit - die vollstaendigen Personenlisten (toplists.*_full) liefert der
//           Kiosk nur an Rollen mit dem eigenen Recht 'participants.read_full' aus. Ohne dieses Recht
//           werden die Volllisten vor der HTML-/JSON-Ausgabe entfernt.
if (!auth_can($pdo, 'participants.read_full') && isset($data['toplists']) && is_array($data['toplists'])) {
    foreach (array_keys($data['toplists']) as $toplistKey) {
        if (str_ends_with((string)$toplistKey, '_full')) {
            unset($data['toplists'][$toplistKey]);
        }
    }
}

if (isset($_GET['format']) && (string)$_GET['format'] === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
?>
<!doctype html>
<html lang="de" data-theme="dark" data-theme-scope="event">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Event Live Kiosk</title>
    <script src="<?php echo escape($rootBase . '/assets/theme-init.js'); ?>?v=<?php echo escape(app_asset_version('assets/theme-init.js')); ?>"></script>
    <link rel="stylesheet" href="<?php echo escape($rootBase . '/assets/event_live.css'); ?>?v=<?php echo escape(app_asset_version('assets/event_live.css')); ?>">
</head>
<body>
    <div class="page<?php echo $isStandalone ? ' is-standalone' : ''; ?>" id="eventLiveRoot" data-endpoint="<?php echo escape($selfHref . '?format=json'); ?>" data-initial="<?php echo escape((string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?>">
        <?php if (!$isStandalone): ?>
        <?php echo app_back_button($rootBase . '/admin.php'); ?>
        <section class="toolbar">
            <div class="toolbar-title">
                <picture>
                    <source type="image/webp" srcset="<?php echo escape($rootBase . '/assets/check_deck_logo.webp'); ?> 1600w" sizes="240px" />
                    <img src="<?php echo escape($rootBase . '/assets/check_deck_logo.jpg'); ?>" alt="Check Deck – Dein Eventmanager" class="reg-logo reg-logo--top" width="1600" height="893" decoding="async" />
                </picture>
                <div class="eyebrow">
                    <span class="live-dot" id="liveDot"></span>
                    <span>Event Live Kiosk</span>
                </div>
                <h1>Rotierendes Vollbild-Dashboard</h1>
                <p class="toolbar-subtitle">
                    Rankings, Zeitfenster und Funfacts direkt aus der externen Event-SQL.
                </p>
                <div class="toolbar-meta">
                    <div class="chip"><strong>Quelle</strong><span id="metaSourceMode">—</span></div>
                    <div class="chip"><strong>Pfad</strong><span id="metaPath">—</span></div>
                    <div class="chip"><strong>Pool</strong><span id="metaPool">—</span></div>
                    <div class="chip"><strong>Letzter Klick</strong><span id="metaLastAdd">—</span></div>
                    <div class="chip"><strong>Aktualisiert</strong><span id="metaLoadedAt">—</span></div>
                </div>
                <div id="errorBox" class="error-box" hidden></div>
            </div>

            <div class="toolbar-actions">
                <select id="rotationSelect" class="select" aria-label="Rotationsintervall">
                    <option value="5">Rotation: 5s</option>
                    <option value="8">Rotation: 8s</option>
                    <option value="10">Rotation: 10s</option>
                    <option value="15">Rotation: 15s</option>
                </select>
                <button class="btn btn-secondary" type="button" id="toggleRotation">Rotation: an</button>
                <button class="btn btn-secondary" type="button" id="toggleEndless">Endlos: aus</button>
                <button class="btn btn-secondary" type="button" id="toggleRefresh">Auto-Refresh: an</button>
                <button class="btn btn-secondary" type="button" id="themeToggle">Hellmodus</button>
                <button class="btn btn-primary" type="button" id="reloadNow">Jetzt aktualisieren</button>
                <button class="btn btn-secondary" type="button" id="fullscreenBtn">Vollbild</button>
                <a class="btn btn-secondary" href="<?php echo escape($rootBase . '/admin.php'); ?>">Admin</a>
                <a class="btn btn-secondary" href="<?php echo escape($rootBase . '/dokumentation.php'); ?>" target="_blank" rel="noopener noreferrer">Dokumentation</a>
            </div>
            <details class="settings-panel">
                <summary>Tabellen und Spalten konfigurieren</summary>
                <div class="settings-grid">
                    <div class="settings-group">
                        <h3>Presets</h3>
                        <div class="preset-grid" id="presetOptions">
                            <button class="btn btn-secondary preset-btn" type="button" data-preset="publikum">Publikum</button>
                            <button class="btn btn-secondary preset-btn" type="button" data-preset="teams_all">Alle Teams</button>
                            <button class="btn btn-secondary preset-btn" type="button" data-preset="swimmers_all">Alle Schwimmer</button>
                            <button class="btn btn-secondary preset-btn" type="button" data-preset="kids">Kinderwertung</button>
                        </div>
                    </div>
                    <div class="settings-group">
                        <h3>Slides</h3>
                        <div class="settings-options" id="slideOptions"></div>
                    </div>
                    <div class="settings-group">
                        <h3>Schwimmer-Spalten</h3>
                        <div class="settings-options" id="swimmerColumnOptions"></div>
                    </div>
                    <div class="settings-group">
                        <h3>Team-Spalten</h3>
                        <div class="settings-options" id="teamColumnOptions"></div>
                    </div>
                    <div class="settings-group">
                        <h3>Zeitfenster-Spalten</h3>
                        <div class="settings-options" id="timeframeColumnOptions"></div>
                    </div>
                </div>
            </details>
        </section>
        <?php endif; ?>

        <main class="viewport">
            <section class="slide">
                <div class="slide-head">
                    <div>
                        <h2 class="slide-title" id="slideTitle">—</h2>
                        <p class="slide-subtitle" id="slideSubtitle">—</p>
                    </div>
                    <div class="slide-counter" id="slideCounter">1 / 1</div>
                </div>
                <div class="content" id="slideBody"></div>
            </section>
        </main>
    </div>

    <script src="<?php echo escape($rootBase . '/assets/event_live.js'); ?>?v=<?php echo escape(app_asset_version('assets/event_live.js')); ?>"></script>
<?php echo bug_report_fab($pdo); ?>
</body>
</html>
