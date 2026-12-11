<?php
/**
 * @doc-file
 * @doc-id live_app.bridge
 * @doc-kind page-controller
 * @doc-purpose Verwaltungsseite der LaneCounter-Bruecke: zeigt Status und verwaiste Zeilen der Live-Tabelle
 *             schwimmer und erlaubt einen sofortigen Abgleich sowie das Aufraeumen harmloser Zeilen.
 * @doc-entry HTTP-Aufruf durch berechtigte Benutzer (participants.edit).
 * @doc-input Gemeinsame MySQL-Datenbank; die Bruecke nutzt den eigenen DB-Benutzer LC_DB_USER/LC_DB_PASS
 *            (auf dem VPS cd_bridge).
 * @doc-output Statusuebersicht und Ergebnismeldungen als HTML.
 * @doc-side-effects Loest auf Anforderung lc_bridge_sync() bzw. lc_bridge_cleanup_harmless() aus.
 * @doc-note Mobile-first: die Seite ist ohne Laptop bedienbar (Viewport-Meta, umbruchfaehige Karten/Tabellen).
 * @doc-note Aenderungen laufen ausschliesslich ueber POST und sind durch CSRF-Token geschuetzt.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/functions.php';

// @doc-section access-control
// @doc-purpose Der Abgleich veraendert die Live-Stammdaten und ist daher auf Rollen mit Bearbeitungsrecht beschraenkt.
if (!auth_can($pdo, 'participants.edit')) {
    http_response_code(403);
    echo 'Zugriff verweigert.';
    exit;
}

$currentUser = auth_current_user($pdo);
$currentUsername = (string)($currentUser['username'] ?? ($_SESSION['username'] ?? 'Admin'));
$currentRole = (string)($currentUser['role'] ?? ($_SESSION['role'] ?? 'admin'));
$assetBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$assetBase = $assetBase === '' ? '' : $assetBase;
$is_standalone = isset($_GET['standalone']) && (string)$_GET['standalone'] === '1';

$errorMessage = '';
$successMessage = '';
$configured = lc_bridge_configured();
$bridgePdo = null;
$overview = null;

if ($configured) {
    try {
        $bridgePdo = lc_bridge_connect();
    } catch (Throwable $e) {
        app_log_error('LaneCounter-Brücke: Verbindungsaufbau fehlgeschlagen: ' . $e->getMessage());
        $errorMessage = 'Verbindung zum LaneCounter fehlgeschlagen. Bitte später erneut versuchen.';
    }
} else {
    $errorMessage = 'Die Brücke ist nicht konfiguriert. Bitte LC_DB_USER und LC_DB_PASS in der Konfiguration hinterlegen.';
}

// @doc-section actions
// @doc-purpose Sofortiger Abgleich bzw. Aufraeumen harmloser Zeilen, jeweils CSRF-geschuetzt und nur per POST.
$action = isset($_POST['action']) ? (string)$_POST['action'] : '';
if ($bridgePdo !== null && $action !== '') {
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
    } elseif ($action === 'run') {
        try {
            $result = lc_bridge_sync($bridgePdo, $pdo);
            $successMessage = sprintf(
                'Brücke ausgeführt: %d angelegt, %d aktualisiert, %d übernommen, %d zurückgesetzt, %d entfernt, %d Bahnenstand übertragen, %d Bahn-Ereignisse gespiegelt.',
                (int)$result['inserted'],
                (int)$result['updated'],
                (int)$result['adopted'],
                (int)$result['reset'],
                (int)$result['removed'],
                (int)$result['carried'],
                (int)($result['events'] ?? 0)
            );
            $paths = lc_bridge_paths();
            if (is_array($paths)) {
                @touch($paths['marker']);
            }
        } catch (Throwable $e) {
            app_log_error('LaneCounter-Brücke: Synchronisation fehlgeschlagen: ' . $e->getMessage());
            $errorMessage = 'Brücke fehlgeschlagen. Bitte später erneut versuchen.';
        }
    } elseif ($action === 'cleanup') {
        try {
            $removed = lc_bridge_cleanup_harmless($bridgePdo);
            $successMessage = $removed . ' harmlose Zeile(n) ohne Bahnen entfernt.';
        } catch (Throwable $e) {
            app_log_error('LaneCounter-Brücke: Aufräumen fehlgeschlagen: ' . $e->getMessage());
            $errorMessage = 'Aufräumen fehlgeschlagen. Bitte später erneut versuchen.';
        }
    }
}

if ($bridgePdo !== null) {
    try {
        $overview = lc_bridge_overview($bridgePdo);
    } catch (Throwable $e) {
        app_log_error('LaneCounter-Brücke: Statusermittlung fehlgeschlagen: ' . $e->getMessage());
        $errorMessage = 'Status konnte nicht ermittelt werden. Bitte später erneut versuchen.';
    }
}

// @doc-note Der letzte Lauf wird aus der Markerdatei des gedrosselten Hintergrundlaufs abgeleitet.
$storageWritable = is_dir(APP_ROOT . '/storage') && is_writable(APP_ROOT . '/storage');
$lastRun = null;
if ($configured) {
    $paths = lc_bridge_paths();
    if (is_array($paths) && is_file($paths['marker'])) {
        $lastRun = (int)@filemtime($paths['marker']);
    }
}
?>
<!doctype html>
<html lang="de" data-theme="light">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>LaneCounter-Brücke</title>
  <link rel="stylesheet" href="<?= escape($assetBase . '/assets/style.css') ?>?v=<?= escape(app_asset_version('assets/style.css')) ?>">
  <meta name="csrf-token" content="<?= escape(csrf_token_get()) ?>">
  <?php echo user_prefs_island_html($pdo, $currentUser ?? null); ?>
  <script src="<?= escape($assetBase . '/assets/theme-init.js') ?>?v=<?= escape(app_asset_version('assets/theme-init.js')) ?>"></script>
  <link rel="stylesheet" href="<?= escape($assetBase . '/assets/bridge.css') ?>?v=<?= escape(app_asset_version('assets/bridge.css')) ?>">
</head>
<body>
  <div class="page">
    <div class="container">
      <div class="app-logo-bar">
        <picture>
          <source type="image/webp" srcset="<?= escape($assetBase . '/assets/check_deck_logo.webp') ?> 1600w" sizes="(max-width: 360px) 120px, 240px">
          <img src="<?= escape($assetBase . '/assets/check_deck_logo.jpg') ?>" alt="Check Deck – Dein Eventmanager" class="reg-logo" width="1600" height="893" decoding="async">
        </picture>
      </div>
      <header class="reg-header">
        <h1 class="reg-title">
          <span>Admin</span>
          <span>LaneCounter-Brücke</span>
          <span>Anmeldung &rarr; Zeitnahme</span>
        </h1>
      </header>

      <div class="page-shell<?php echo $is_standalone ? ' page-shell-standalone' : ''; ?>">
      <?php if (!$is_standalone): ?>
      <aside class="page-sidebar">
        <div class="panel sidebar-panel">
          <div class="sidebar-copy">
            <p class="sidebar-label">Brücke</p>
            <h2 class="sidebar-title">LaneCounter-Brücke</h2>
            <p class="sidebar-subtitle">Bezahlte Teilnehmer mit Startnummer in die Zeitnahme übernehmen und die Verbindung prüfen.</p>
          </div>
          <div class="hint admin-session-info u-m-0" >
            <span>Angemeldet als: <strong><?= escape($currentUsername) ?></strong></span>
            <span class="admin-session-badge"><?= escape($currentRole) ?></span>
          </div>
          <div class="sidebar-links">
            <button type="button" class="btn btn-secondary" id="theme_toggle" aria-pressed="false" title="Wechselt zwischen hellem und dunklem Design">Dunkelmodus</button>
            <a class="btn btn-secondary" href="admin.php" title="Wechselt zur Admin-Oberfläche">Admin</a>
            <a class="btn btn-secondary" href="dokumentation.php" target="_blank" rel="noopener noreferrer" title="Öffnet die Projekt-Dokumentation in einem neuen Tab">Dokumentation</a>
            <a class="btn btn-secondary" href="numbers.php" title="Öffnet die Startnummernverwaltung">Startnummern</a>
            <form method="post" action="admin.php" class="u-inline"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>"><button type="submit" class="btn btn-secondary" title="Von der Brücke abmelden">Abmelden</button></form>
          </div>
        </div>
      </aside>
      <?php endif; ?>

      <div class="page-main">
      <?php echo app_back_button('admin.php'); ?>
      <?php if ($errorMessage !== ''): ?>
        <div class="alert alert-error"><strong>Hinweis:</strong> <?= escape($errorMessage) ?></div>
      <?php endif; ?>

      <?php if ($successMessage !== ''): ?>
        <div class="alert alert--ok" ><strong>Erledigt.</strong> <?= escape($successMessage) ?></div>
      <?php endif; ?>

      <!-- @doc-section bridge-explainer -->
      <!-- @doc-purpose Erklaert die Funktionsweise der Bruecke als platzsparendes Ausklapp-Element. -->
      <!-- @doc-ui-flow bridge-explainer -->
      <!-- @doc-ui-step 1 Eingeklappt zeigt der Kopf nur die Ueberschrift "Wie die Brücke arbeitet". -->
      <!-- @doc-ui-step 2 Ein Klick auf den Kopf klappt den vollstaendigen Erklaertext auf. -->
      <!-- @doc-ui-result Der Erklaertext belegt erst auf Wunsch Platz; die Funktion ist reines HTML und damit auch ohne JavaScript verfuegbar. -->
      <details class="hint-box hint-box--collapsible">
        <summary class="hint-box-summary">Wie die Brücke arbeitet</summary>
        <div class="hint-box-body">
          Übernommen werden ausschließlich Teilnehmer, die <strong>bezahlt</strong> sind und eine <strong>Startnummer</strong> haben.
          Jede Nummer ist fest an genau einen Teilnehmer gebunden. Erhält eine Nummer einen neuen Teilnehmer,
          werden die Bahnen der vorherigen Person <strong>zurückgesetzt</strong>, damit keine Bahnen übernommen werden.
          Wird eine Nummer freigegeben oder die Zahlung entzogen, verschwindet die Zeile aus der Zeitnahme.
          Ohne Cron läuft die Brücke gedrosselt im Seitenaufruf; die Statusdaten zeigen den letzten Lauf.
        </div>
      </details>

      <?php if ($configured): ?>
        <div class="stats-grid">
          <div class="stat-card">
            <div class="stat-value"><?= $overview !== null ? (int)$overview['candidates'] : '–' ?></div>
            <div class="stat-label">Bezahlt + Startnr.</div>
          </div>
          <div class="stat-card">
            <div class="stat-value"><?= $overview !== null ? (int)$overview['live_rows'] : '–' ?></div>
            <div class="stat-label">Zeilen in Zeitnahme</div>
          </div>
          <div class="stat-card">
            <div class="stat-value stat-value--bound" ><?= $overview !== null ? (int)$overview['bound'] : '–' ?></div>
            <div class="stat-label">Gebundene Nummern</div>
          </div>
          <div class="stat-card">
            <div class="stat-value stat-value--orphan" ><?= $overview !== null ? count($overview['orphans']) : '–' ?></div>
            <div class="stat-label">Verwaiste Zeilen</div>
          </div>
        </div>

        <div class="panel u-mb-18" >
          <h2 class="u-mt-0">Status</h2>
          <p>
            Letzter Lauf:
            <strong><?= $lastRun !== null ? escape(date('d.m.Y H:i:s', $lastRun)) : 'noch keiner' ?></strong><br>
            Speicherverzeichnis schreibbar:
            <span class="badge <?= $storageWritable ? 'badge-ok' : 'badge-warn' ?>"><?= $storageWritable ? 'ja' : 'nein' ?></span>
          </p>
        </div>

        <div class="bridge-actions">
          <form method="post" action="bridge.php" class="u-inline">
            <input type="hidden" name="action" value="run">
            <input type="hidden" name="csrf_token" value="<?= escape(csrf_token_get()) ?>">
            <button class="btn btn-primary" type="submit" data-confirm="Brücke jetzt ausführen? Die Stammdaten der Zeitnahme werden aktualisiert." title="Führt den Abgleich mit der Zeitnahme sofort aus">
              Jetzt synchronisieren
            </button>
          </form>
          <?php if ($overview !== null && (int)$overview['harmless'] > 0): ?>
            <form method="post" action="bridge.php" class="u-inline">
              <input type="hidden" name="action" value="cleanup">
              <input type="hidden" name="csrf_token" value="<?= escape(csrf_token_get()) ?>">
              <button class="btn btn-secondary" type="submit" data-confirm="<?= (int)$overview['harmless'] ?> harmlose Zeile(n) ohne Bahnen entfernen?" title="Entfernt verwaiste Zeilen ohne Bahnen">
                Harmlose Zeilen aufräumen (<?= (int)$overview['harmless'] ?>)
              </button>
            </form>
          <?php endif; ?>
          <a class="btn btn-secondary" href="bridge.php" title="Lädt den Status neu">Aktualisieren</a>
        </div>

        <?php if ($overview !== null && !empty($overview['orphans'])): ?>
          <div class="panel">
            <h2>Verwaiste Zeilen (ohne bezahlten Teilnehmer) (<?= count($overview['orphans']) ?>)</h2>
            <p class="helper">Als harmlos gelten Zeilen ohne Bahnen. Zeilen mit Bahnen bleiben beim Aufräumen immer erhalten.</p>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr><th>Nummer</th><th>Name</th><th>Bahnen</th><th>Bewertung</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($overview['orphans'] as $orphan): ?>
                    <?php $orphanHarmless = (int)$orphan['bahnanzahl'] === 0; ?>
                    <tr>
                      <td><strong><?= (int)$orphan['nummer'] ?></strong></td>
                      <td><?= escape(trim((string)$orphan['vorname'] . ' ' . (string)$orphan['nachname'])) ?></td>
                      <td><?= (int)$orphan['bahnanzahl'] ?></td>
                      <td>
                        <span class="badge <?= $orphanHarmless ? 'badge-ok' : 'badge-warn' ?>">
                          <?= $orphanHarmless ? 'harmlos' : 'Bahnen vorhanden' ?>
                        </span>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php elseif ($overview !== null): ?>
          <div class="panel">
            <p class="helper">Keine verwaisten Zeilen. Die Zeitnahme enthält ausschließlich bezahlte Teilnehmer mit Startnummer.</p>
          </div>
        <?php endif; ?>
      <?php endif; ?>
      </div>
      </div>
    </div>
  </div>

  <script src="<?= escape($assetBase . '/assets/theme-toggle.js') ?>?v=<?= escape(app_asset_version('assets/theme-toggle.js')) ?>"></script>
  <script src="<?= escape($assetBase . '/assets/app.js') ?>?v=<?= escape(app_asset_version('assets/app.js')) ?>"></script>
  <?php echo bug_report_fab($pdo); ?>
</body>
</html>
