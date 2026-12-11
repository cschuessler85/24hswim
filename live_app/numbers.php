<?php
/**
 * @doc-file
 * @doc-id live_app.numbers
 * @doc-kind page-controller
 * @doc-purpose Verwaltet Startnummern, Reservierungen und Zuweisungen für Teilnehmer und Teams.
 * @doc-entry HTTP-Aufruf durch berechtigte Benutzer.
 * @doc-input Session, Berechtigungen, Formularwerte und Datenbank.
 * @doc-output HTML oder Aktionsantworten für die Startnummernverwaltung.
 * @doc-side-effects Ändert Startnummernstatus und Teilnehmerzuordnungen in der Datenbank.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/functions.php';

$is_logged_in = auth_is_logged_in($pdo);
if (!$is_logged_in) {
    header('Location: admin.php');
    exit;
}
if (!auth_can($pdo, 'numbers.read')) {
    http_response_code(403);
    echo 'Zugriff verweigert.';
    exit;
}

$success_msg = '';
$error_msg = '';

$appEnv = getenv('APP_ENV');
if ($appEnv === false || $appEnv === '') {
    $appEnv = isset($_ENV['APP_ENV']) ? (string)$_ENV['APP_ENV'] : 'production';
}
$appEnv = strtolower(trim((string)$appEnv));
$isDev = in_array($appEnv, ['development', 'dev', 'local'], true);

// @doc-section numbers-actions
// @doc-purpose Verarbeitet Reservieren, Freigeben und direkte Zuweisung von Startnummern.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        $error_msg = 'Sicherheitsprüfung fehlgeschlagen. Bitte erneut versuchen.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'reserve') {
            if (!auth_can($pdo, 'numbers.reserve')) {
                $error_msg = 'Zugriff verweigert.';
            } else {
            $start = (int)($_POST['start'] ?? 0);
            $end = (int)($_POST['end'] ?? 0);
            $name = trim($_POST['reserviert_fuer'] ?? '');
            $teamname = $name !== '' ? team_name_normalize($name) : null;

            if ($start < 1 || $end > 999 || $start > $end || $teamname === null) {
                $error_msg = 'Ungültige Eingabe für Reservierung.';
            } else {
                // @doc-note ARCH-15: Team erst nach erfolgreicher Eingabepruefung anlegen, damit keine verwaisten Teams entstehen.
                $team_id = team_get_or_create_id($pdo, $teamname);
                if ($team_id === null) {
                    $error_msg = 'Ungültige Eingabe für Reservierung.';
                } else {
                // @doc-note Belegungsprüfung und Reservierung laufen in einer gemeinsamen Transaktion mit Zeilensperre (FOR UPDATE).
                try {
                    $pdo->beginTransaction();
                    $ins = $pdo->prepare("INSERT IGNORE INTO startnummern (nummer, status) VALUES (?, 'frei')");
                    for ($i = $start; $i <= $end; $i++) {
                        $ins->execute([$i]);
                    }
                    // @doc-note Sperrt die betroffenen Zeilen und prüft innerhalb der Transaktion, ob Nummern belegt sind.
                    $check = $pdo->prepare("SELECT nummer FROM startnummern WHERE nummer BETWEEN ? AND ? AND status != 'frei' ORDER BY nummer ASC FOR UPDATE");
                    $check->execute([$start, $end]);
                    $belegt = $check->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    if ($belegt !== []) {
                        $pdo->rollBack();
                        $error_msg = 'Einige Nummern in diesem Bereich sind bereits reserviert oder vergeben.';
                    } else {
                        $upd = $pdo->prepare("UPDATE startnummern SET status = 'reserviert', reserviert_fuer = ?, team_id = ? WHERE nummer BETWEEN ? AND ?");
                        $upd->execute([$teamname, $team_id, $start, $end]);
                        $pdo->commit();
                        $success_msg = "Nummern $start bis $end erfolgreich für '$teamname' reserviert.";
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $error_msg = 'Reservierung fehlgeschlagen.';
                }
                }
            }
            }
        } elseif ($action === 'free') {
            if (!auth_can($pdo, 'numbers.unassign')) {
                $error_msg = 'Zugriff verweigert.';
            } else {
            $num = (int)($_POST['nummer'] ?? 0);
            if ($num >= 1 && $num <= 999) {
                // @doc-note Gibt die Nummer frei und entfernt vorhandene Teilnehmerzuordnungen konsistent mit.
                try {
                    $pdo->beginTransaction();

                    // @doc-note Zeile in startnummern sperren, bevor teilnehmer_id ausgelesen und zurückgesetzt wird.
                    $find = $pdo->prepare("SELECT teilnehmer_id FROM startnummern WHERE nummer = ? LIMIT 1 FOR UPDATE");
                    $find->execute([$num]);
                    $t_id = $find->fetchColumn();

                    if (!$t_id) {
                        $find2 = $pdo->prepare("SELECT id FROM teilnehmer WHERE startnummer = ? LIMIT 1");
                        $find2->execute([$num]);
                        $t_id = $find2->fetchColumn();
                    }

                    if ($t_id) {
                        $updT = $pdo->prepare("UPDATE teilnehmer SET startnummer = NULL WHERE id = ?");
                        $updT->execute([$t_id]);
                    }

                    $updS = $pdo->prepare("UPDATE startnummern SET status = 'frei', reserviert_fuer = NULL, team_id = NULL, teilnehmer_id = NULL WHERE nummer = ?");
                    $updS->execute([$num]);

                    $pdo->commit();
                    // @doc-note Nach der Freigabe die Bruecke sofort anstossen, damit der Bahnenstand am Teilnehmer
                    //           landet und die Zeile zeitnah aus der Zeitnahme verschwindet.
                    if (function_exists('lc_bridge_run_now')) {
                        lc_bridge_run_now($pdo);
                    }
                    $success_msg = "Startnummer $num wurde freigegeben.";
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $error_msg = 'Freigabe fehlgeschlagen.';
                }
            }
            }
        } elseif ($action === 'assign') {
            if (!auth_can($pdo, 'numbers.assign')) {
                $error_msg = 'Zugriff verweigert.';
            } else {
            $num = (int)($_POST['nummer'] ?? 0);
            $t_id = (int)($_POST['t_id'] ?? 0);
            if ($num >= 1 && $num <= 999 && $t_id > 0) {
                // @doc-note Zuweisung erfolgt atomar inkl. Konfliktprüfung, Freigabe der alten Nummer und Zahlungsmarkierung.
                try {
                    assign_startnummer($pdo, $t_id, null, $num, true);
                    $success_msg = "Startnummer $num wurde erfolgreich zugewiesen.";
                } catch (RuntimeException $e) {
                    // @doc-note Fail-Closed (ARCH-10): fachlicher Vergabefehler nur generisch anzeigen, Details nur ins Log.
                    app_log_error('Startnummerzuweisung (numbers) fehlgeschlagen: ' . $e->getMessage());
                    $error_msg = 'Startnummer konnte nicht zugewiesen werden. Bitte Nummer prüfen.';
                } catch (Throwable $e) {
                    app_log_error('Startnummerzuweisung (numbers) fehlgeschlagen: ' . $e->getMessage());
                    $error_msg = 'Zuweisung fehlgeschlagen.';
                }
            }
            }
        }
    }
}

$initThrottle = $_SESSION['startnummern_init_attempted_at'] ?? null;
$initAllowed = !is_int($initThrottle) || (time() - $initThrottle) > 300;

try {
    $stmtCount = $pdo->query('SELECT COUNT(*) FROM startnummern');
    $count = (int)$stmtCount->fetchColumn();
    if ($count !== 999 && $initAllowed) {
        $pdo->beginTransaction();
        $ins = $pdo->prepare("INSERT IGNORE INTO startnummern (nummer, status) VALUES (?, 'frei')");
        for ($i = 1; $i <= 999; $i++) {
            $ins->execute([$i]);
        }
        $pdo->commit();
        $_SESSION['startnummern_init_attempted_at'] = time();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['startnummern_init_attempted_at'] = time();
}

// @doc-note Befund B3: Das frühere ungeprüfte Reparatur-UPDATE bei jedem GET wurde entfernt.
//           Die Konsistenz zwischen startnummern und teilnehmer wird jetzt ausschließlich über die
//           atomare Vergabe assign_startnummer() sowie das Migrationsskript hergestellt.

// @doc-section numbers-data-loading
// @doc-purpose Lädt Nummernbestand, Teamreservierungen und freie Zuordnungsdaten für die Seite.
$numbers = [];
try {
    $stmt = $pdo->query("
        SELECT
            s.nummer,
            CASE
                WHEN s.status = 'vergeben' THEN 'vergeben'
                WHEN s.status = 'reserviert' THEN 'reserviert'
                WHEN t.id IS NOT NULL THEN 'vergeben'
                ELSE 'frei'
            END AS status,
            COALESCE(te.name, s.reserviert_fuer) AS reserviert_fuer,
            COALESCE(s.teilnehmer_id, t.id) AS teilnehmer_id,
            t.vorname,
            t.nachname
        FROM startnummern s
        LEFT JOIN teams te ON te.id = s.team_id
        LEFT JOIN teilnehmer t
          ON t.id = s.teilnehmer_id
          OR (s.teilnehmer_id IS NULL AND t.startnummer = s.nummer)
        ORDER BY s.nummer ASC
    ");
    $numbers = $stmt->fetchAll();
} catch (Throwable $e) {
    $error_msg = $isDev ? ('Startnummern konnten nicht geladen werden: ' . $e->getMessage()) : 'Startnummern konnten nicht geladen werden.';
}

// @doc-note Lädt nur Teilnehmer ohne Startnummer für die direkte Zuweisungsmaske.
$teilnehmer_list = [];
try {
    $stmt_t = $pdo->query("
        SELECT
            t.id,
            t.vorname,
            t.nachname,
            te.name AS teamname,
            t.startnummer,
            t.bezahlt
        FROM teilnehmer t
        LEFT JOIN teams te ON te.id = t.team_id
        WHERE t.startnummer IS NULL OR t.startnummer = 0
        ORDER BY t.nachname, t.vorname
    ");
    $teilnehmer_list = $stmt_t->fetchAll();
} catch (Throwable $e) {
    $error_msg = $error_msg !== '' ? $error_msg : ($isDev ? ('Teilnehmerliste konnte nicht geladen werden: ' . $e->getMessage()) : 'Teilnehmerliste konnte nicht geladen werden.');
}

$assetBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$assetBase = $assetBase === '' ? '' : $assetBase;
$can_reserve = auth_can($pdo, 'numbers.reserve');
$can_assign = auth_can($pdo, 'numbers.assign');
$can_unassign = auth_can($pdo, 'numbers.unassign');
$numbers_interactive = $can_assign || $can_unassign;
$current_user = auth_current_user($pdo);
$current_username = (string)($current_user['username'] ?? ($_SESSION['username'] ?? 'Admin'));
$current_role = (string)($current_user['role'] ?? ($_SESSION['role'] ?? 'admin'));
$can_dashboard_page = auth_can($pdo, 'participants.read');
$can_export_page = auth_can($pdo, 'exports.participants');
$is_standalone = isset($_GET['standalone']) && (string)$_GET['standalone'] === '1';
?>
<!doctype html>
<html lang="de" data-theme="light">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Startnummern – <?php echo escape(EVENT_NAME); ?> (<?php echo escape(ORG_NAME); ?>)</title>
    <link rel="stylesheet" href="<?php echo escape($assetBase . '/assets/style.css'); ?>?v=<?php echo escape(app_asset_version('assets/style.css')); ?>" />
    <meta name="csrf-token" content="<?php echo escape(csrf_token_get()); ?>" />
    <?php echo user_prefs_island_html($pdo, $current_user ?? null); ?>
    <script src="<?php echo escape($assetBase . '/assets/theme-init.js'); ?>?v=<?php echo escape(app_asset_version('assets/theme-init.js')); ?>"></script>
    <link rel="stylesheet" href="<?php echo escape($assetBase . '/assets/numbers.css'); ?>?v=<?php echo escape(app_asset_version('assets/numbers.css')); ?>" />
  </head>
  <body data-can-assign="<?php echo $can_assign ? '1' : '0'; ?>" data-can-unassign="<?php echo $can_unassign ? '1' : '0'; ?>">
    <div class="page">
      <div class="container">
        <div class="app-logo-bar">
          <picture>
            <source type="image/webp" srcset="<?php echo escape($assetBase . '/assets/check_deck_logo.webp'); ?> 1600w" sizes="(max-width: 360px) 120px, 240px" />
            <img src="<?php echo escape($assetBase . '/assets/check_deck_logo.jpg'); ?>" alt="Check Deck – Dein Eventmanager" class="reg-logo" width="1600" height="893" decoding="async" />
          </picture>
        </div>
        <header class="reg-header">
          <h1 class="reg-title">
            <span>Admin</span>
            <span>Startnummern-Verwaltung</span>
            <span>Reservieren, filtern und vergeben</span>
          </h1>
        </header>

        <div class="page-shell<?php echo $is_standalone ? ' page-shell-standalone' : ''; ?>">
          <?php if (!$is_standalone): ?>
          <aside class="page-sidebar">
            <div class="panel sidebar-panel">
              <div class="sidebar-copy">
                <p class="sidebar-label">Startnummern</p>
                <h2 class="sidebar-title">Startnummern verwalten</h2>
                <p class="sidebar-subtitle">Reservieren, filtern und bestehende Zuweisungen schneller prüfen, ohne wieder an den Seitenanfang zu springen.</p>
              </div>
              <div class="admin-session-info">
                <span>Angemeldet als: <strong><?php echo escape($current_username); ?></strong></span>
                <span class="admin-session-badge"><?php echo escape($current_role); ?></span>
              </div>
              <div class="sidebar-links">
                <?php if ($can_reserve): ?>
                  <button class="btn btn-primary numbers-topbar-action" type="button" data-modal-open="modalReserve" title="Öffnet den Dialog zum Reservieren von Startnummernblöcken">+ Block / Nummer reservieren</button>
                <?php endif; ?>
                <button type="button" class="btn btn-secondary numbers-theme-toggle" id="theme_toggle" aria-pressed="false" title="Wechselt zwischen hellem und dunklem Design">Dunkelmodus</button>
                <a class="btn btn-secondary" href="<?php echo escape($assetBase . '/admin.php'); ?>" title="Wechselt zur Admin-Oberfläche">Admin</a>
                <a class="btn btn-secondary" href="<?php echo escape($assetBase . '/dokumentation.php'); ?>" target="_blank" rel="noopener noreferrer" title="Öffnet die Projekt-Dokumentation in einem neuen Tab">Dokumentation</a>
                <?php if ($can_dashboard_page): ?>
                  <a class="btn btn-secondary" href="dashboard/dashboard.php" title="Öffnet das Live-Dashboard">Dashboard</a>
                <?php endif; ?>
                <?php if ($can_export_page): ?>
                  <a class="btn btn-secondary" href="export.php" title="Öffnet den Datenexport">Datenexport</a>
                <?php endif; ?>
                <form method="post" action="admin.php" class="u-inline"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>"><button type="submit" class="btn btn-secondary" title="Von der Startnummernverwaltung abmelden">Abmelden</button></form>
              </div>
            </div>
          </aside>
          <?php endif; ?>

          <div class="page-main">
        <?php echo app_back_button($assetBase . '/admin.php'); ?>
        <?php if ($error_msg !== ''): ?>
          <div class="alert alert-error"><strong>Fehler:</strong> <?php echo escape($error_msg); ?></div>
        <?php endif; ?>
        <?php if ($success_msg !== ''): ?>
          <div class="alert alert-success"><strong>Erfolg:</strong> <?php echo escape($success_msg); ?></div>
        <?php endif; ?>

        <div class="panel">
            <div class="tabs">
                <button class="btn btn-primary tab-btn" type="button" title="Zeigt die Startnummern 001 bis 200">001 - 200</button>
                <button class="btn btn-secondary tab-btn" type="button" title="Zeigt die Startnummern 201 bis 400">201 - 400</button>
                <button class="btn btn-secondary tab-btn" type="button" title="Zeigt die Startnummern 401 bis 600">401 - 600</button>
                <button class="btn btn-secondary tab-btn" type="button" title="Zeigt die Startnummern 601 bis 800">601 - 800</button>
                <button class="btn btn-secondary tab-btn" type="button" title="Zeigt die Startnummern 801 bis 999">801 - 999</button>
            </div>
            
            <div class="filter-bar">
                <label><strong>Filter:</strong></label>
                <select id="statusFilter">
                    <option value="all">Alle anzeigen</option>
                    <option value="frei">Nur Freie</option>
                    <option value="reserviert">Nur Reservierte</option>
                    <option value="vergeben">Nur Vergebene</option>
                </select>
                <input type="text" id="searchFilter" placeholder="Suche (Team, Name, Nr.)" />
                <div class="filter-legend">
                    <span class="filter-legend-item"><span class="filter-legend-swatch filter-legend-swatch--free" ></span>Frei</span>
                    <span class="filter-legend-item"><span class="filter-legend-swatch filter-legend-swatch--reserved" ></span>Reserviert</span>
                    <span class="filter-legend-item"><span class="filter-legend-swatch filter-legend-swatch--assigned" ></span>Vergeben</span>
                </div>
            </div>

            <div class="numbers-grid" id="numbersGrid">
                <?php foreach ($numbers as $n): 
                    $numStr = str_pad((string)$n['nummer'], 3, '0', STR_PAD_LEFT);
                    $info = '';
                    if ($n['status'] === 'reserviert') {
                        $info = $n['reserviert_fuer'];
                    } elseif ($n['status'] === 'vergeben') {
                        $info = $n['vorname'] . ' ' . $n['nachname'];
                    }
                ?>
                <button type="button" class="num-box status-<?php echo escape((string)$n['status']); ?><?php echo $numbers_interactive ? '' : ' readonly'; ?>"
                     data-status="<?php echo escape((string)$n['status']); ?>"
                     data-info="<?php echo escape(strtolower($info)); ?>"
                     data-info-raw="<?php echo escape($info); ?>"
                     data-num="<?php echo (int)$n['nummer']; ?>"
                     aria-label="Startnummer <?php echo escape($numStr); ?>, Status: <?php echo escape((string)$n['status']); ?>"
                     <?php echo $numbers_interactive ? '' : 'disabled'; ?>>
                    <span class="number"><?php echo escape($numStr); ?></span>
                    <span class="info" title="<?php echo escape($info); ?>"><?php echo $info === '' ? 'Frei' : escape($info); ?></span>
                </button>
                <?php endforeach; ?>
            </div>
        </div>
        </div>
        </div>
      </div>
    </div>

    <!-- Modal für Block-Reservierung -->
    <div id="modalReserve" class="modal-overlay" role="dialog" aria-modal="true" aria-hidden="true">
      <div class="modal-panel modal-panel--500" >
        <div class="modal-header">
          <h2 class="modal-title">Nummern reservieren</h2>
          <button type="button" class="modal-close" data-modal-close aria-label="Schließen" title="Schließt den Reservierungsdialog">&times;</button>
        </div>
        <div class="u-mt-16">
          <p class="muted">Geben Sie einen Bereich ein. Für eine einzelne Nummer geben Sie bei Start und Ende dieselbe Zahl ein.</p>
          <form method="post" action="numbers.php" class="reg-form u-mt-15" >
              <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
              <input type="hidden" name="action" value="reserve" />
              <div class="reserve-form-row u-flex-gap" >
                  <div class="field u-flex-1" >
                      <label>Von Nummer</label>
                      <input type="number" name="start" min="1" max="999" required />
                  </div>
                  <div class="field u-flex-1" >
                      <label>Bis Nummer</label>
                      <input type="number" name="end" min="1" max="999" required />
                  </div>
              </div>
              <div class="field">
                  <label>Reserviert für (Teamname / Person)</label>
                  <input type="text" name="reserviert_fuer" required />
              </div>
              <div class="actions">
                  <button class="btn btn-primary" type="submit" title="Reserviert den eingegebenen Startnummernbereich">Reservieren</button>
              </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Modal für Einzel-Nummer Aktion (Freigeben/Zuweisen) -->
    <div id="modalNum" class="modal-overlay" role="dialog" aria-modal="true" aria-hidden="true">
      <div class="modal-panel modal-panel--680" >
        <div class="modal-header">
          <h2 class="modal-title">Startnummer <span id="m_num"></span></h2>
          <button type="button" class="modal-close" data-modal-close aria-label="Schließen" title="Schließt den Startnummerndialog">&times;</button>
        </div>
        <div class="u-mt-16">
          <div id="m_info_box" class="num-info-box"></div>
          
          <form method="post" action="numbers.php" class="reg-form" id="freeForm">
              <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
              <input type="hidden" name="action" id="m_action_input" value="free" />
              <input type="hidden" name="nummer" id="m_num_input" value="" />
              
              <div id="m_assign_box" class="u-hidden u-mb-15">
                  <label><strong>Teilnehmer zuweisen:</strong></label>
                  <p class="assign-help">Es werden nur Teilnehmer ohne vorhandene Startnummer angezeigt.</p>
                  <input type="text" id="t_search" placeholder="Name suchen..." class="field num-team-search" >
                  <select name="t_id" id="t_select" size="12" class="field u-w-full-box" >
                      <option value="">-- Bitte wählen --</option>
                      <?php foreach($teilnehmer_list as $t): ?>
                          <option value="<?php echo $t['id']; ?>"><?php echo escape($t['nachname'] . ', ' . $t['vorname'] . ($t['teamname'] ? ' | Team: ' . $t['teamname'] : ' | Einzel') . ' | ' . ((int)($t['bezahlt'] ?? 0) === 1 ? 'bezahlt' : 'offen')); ?></option>
                      <?php endforeach; ?>
                  </select>
              </div>

              <div class="actions" id="m_actions">
                  <button class="btn btn-yellow" type="submit" id="btn_free" title="Gibt die aktuelle Startnummer wieder frei (entfernt die Reservierung)">Nummer freigeben</button>
                  <button class="btn btn-primary u-hidden" type="submit" id="btn_assign"  title="Weist die Startnummer dem ausgewählten Teilnehmer zu">Nummer zuweisen</button>
              </div>
          </form>
        </div>
      </div>
    </div>

    <script src="<?php echo escape($assetBase . '/assets/theme-toggle.js'); ?>?v=<?php echo escape(app_asset_version('assets/theme-toggle.js')); ?>"></script>
    <script src="<?php echo escape($assetBase . '/assets/numbers.js'); ?>?v=<?php echo escape(app_asset_version('assets/numbers.js')); ?>"></script>
    <script src="<?php echo escape($assetBase . '/assets/app.js'); ?>?v=<?php echo escape(app_asset_version('assets/app.js')); ?>"></script>
    <?php echo bug_report_fab($pdo); ?>
  </body>
</html>
