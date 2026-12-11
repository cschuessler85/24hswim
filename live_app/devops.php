<?php
/**
 * @doc-file
 * @doc-id live_app.devops
 * @doc-kind page-controller
 * @doc-purpose Dev-Ops-Konsole (Kill-Switch) fuer Test-/Entwicklungsumgebungen: zeigt den Datenbankzustand,
 *             sichert und leert die Datenbank, setzt Benutzer zurueck, erzeugt Uebungsdaten, startet eine
 *             24h-Event-Simulation (Echtzeit oder zeitgerafft) und stellt den Auswertungsbericht bereit.
 * @doc-entry HTTP-Aufruf durch Administratoren (nur im Entwicklungsmodus).
 * @doc-input Session, Berechtigungen, Formular-/AJAX-Werte (CSRF-Token) und Datenbank.
 * @doc-output HTML der Dev-Ops-Seite oder JSON-Antworten der AJAX-Endpunkte.
 * @doc-side-effects Sichert/leert bei Bedarf die Datenbank, startet Hintergrundjobs und schreibt Journal-Eintraege.
 * @doc-note Fail-Closed: Die destruktiven Aktionen sind ausschliesslich bei APP_ENV=development/dev/local aktiv
 *           und zusaetzlich auf die Rolle admin beschraenkt.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/admin_devops_endpoints.php';

$current_user = auth_current_user($pdo);
if ($current_user === null) {
    header('Location: admin.php');
    exit;
}
if (($current_user['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo 'Zugriff verweigert.';
    exit;
}

// @doc-note AJAX-Aktionen werden vor dem Rendern bedient (app_json_response beendet den Request).
if (admin_handle_devops_ajax($pdo, $current_user)) {
    exit;
}

$devopsEnabled = devops_is_enabled();
$cliAvailable = devops_cli_available();

$report = devops_report($pdo);
$stats = $report['stats'];
$consistency = $report['consistency'];
$critical = $report['critical'];
$journal = $report['journal'];

$assetBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$assetBase = $assetBase === '' ? '' : $assetBase;
$lanesDefault = defined('LANE_COUNT') ? (int)LANE_COUNT : 16;
// @doc-note ARCH-20: Wie export.php/bridge.php/timeframes.php im Admin-Iframe eingebettet darstellbar.
$is_standalone = isset($_GET['standalone']) && (string)$_GET['standalone'] === '1';
?>
<!DOCTYPE html>
<html lang="de" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dev-Ops &middot; Check Deck</title>
    <link rel="stylesheet" href="<?php echo escape($assetBase . '/assets/style.css'); ?>?v=<?php echo escape(app_asset_version('assets/style.css')); ?>">
    <?php echo user_prefs_island_html($pdo, $current_user ?? null); ?>
    <script src="<?php echo escape($assetBase . '/assets/theme-init.js'); ?>?v=<?php echo escape(app_asset_version('assets/theme-init.js')); ?>"></script>
    <link rel="stylesheet" href="<?php echo escape($assetBase . '/assets/devops.css'); ?>?v=<?php echo escape(app_asset_version('assets/devops.css')); ?>">
</head>
<body class="admin-page">
<div class="page">
    <div class="container devops-container">
        <div class="app-logo-bar">
            <picture>
                <source type="image/webp" srcset="<?php echo escape($assetBase . '/assets/check_deck_logo.webp'); ?> 1600w" sizes="(max-width: 360px) 120px, 240px" />
                <img src="<?php echo escape($assetBase . '/assets/check_deck_logo.jpg'); ?>" alt="Check Deck – Dein Eventmanager" class="reg-logo" width="1600" height="893" decoding="async" />
            </picture>
        </div>
        <header class="reg-header">
            <h1 class="reg-title">
                <span>Admin</span>
                <span><?php echo escape(EVENT_NAME); ?></span>
                <span>Dev-Ops &amp; Kill-Switch</span>
            </h1>
        </header>

        <div class="page-shell<?php echo $is_standalone ? ' page-shell-standalone' : ''; ?>">
            <div class="page-main">
                <?php echo app_back_button('admin.php'); ?>
                <input type="hidden" id="devops_csrf" value="<?php echo escape(csrf_token_get()); ?>">
                <div id="devops_alert_slot" aria-live="polite"></div>

                <?php if (!$devopsEnabled): ?>
                    <div class="alert alert-error no-autohide">
                        <strong>Gesperrt:</strong> Dev-Ops ist nur im Entwicklungsmodus erlaubt. Aktuell ist
                        <code>APP_ENV</code> nicht auf <em>development</em>/<em>dev</em>/<em>local</em> gesetzt.
                        Alle schreibenden Aktionen sind deaktiviert (Fail-Closed).
                    </div>
                <?php endif; ?>

                <div class="devops-toolbar">
                    <a class="btn btn-secondary" href="admin.php" title="Zurück zur Admin-Oberfläche">Admin</a>
                    <a class="btn btn-secondary" href="dokumentation.php" target="_blank" rel="noopener noreferrer" title="Öffnet die Projekt-Dokumentation in einem neuen Tab">Dokumentation</a>
                    <button type="button" class="btn btn-secondary" id="devops_refresh" title="Aktualisiert Kennzahlen und Bericht">Status aktualisieren</button>
                </div>

                <div class="devops-grid">
                    <section class="panel" aria-labelledby="devops_status_head">
                        <h2 id="devops_status_head">Status &amp; Konsistenz</h2>
                        <p class="panel-note">Aktueller Datenbankzustand. Kritische Inkonsistenzen deuten auf Fehler im Zusammenspiel von Server, App und DB hin.</p>
                        <div class="devops-stats" id="devops_stats">
                            <?php foreach ($stats as $key => $value): ?>
                                <div class="devops-stat">
                                    <span class="devops-stat-label"><?php echo escape((string)$key); ?></span>
                                    <span class="devops-stat-value"><?php echo (int)$value; ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <h3>Konsistenzprüfungen</h3>
                        <ul class="devops-consistency" id="devops_consistency">
                            <?php foreach ($consistency as $key => $value): ?>
                                <?php $isCritical = in_array((string)$key, $critical, true) && (int)$value > 0; ?>
                                <li class="<?php echo $isCritical ? 'is-critical' : ''; ?>">
                                    <span class="devops-cons-key"><?php echo escape((string)$key); ?></span>
                                    <span class="devops-cons-value"><?php echo (int)$value; ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <p class="devops-result <?php echo $critical === [] ? 'is-ok' : 'is-bad'; ?>" id="devops_result">
                            <?php echo $critical === [] ? 'Ergebnis: OK' : ('Ergebnis: ' . count($critical) . ' kritische Inkonsistenz(en)'); ?>
                        </p>
                    </section>

                    <section class="panel" aria-labelledby="devops_kill_head">
                        <h2 id="devops_kill_head">Kill-Switch</h2>
                        <p class="panel-note">Sichert die Datenbank und leert sie anschließend. Das Backup läuft immer zuerst und bricht bei Fehlern ab.</p>

                        <div class="devops-actions">
                            <button type="button" class="btn btn-secondary" id="devops_backup" title="Erstellt eine vollständige SQL-Sicherung ohne die Datenbank zu ändern">Datenbank sichern</button>
                        </div>

                        <form class="devops-form" id="devops_wipe_form" method="post">
                            <label class="check-row">
                                <input type="checkbox" id="devops_wipe_users">
                                <span>Benutzerkonten mit leeren (Login danach neu anlegen)</span>
                            </label>
                            <label class="check-row">
                                <input type="checkbox" id="devops_wipe_then_reset" checked>
                                <span>Danach Standard-Admin <strong>admin</strong> anlegen (Passwort aus <code>.env</code> bzw. selbst vergeben)</span>
                            </label>
                            <button type="button" class="btn btn-yellow" id="devops_wipe" title="Sichert und leert die Datenbank (mit Bestätigung)">Sichern &amp; leeren</button>
                        </form>
                    </section>

                    <section class="panel" aria-labelledby="devops_reset_head">
                        <h2 id="devops_reset_head">Benutzer zurücksetzen</h2>
                        <p class="panel-note">Setzt alle Benutzerkonten zurück und legt einen neuen Admin an. Ohne eigenes Passwort wird der Standard verwendet.</p>
                        <form class="devops-form" id="devops_reset_form" method="post">
                            <div class="field">
                                <label for="devops_reset_user">Benutzername</label>
                                <input id="devops_reset_user" type="text" maxlength="60" value="<?php echo escape(DEVOPS_DEFAULT_ADMIN_USER); ?>">
                            </div>
                            <div class="field">
                                <label for="devops_reset_pass">Passwort (leer = aus <code>.env</code>)</label>
                                <input id="devops_reset_pass" type="password" minlength="12" autocomplete="new-password" placeholder="Mind. 12 Zeichen, Groß/Klein/Ziffer">
                            </div>
                            <div class="field">
                                <label for="devops_reset_role">Rolle</label>
                                <select id="devops_reset_role">
                                    <option value="admin" selected>admin</option>
                                    <option value="cashier">cashier</option>
                                    <option value="orga">orga</option>
                                    <option value="viewer">viewer</option>
                                </select>
                            </div>
                            <button type="button" class="btn btn-yellow" id="devops_reset" title="Setzt alle Benutzer zurück (mit Bestätigung)">Benutzer zurücksetzen</button>
                        </form>
                    </section>

                    <section class="panel" aria-labelledby="devops_seed_head">
                        <h2 id="devops_seed_head">Übungsdaten erzeugen</h2>
                        <p class="panel-note">Erzeugt Teilnehmer, Teams, Startnummern, Benutzer und Zeitfenster für Tests.</p>
                        <form class="devops-form" id="devops_seed_form" method="post">
                            <div class="field">
                                <label for="devops_seed_participants">Teilnehmer</label>
                                <input id="devops_seed_participants" type="number" min="1" step="1" value="300">
                            </div>
                            <div class="field">
                                <label for="devops_seed_teams">Teams</label>
                                <input id="devops_seed_teams" type="number" min="1" step="1" value="20">
                            </div>
                            <div class="field">
                                <label for="devops_seed_ratio">Bezahlquote (0–1)</label>
                                <input id="devops_seed_ratio" type="number" min="0" max="1" step="0.05" value="0.8">
                            </div>
                            <label class="check-row">
                                <input type="checkbox" id="devops_seed_truncate" checked>
                                <span>Vorhandene Daten vorher leeren</span>
                            </label>
                            <button type="button" class="btn btn-primary" id="devops_seed" title="Startet die Datenerzeugung als Hintergrundjob">Übungsdaten erzeugen</button>
                        </form>
                    </section>

                    <section class="panel" aria-labelledby="devops_sim_head">
                        <h2 id="devops_sim_head">24h-Event simulieren</h2>
                        <p class="panel-note">Simuliert ein komplettes Event. Über die Geschwindigkeit läuft es in Echtzeit (×1) oder zeitgerafft (z.&nbsp;B. ×360 = 24h in 4 Minuten).</p>
                        <form class="devops-form" id="devops_sim_form" method="post">
                            <div class="field">
                                <label for="devops_sim_lanes">Bahnen</label>
                                <input id="devops_sim_lanes" type="number" min="1" step="1" value="<?php echo (int)$lanesDefault; ?>">
                            </div>
                            <div class="field">
                                <label for="devops_sim_cpm">Klicks/Bahn/Minute</label>
                                <input id="devops_sim_cpm" type="number" min="0.01" step="0.1" value="1">
                            </div>
                            <div class="field">
                                <label for="devops_sim_duration">Dauer (Stunden)</label>
                                <input id="devops_sim_duration" type="number" min="0.1" step="0.5" value="24">
                            </div>
                            <div class="field">
                                <label for="devops_sim_speed">Geschwindigkeit (×)</label>
                                <input id="devops_sim_speed" type="number" min="1" step="1" value="360">
                            </div>
                            <div class="field">
                                <label for="devops_sim_participants">Teilnehmer vorab anlegen (0 = keine)</label>
                                <input id="devops_sim_participants" type="number" min="0" step="1" value="0">
                            </div>
                            <button type="button" class="btn btn-primary" id="devops_simulate" title="Startet die Simulation als Hintergrundjob">Simulation starten</button>
                        </form>
                    </section>

                    <section class="panel" aria-labelledby="devops_report_head">
                        <h2 id="devops_report_head">Auswertung &amp; Journal</h2>
                        <p class="panel-note">Aggregierter Bericht mit den jüngsten protokollierten Vorgängen (PII-frei, storage/logs/devops_*.jsonl).</p>
                        <div class="devops-actions">
                            <button type="button" class="btn btn-secondary" id="devops_report_load" title="Lädt den vollständigen Bericht">Bericht laden</button>
                        </div>
                        <dl class="devops-journal" id="devops_journal">
                            <dt>Einträge</dt><dd><?php echo (int)$journal['total']; ?></dd>
                            <dt>Fehler</dt><dd><?php echo (int)$journal['errors']; ?></dd>
                        </dl>
                    </section>

                    <section class="panel" aria-labelledby="devops_job_head">
                        <h2 id="devops_job_head">Hintergrundjobs</h2>
                        <p class="panel-note">Ausgabe der zuletzt gestarteten Jobs (Seed/Simulation).</p>
                        <?php if (!$cliAvailable): ?>
                            <div class="alert alert-warn">Hintergrundjobs sind auf diesem Server nicht verfügbar (proc_open/exec gesperrt). Nutze das CLI: <code>php scripts/devops.php …</code></div>
                        <?php endif; ?>
                        <pre class="devops-joblog" id="devops_joblog" aria-live="polite"></pre>
                    </section>
                </div>

                <pre class="devops-json" id="devops_json_output" hidden></pre>
            </div>
        </div>
    </div>
</div>
<script src="<?php echo escape($assetBase . '/assets/theme-toggle.js'); ?>?v=<?php echo escape(app_asset_version('assets/theme-toggle.js')); ?>"></script>
<script src="<?php echo escape($assetBase . '/assets/app.js'); ?>?v=<?php echo escape(app_asset_version('assets/app.js')); ?>"></script>
<script src="<?php echo escape($assetBase . '/assets/devops.js'); ?>?v=<?php echo escape(app_asset_version('assets/devops.js')); ?>"></script>
<?php echo bug_report_fab($pdo); ?>
</body>
</html>
