<?php
/**
 * @doc-file
 * @doc-id live_app.dashboard.json_live
 * @doc-kind api-endpoint
 * @doc-purpose Liefert strukturierte Live-Daten fuer Dashboards und andere Frontends.
 * @doc-entry HTTP-Aufruf durch Frontend oder Monitoring.
 * @doc-input Datenbank, MySQL-Livequellen und Hilfsfunktionen.
 * @doc-output JSON-Nutzdaten fuer Live-Anzeigen.
 * @doc-side-effects Liest Live-Datenquellen und sendet JSON mit HTTP-Headern.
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

$data = live_load_overview($pdo);

// @doc-note SEC-11: Datensparsamkeit - die vollstaendigen Personenlisten (toplists.*_full) werden nur
//           an Rollen mit dem eigenen Recht 'participants.read_full' UND nur auf ausdrueckliche
//           Anforderung (?full=1) ausgeliefert. Ohne dieses Recht entfallen die vollstaendigen
//           Namenslisten immer; der Endpunkt rendert dann ausschliesslich die Top-10/-25-Listen.
$canReadFull = auth_can($pdo, 'participants.read_full');
$wantsFull = isset($_GET['full']) && (string)$_GET['full'] === '1';
if (!($canReadFull && $wantsFull) && isset($data['toplists']) && is_array($data['toplists'])) {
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

/**
 * @doc-function live_app.dashboard.json_live.json_live_html
 * @doc-purpose Wandelt einen Wert HTML-sicher fuer die Live-Ausgabe um.
 * @doc-param string $value Rohwert.
 * @doc-return string HTML-escaped Wert.
 *
 * @param string $value Rohwert.
 * @return string HTML-escaped Wert.
 */
function json_live_html(string $value): string
{
    // @doc-note SEC-17: Zentrale HTML-Ausgabe (ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5) verwenden.
    if (function_exists('escape')) {
        return escape($value);
    }
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>JSON Live-Übersicht</title>
    <link rel="stylesheet" href="<?php echo json_live_html($rootBase . '/assets/json_live.css'); ?>?v=<?php echo json_live_html(app_asset_version('assets/json_live.css')); ?>">
</head>
<body>
    <div class="page" id="jsonLiveRoot" data-initial="<?php echo json_live_html((string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?>">
        <section class="hero">
            <div class="hero-top">
                <div>
                    <div class="eyebrow">
                        <span class="live-dot" id="liveDot"></span>
                        <span>Live-Modus</span>
                    </div>
                    <h1>Animierte Live-Übersicht für deine Live-Daten</h1>
                    <p>
                        Diese Seite liest die Live-Daten aus den LaneCounter-Tabellen der gemeinsamen Datenbank,
                        berechnet automatisch wichtige Kennzahlen und aktualisiert die Anzeige per Auto-Refresh.
                    </p>
                </div>
                <div class="actions">
                    <button class="btn btn-secondary" type="button" id="toggleRefresh">Auto-Refresh: an</button>
                    <button class="btn btn-primary" type="button" id="reloadNow">Jetzt aktualisieren</button>
                    <a class="btn btn-yellow" href="<?php echo json_live_html($rootBase . '/admin.php'); ?>">Admin</a>
                </div>
            </div>
            <div class="hero-meta">
                <div class="chip"><span class="label">Quelle</span><span id="metaSource">—</span></div>
                <div class="chip"><span class="label">Datei aktualisiert</span><span id="metaFileUpdated">—</span></div>
                <div class="chip"><span class="label">Seite aktualisiert</span><span id="metaLoadedAt">—</span></div>
                <div class="chip file"><span class="label">Pfad</span><span id="metaPath">—</span></div>
            </div>
            <div id="errorBox" class="error" hidden></div>
        </section>

        <section class="kpi-grid">
            <article class="kpi-card">
                <div class="kpi-label">Registrierte Schwimmer</div>
                <div class="kpi-value" data-kpi="registered">0</div>
                <div class="kpi-note" id="kpiRegisteredNote">—</div>
            </article>
            <article class="kpi-card">
                <div class="kpi-label">Aktiv gemeldet</div>
                <div class="kpi-value" data-kpi="active">0</div>
                <div class="kpi-note" id="kpiActiveNote">—</div>
            </article>
            <article class="kpi-card">
                <div class="kpi-label">Gerade im Wasser</div>
                <div class="kpi-value" data-kpi="in_water">0</div>
                <div class="kpi-note" id="kpiInWaterNote">—</div>
            </article>
            <article class="kpi-card">
                <div class="kpi-label">Gesamtbahnen</div>
                <div class="kpi-value" data-kpi="laps_total">0</div>
                <div class="kpi-note" id="kpiLapsNote">—</div>
            </article>
            <article class="kpi-card">
                <div class="kpi-label">Gruppen</div>
                <div class="kpi-value" data-kpi="groups">0</div>
                <div class="kpi-note" id="kpiGroupsNote">—</div>
            </article>
            <article class="kpi-card">
                <div class="kpi-label">Kinder/Jugendliche</div>
                <div class="kpi-value" data-kpi="kids">0</div>
                <div class="kpi-note" id="kpiKidsNote">—</div>
            </article>
        </section>

        <section class="layout">
            <div class="stack">
                <article class="panel">
                    <div class="panel-head">
                        <h2>Top Schwimmer</h2>
                        <span>nach Gesamtbahnen</span>
                    </div>
                    <div id="leadersList" class="list"></div>
                </article>

                <article class="panel">
                    <div class="panel-head">
                        <h2>Aktuell aktiv</h2>
                        <span>live aus `schwimmer`</span>
                    </div>
                    <div id="activeList" class="active-list"></div>
                </article>
            </div>

            <div class="stack">
                <article class="panel">
                    <div class="panel-head">
                        <h2>Highlights</h2>
                        <span>wichtige Kennzahlen</span>
                    </div>
                    <div id="highlights" class="highlights"></div>
                </article>

                <article class="panel">
                    <div class="panel-head">
                        <h2>Bahnbelegung</h2>
                        <span>aktuelle Verteilung</span>
                    </div>
                    <div id="laneBars" class="bars"></div>
                </article>

                <article class="panel">
                    <div class="panel-head">
                        <h2>Stärkste Gruppen</h2>
                        <span>Mitglieder und Bahnen</span>
                    </div>
                    <div id="groupList" class="list"></div>
                </article>
            </div>
        </section>
    </div>

    <script src="<?php echo json_live_html($rootBase . '/assets/json_live.js'); ?>?v=<?php echo json_live_html(app_asset_version('assets/json_live.js')); ?>"></script>
<?php echo bug_report_fab($pdo); ?>
</body>
</html>
