<?php
/**
 * @doc-file
 * @doc-id live_app.dashboard.dashboard
 * @doc-kind page-controller
 * @doc-purpose Erzeugt die kompakte interne Dashboard-Uebersicht mit Kennzahlen und Schnellstatus.
 * @doc-entry HTTP-Aufruf der Dashboard-Seite.
 * @doc-input Datenbank, Berechtigungen und Hilfsfunktionen.
 * @doc-output HTML-Dashboard mit Kennzahlen.
 * @doc-side-effects Fuehrt Statistikabfragen aus und rendert eine Live-Uebersicht.
 */
declare(strict_types=1);
 
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/functions.php';

// @doc-section access-control
// @doc-purpose Das Dashboard zeigt aggregierte Teilnehmerstatistiken und ist nur fuer angemeldete Benutzer sichtbar.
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
 
$can_numbers = auth_can($pdo, 'numbers.read');
$can_export = auth_can($pdo, 'exports.participants');
 
/**
 * @doc-function live_app.dashboard.dashboard.dash_dt
 * @doc-purpose Formatiert einen Datenbank-Zeitstempel als deutsches Datum mit Uhrzeit fuer die Dashboard-Anzeige.
 * @doc-param ?string $value Roher Zeitstempelwert; null oder leer ergibt einen Platzhalter.
 * @doc-return string Formatiertes Datum "d.m.Y H:i" oder ein Platzhalterzeichen bei ungueltigem Wert.
 *
 * @param ?string $value Roher Zeitstempelwert; null oder leer ergibt einen Platzhalter.
 * @return string Formatiertes Datum "d.m.Y H:i" oder ein Platzhalterzeichen bei ungueltigem Wert.
 */
function dash_dt(?string $value): string
{
    if (!is_string($value) || trim($value) === '') {
        return '—';
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return '—';
    }
    return date('d.m.Y H:i', $ts);
}
 
$overview = [
    'gesamt' => 0,
    'kinder' => 0,
    'erwachsene' => 0,
    'mit_team' => 0,
    'ohne_team' => 0,
    'bezahlt' => 0,
    'offen' => 0,
    'first_reg' => null,
    'last_reg' => null,
];
$windows = [
    'cnt_60m' => 0,
    'cnt_24h' => 0,
    'cnt_today' => 0,
];
$teams_total = 0;
$recent_rows = [];
$startnum_counts = ['frei' => 0, 'reserviert' => 0, 'vergeben' => 0];
 
try {
    $stmt = $pdo->query("
        SELECT
            COUNT(*) AS gesamt,
            SUM(CASE WHEN volljaehrig = 0 THEN 1 ELSE 0 END) AS kinder,
            SUM(CASE WHEN volljaehrig = 1 THEN 1 ELSE 0 END) AS erwachsene,
            SUM(CASE WHEN team_id IS NOT NULL THEN 1 ELSE 0 END) AS mit_team,
            SUM(CASE WHEN team_id IS NULL THEN 1 ELSE 0 END) AS ohne_team,
            SUM(CASE WHEN bezahlt = 1 THEN 1 ELSE 0 END) AS bezahlt,
            SUM(CASE WHEN bezahlt = 0 THEN 1 ELSE 0 END) AS offen,
            MIN(registriert_am) AS first_reg,
            MAX(registriert_am) AS last_reg
        FROM teilnehmer
    ");
    $overview = $stmt->fetch(PDO::FETCH_ASSOC) ?: $overview;
 
    $stmt = $pdo->query("
        SELECT
            SUM(CASE WHEN registriert_am >= NOW() - INTERVAL 60 MINUTE THEN 1 ELSE 0 END) AS cnt_60m,
            SUM(CASE WHEN registriert_am >= NOW() - INTERVAL 24 HOUR THEN 1 ELSE 0 END) AS cnt_24h,
            SUM(CASE WHEN DATE(registriert_am) = CURDATE() THEN 1 ELSE 0 END) AS cnt_today
        FROM teilnehmer
    ");
    $windows = $stmt->fetch(PDO::FETCH_ASSOC) ?: $windows;
 
    $teams_total = (int)($pdo->query("SELECT COUNT(*) FROM teams")->fetchColumn() ?: 0);
 
    $stmt = $pdo->query("
        SELECT
            CASE WHEN team_id IS NOT NULL THEN 1 ELSE 0 END AS has_team,
            bezahlt,
            registriert_am
        FROM teilnehmer
        ORDER BY registriert_am DESC, id DESC
        LIMIT 8
    ");
    $recent_rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
 
    if ($can_numbers) {
        $stmt = $pdo->query("
            SELECT status, COUNT(*) AS cnt
            FROM startnummern
            GROUP BY status
        ");
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            $status = (string)($row['status'] ?? '');
            if (array_key_exists($status, $startnum_counts)) {
                $startnum_counts[$status] = (int)($row['cnt'] ?? 0);
            }
        }
    }
} catch (Throwable $e) {
    error_log('Dashboard-Statistik konnte nicht geladen werden: ' . $e->getMessage());
    http_response_code(500);
    echo 'Fehler beim Laden der Statistik.';
    exit;
}
 
$gesamt = (int)($overview['gesamt'] ?? 0);
$kinder = (int)($overview['kinder'] ?? 0);
$erwachsene = (int)($overview['erwachsene'] ?? 0);
$mitTeam = (int)($overview['mit_team'] ?? 0);
$ohneTeam = (int)($overview['ohne_team'] ?? 0);
$bezahlt = (int)($overview['bezahlt'] ?? 0);
$offen = (int)($overview['offen'] ?? 0);
$firstReg = is_string($overview['first_reg'] ?? null) ? $overview['first_reg'] : null;
$lastReg = is_string($overview['last_reg'] ?? null) ? $overview['last_reg'] : null;
$cnt60m = (int)($windows['cnt_60m'] ?? 0);
$cnt24h = (int)($windows['cnt_24h'] ?? 0);
$cntToday = (int)($windows['cnt_today'] ?? 0);
$paidPct = $gesamt > 0 ? (int)round(($bezahlt / $gesamt) * 100) : 0;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex, nofollow">
    <title>Dashboard – <?php echo escape(EVENT_NAME); ?></title>
    <link rel="stylesheet" href="<?php echo escape($rootBase . '/assets/style.css'); ?>?v=<?php echo escape(app_asset_version('assets/style.css')); ?>" />
    <link rel="stylesheet" href="<?php echo escape($rootBase . '/assets/dashboard.css'); ?>?v=<?php echo escape(app_asset_version('assets/dashboard.css')); ?>" />
</head>
<body>
    <div class="page">
        <div class="container dash-container">
            <?php echo app_back_button($rootBase . '/admin.php'); ?>
            <div class="dash-head">
                <div class="dash-title">
                    <picture>
                        <source type="image/webp" srcset="<?php echo escape($rootBase . '/assets/check_deck_logo.webp'); ?> 1600w" sizes="240px" />
                        <img src="<?php echo escape($rootBase . '/assets/check_deck_logo.jpg'); ?>" alt="Check Deck – Dein Eventmanager" class="reg-logo reg-logo--dash" width="1600" height="893" decoding="async" />
                    </picture>
                    <div class="brand">
                        <h1>Dashboard</h1>
                        <span class="badge">Live</span>
                    </div>
                    <p class="dash-lead">Die wichtigsten Basisinfos auf einen Blick.</p>
                    <div class="dash-meta">
                        <span class="dash-dot" id="liveDot" data-live="1"></span>
                        <span id="clockLabel">—</span>
                        <span>Letztes Update: <span id="lastUpdate">—</span></span>
                        <span>Letzte Anmeldung: <?php echo escape(dash_dt($lastReg)); ?></span>
                    </div>
                </div>
                <div class="dash-actions">
                    <a class="btn btn-secondary" href="<?php echo escape($rootBase . '/admin.php'); ?>" title="Wechselt zur Admin-Oberfläche">Admin</a>
                    <a class="btn btn-secondary" href="<?php echo escape($rootBase . '/dokumentation.php'); ?>" target="_blank" rel="noopener noreferrer" title="Öffnet die Projekt-Dokumentation in einem neuen Tab">Dokumentation</a>
                    <?php if ($can_numbers): ?>
                        <a class="btn btn-yellow" href="<?php echo escape($rootBase . '/numbers.php'); ?>" title="Öffnet die Startnummernverwaltung">Startnummern</a>
                    <?php endif; ?>
                    <?php if ($can_export): ?>
                        <a class="btn" href="<?php echo escape($rootBase . '/export.php'); ?>" title="Öffnet den Datenexport">Export</a>
                    <?php endif; ?>
                    <button class="btn btn-secondary" type="button" id="toggleAutoRefresh" data-enabled="1" title="Schaltet die automatische Aktualisierung der Live-Daten an oder aus">Auto‑Refresh: an</button>
                    <form method="post" action="<?php echo escape($rootBase . '/admin.php'); ?>" class="form-inline"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>"><button type="submit" class="btn btn-secondary" title="Vom Dashboard abmelden">Abmelden</button></form>
                </div>
            </div>
 
            <div class="dash-kpis">
                <div class="dash-card">
                    <div class="dash-card-muted">Teilnehmer gesamt</div>
                    <div class="dash-card-value"><?php echo escape((string)$gesamt); ?></div>
                    <div class="dash-card-note"><?php echo escape((string)$cntToday); ?> heute</div>
                </div>
                <div class="dash-card">
                    <div class="dash-card-muted">Letzte 60 Minuten</div>
                    <div class="dash-card-value"><?php echo escape((string)$cnt60m); ?></div>
                    <div class="dash-card-note"><?php echo escape((string)$cnt24h); ?> in den letzten 24 Stunden</div>
                </div>
                <div class="dash-card">
                    <div class="dash-card-muted">Bezahlt</div>
                    <div class="dash-card-value"><?php echo escape((string)$bezahlt); ?></div>
                    <div class="dash-card-note"><?php echo escape((string)$offen); ?> offen</div>
                </div>
                <div class="dash-card">
                    <div class="dash-card-muted">Teams</div>
                    <div class="dash-card-value"><?php echo escape((string)$teams_total); ?></div>
                    <div class="dash-card-note"><?php echo escape((string)$mitTeam); ?> Teilnehmer mit Team</div>
                </div>
            </div>
 
            <div class="dash-layout">
                <div class="panel">
                    <div class="dash-panel-title">
                        <h2>Aktueller Stand</h2>
                        <span class="muted">Kompakt</span>
                    </div>
 
                    <div class="dash-list">
                        <div class="dash-row">
                            <div>
                                <strong>Bezahlstatus</strong>
                                <span class="muted"><?php echo escape((string)$bezahlt); ?> bezahlt, <?php echo escape((string)$offen); ?> offen</span>
                            </div>
                            <div class="dash-row-value"><?php echo escape((string)$paidPct); ?>%</div>
                        </div>
 
                        <!-- @doc-note ARCH-01 / DA-SEC-01: Die Fortschrittsbreite ist ein dynamischer Wert.
                             Sie wird als data-Attribut uebergeben und von dashboard.js CSP-konform ueber
                             die CSSOM-API (--pct) gesetzt - es bleibt kein Inline-style-Attribut mehr. -->
                        <div class="dash-progress" aria-hidden="true" data-pct="<?php echo escape((string)$paidPct); ?>">
                            <span></span>
                        </div>
 
                        <div class="dash-row">
                            <div>
                                <strong>Altersstruktur</strong>
                                <span class="muted"><?php echo escape((string)$erwachsene); ?> Erwachsene, <?php echo escape((string)$kinder); ?> Kinder/Jugendliche</span>
                            </div>
                            <div class="dash-row-value"><?php echo escape((string)$gesamt); ?> gesamt</div>
                        </div>
 
                        <div class="dash-row">
                            <div>
                                <strong>Teamstatus</strong>
                                <span class="muted"><?php echo escape((string)$mitTeam); ?> mit Team, <?php echo escape((string)$ohneTeam); ?> ohne Team</span>
                            </div>
                            <div class="dash-row-value"><?php echo escape((string)$teams_total); ?> Teams</div>
                        </div>
 
                        <div class="dash-row">
                            <div>
                                <strong>Anmeldezeitraum</strong>
                                <span class="muted">Erste Anmeldung: <?php echo escape(dash_dt($firstReg)); ?></span>
                            </div>
                            <div class="dash-row-value"><?php echo escape(dash_dt($lastReg)); ?></div>
                        </div>
                    </div>
 
                    <div class="dash-status">
                        <span class="dash-chip ok"><?php echo escape((string)$cntToday); ?> neue Anmeldungen heute</span>
                        <span class="dash-chip"><?php echo escape((string)$cnt24h); ?> Anmeldungen in 24h</span>
                        <?php if ($can_numbers): ?>
                            <span class="dash-chip"><?php echo escape((string)$startnum_counts['vergeben']); ?> Startnummern vergeben</span>
                            <span class="dash-chip"><?php echo escape((string)$startnum_counts['frei']); ?> frei</span>
                        <?php else: ?>
                            <span class="dash-chip warn">Startnummern nur mit Freigabe sichtbar</span>
                        <?php endif; ?>
                    </div>
                </div>
 
                <div class="panel">
                    <div class="dash-panel-title">
                        <h2>Letzte Anmeldungen</h2>
                        <span class="muted">Anonymisiert</span>
                    </div>
 
                    <div class="table-wrap dash-table">
                        <table>
                            <thead>
                                <tr>
                                    <th>Eintrag</th>
                                    <th>Typ</th>
                                    <th>Status</th>
                                    <th>Zeit</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($recent_rows)): ?>
                                    <?php foreach ($recent_rows as $row): ?>
                                        <?php
                                            $isPaid = (int)($row['bezahlt'] ?? 0) === 1;
                                            $hasTeam = (int)($row['has_team'] ?? 0) === 1;
                                        ?>
                                        <tr>
                                            <td>Neue Anmeldung</td>
                                            <td><?php echo $hasTeam ? 'mit Team' : 'ohne Team'; ?></td>
                                            <td>
                                                <span class="dash-badge <?php echo $isPaid ? 'dash-badge-paid' : 'dash-badge-open'; ?>">
                                                    <?php echo $isPaid ? 'bezahlt' : 'offen'; ?>
                                                </span>
                                            </td>
                                            <td><?php echo escape(dash_dt(is_string($row['registriert_am'] ?? null) ? $row['registriert_am'] : null)); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="4">Noch keine Anmeldungen vorhanden.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="panel dash-panel--spaced">
                <div class="dash-panel-title">
                    <h2>Datenquellen &amp; Aktualisierung</h2>
                    <span class="muted">Herkunft der angezeigten Werte</span>
                </div>
                <div class="dash-list">
                    <div class="dash-row">
                        <div>
                            <strong>Teilnehmer-KPIs (Gesamt, Kinder, Erwachsene, bezahlt, Teams)</strong>
                            <span class="muted">Tabelle <code>teilnehmer</code> in der MySQL-Datenbank. Aggregation über <code>COUNT(*)</code>, <code>SUM(CASE WHEN …)</code> und <code>MIN/MAX(registriert_am)</code>.</span>
                        </div>
                        <div class="dash-row-value">MySQL</div>
                    </div>
                    <div class="dash-row">
                        <div>
                            <strong>Zeitfenster (60 Minuten, 24 Stunden, heute)</strong>
                            <span class="muted">Tabelle <code>teilnehmer</code>, Filter auf <code>registriert_am</code> mit <code>NOW() - INTERVAL</code> und <code>DATE(...) = CURDATE()</code>.</span>
                        </div>
                        <div class="dash-row-value">MySQL</div>
                    </div>
                    <div class="dash-row">
                        <div>
                            <strong>Team-Anzahl</strong>
                            <span class="muted"><code>SELECT COUNT(*) FROM teams</code> direkt aus der MySQL-Tabelle <code>teams</code>.</span>
                        </div>
                        <div class="dash-row-value">MySQL</div>
                    </div>
                    <div class="dash-row">
                        <div>
                            <strong>Startnummern-Status (frei, reserviert, vergeben)</strong>
                            <span class="muted">Tabelle <code>startnummern</code>, gruppiert nach <code>status</code>. Nur sichtbar mit Berechtigung <code>numbers.read</code>.</span>
                        </div>
                        <div class="dash-row-value">MySQL</div>
                    </div>
                    <div class="dash-row">
                        <div>
                            <strong>Letzte Anmeldungen</strong>
                            <span class="muted">Tabelle <code>teilnehmer</code>, absteigend nach <code>registriert_am</code>, begrenzt auf 8 Einträge. Anonymisiert ohne Namen.</span>
                        </div>
                        <div class="dash-row-value">MySQL</div>
                    </div>
                    <div class="dash-row">
                        <div>
                            <strong>Aktualisierungsintervall</strong>
                            <span class="muted">Alle Werte werden serverseitig beim Seitenaufruf berechnet. Der Auto-Refresh lädt die Seite per JavaScript im eingestellten Intervall neu (Standard: aktiv).</span>
                        </div>
                        <div class="dash-row-value">Live</div>
                    </div>
                    <div class="dash-row">
                        <div>
                            <strong>Verarbeitungsschritte</strong>
                            <span class="muted">1) Abfrage der MySQL-Tabellen, 2) Aggregation und Formatierung in PHP, 3) Ausgabe als KPI-Karten und Listen. Keine clientseitige Nachberechnung der KPIs.</span>
                        </div>
                        <div class="dash-row-value">PHP</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script src="<?php echo escape($rootBase . '/assets/app.js'); ?>?v=<?php echo escape(app_asset_version('assets/app.js')); ?>"></script>
    <?php echo bug_report_fab($pdo); ?>
    <script src="<?php echo escape($rootBase . '/assets/dashboard.js'); ?>?v=<?php echo escape(app_asset_version('assets/dashboard.js')); ?>"></script>
</body>
</html>
