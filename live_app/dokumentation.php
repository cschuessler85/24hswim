<?php
/**
 * @doc-file
 * @doc-id live_app.dokumentation
 * @doc-kind page-controller
 * @doc-purpose Stellt die mitgelieferte Projekt-Dokumentation login-geschuetzt als Uebersichtsseite
 *             und als whitelist-gepruefte Einzeldatei-Auslieferung bereit.
 * @doc-entry HTTP-Aufruf ueber den Wrapper live_web/dokumentation.php.
 * @doc-input Session/Berechtigung sowie optionaler Parameter ?d=<key> fuer eine Einzeldatei.
 * @doc-output HTML-Uebersichtsseite oder eine einzelne Dokumentationsdatei mit passendem Content-Type.
 * @doc-side-effects Liest ausschliesslich Dateien aus dem docs-Verzeichnis; keine Schreibzugriffe.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/functions.php';

// @doc-section documentation-access-gate
// @doc-purpose Schuetzt die Dokumentation: nur angemeldete Benutzer erhalten Zugriff.
if (!auth_is_logged_in($pdo)) {
    header('Location: admin.php');
    exit;
}

/**
 * Ermittelt das Verzeichnis der mitgelieferten Dokumentation.
 *
 * @doc-function live_app.dokumentation.docs_root
 * @doc-purpose Lokalisiert den docs-Ordner robust ueber die optionale Umgebungsvariable DOCS_ROOT
 *           oder bekannte Kandidatenpfade relativ zum Projektwurzelverzeichnis.
 * @doc-return ?string Absoluter Pfad zum docs-Verzeichnis oder null, wenn keines gefunden wurde.
 *
 * @return ?string Absoluter Pfad zum docs-Verzeichnis oder null.
 */
function dokumentation_docs_root(): ?string
{
    $candidates = [];
    $envRoot = getenv('DOCS_ROOT');
    if (is_string($envRoot) && $envRoot !== '') {
        $candidates[] = $envRoot;
    }
    // Projektwurzel liegt eine Ebene ueber dem privaten App-Verzeichnis (live_app/).
    $candidates[] = dirname(__DIR__) . '/docs';
    $candidates[] = __DIR__ . '/docs';

    foreach ($candidates as $candidate) {
        $real = realpath($candidate);
        if ($real !== false && is_dir($real)) {
            return $real;
        }
    }
    return null;
}

/**
 * Liefert den Katalog der verfuegbaren Dokumente, gruppiert fuer die Uebersichtsseite.
 *
 * @doc-function live_app.dokumentation.catalog
 * @doc-purpose Definiert die Whitelist der auslieferbaren Dokumente (fester Schluessel -> fester Dateiname).
 * @doc-return array Zuordnung von Gruppenname zu Liste aus key/file/title/hint.
 *
 * @return array Zuordnung von Gruppenname zu Dokumentenlisten.
 */
function dokumentation_catalog(): array
{
    // @doc-note Whitelist: Ausgeliefert werden ausschliesslich diese fest hinterlegten Dateinamen.
    //           Es werden niemals benutzerdefinierte Pfade verwendet (kein Path-Traversal).
    return [
        'Handbuch & Einstieg' => [
            ['key' => 'benutzerhandbuch', 'file' => 'BENUTZERHANDBUCH.html', 'title' => 'Handbuch für Helfer', 'hint' => 'Schritt-für-Schritt-Anleitung für die Arbeit am Beckenrand (offline nutzbar).'],
            ['key' => 'bedienungsanleitung', 'file' => 'BEDIENUNGSANLEITUNG.md', 'title' => 'Bedienungsanleitung (Click-to-Click)', 'hint' => 'Kurzanleitung der wichtigsten Klickwege.'],
            ['key' => 'dokumentation', 'file' => 'DOKUMENTATION.html', 'title' => 'Softwaredokumentation & Bedienungsanleitung', 'hint' => 'Gesamtdokumentation mit Bedien- und Softwareteil.'],
            ['key' => 'erstinbetriebnahme', 'file' => 'CHECK_DECK_ERSTINBETRIEBNAHME.md', 'title' => 'Erstinbetriebnahme-Analyse', 'hint' => 'Prüfliste und Hinweise zur Erstinbetriebnahme.'],
        ],
        'Technik & Betrieb' => [
            ['key' => 'tech-reference', 'file' => 'TECH_REFERENCE.md', 'title' => 'Technische Referenz', 'hint' => 'Module, Endpunkte und Datenmodell aus dem Quellcode abgeleitet.'],
            ['key' => 'software-doku', 'file' => 'SOFTWARE-DOKU.md', 'title' => 'Technische Softwaredokumentation', 'hint' => 'Bausteine und Automatismen der Doku-Pipeline.'],
            ['key' => 'schnittstelle-lanecounter', 'file' => 'SCHNITTSTELLE_LANECOUNTER.md', 'title' => 'Schnittstelle Check Deck ↔ LaneCounter', 'hint' => 'Datenfluss und Felder der Brücke.'],
            ['key' => 'funktionsdiagramm', 'file' => 'funktionsdiagramm.html', 'title' => 'Interaktive Architektur-Visualisierung', 'hint' => 'Funktionsdiagramm des Systems.'],
            ['key' => 'server-struktur', 'file' => 'SERVER_STRUKTUR.html', 'title' => 'Server-Struktur & Rechtekonzept', 'hint' => 'Verzeichnisbaum, Pfade und chmod/chown-Konzept des Servers.'],
        ],
        'Lernen & Selbsttest' => [
            ['key' => 'wissenstest', 'file' => 'WISSENSTEST.html', 'title' => 'Wissenstest (Check Deck, LaneCounter, MariaDB)', 'hint' => 'Interaktiver Selbsttest mit Themenauswahl, Schwierigkeit und Auswertung.'],
        ],
        'Test & Simulation' => [
            ['key' => 'server-testanleitung', 'file' => 'SERVER_TESTANLEITUNG.md', 'title' => 'Server-Testanleitung', 'hint' => 'Vollständige Testschritte für Check Deck und LaneCounter.'],
            ['key' => 'event-day-simulation', 'file' => 'EVENT_DAY_SIMULATION.md', 'title' => 'Veranstaltungstag-Simulation', 'hint' => 'Simulation eines kompletten Veranstaltungstages.'],
            ['key' => 'test-stress-report', 'file' => 'TEST_STRESS_REPORT.md', 'title' => 'Test-, Last-, Stress- und Resilienz-Bericht', 'hint' => 'Ergebnisse und Vorgehen der Test- und Lastläufe.'],
        ],
    ];
}

/**
 * Bildet den Katalog auf eine flache Whitelist (key => Dateiname) ab.
 *
 * @doc-function live_app.dokumentation.whitelist
 * @doc-purpose Ermoeglicht die schnelle Pruefung eines angeforderten Dokumentschluessels.
 * @doc-return array Zuordnung von Schluessel zu festem Dateinamen.
 *
 * @return array Zuordnung von Schluessel zu Dateiname.
 */
function dokumentation_whitelist(): array
{
    $map = [];
    foreach (dokumentation_catalog() as $documents) {
        foreach ($documents as $doc) {
            $map[(string)$doc['key']] = (string)$doc['file'];
        }
    }
    return $map;
}

/**
 * Ermittelt den passenden Content-Type zu einem Dateinamen.
 *
 * @doc-function live_app.dokumentation.content_type
 * @doc-purpose Liefert einen sicheren Standard-MIME-Typ fuer die Auslieferung.
 * @doc-param string $file Dateiname.
 * @doc-return string Content-Type inkl. Zeichensatz.
 *
 * @param string $file Dateiname.
 * @return string Content-Type inkl. Zeichensatz.
 */
function dokumentation_content_type(string $file): string
{
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return match ($ext) {
        'html', 'htm' => 'text/html; charset=utf-8',
        'md', 'txt' => 'text/plain; charset=utf-8',
        'pdf' => 'application/pdf',
        'svg' => 'image/svg+xml',
        default => 'application/octet-stream',
    };
}

$docs_root = dokumentation_docs_root();
$requested_key = isset($_GET['d']) ? (string)$_GET['d'] : '';

// @doc-section documentation-file-dispatch
// @doc-purpose Liefert eine einzelne, whitelist-gepruefte Dokumentationsdatei aus.
if ($requested_key !== '') {
    $whitelist = dokumentation_whitelist();
    $doc_file = $whitelist[$requested_key] ?? null;

    // @doc-note Nur bekannte Schluessel und Dateien innerhalb des docs-Verzeichnisses werden ausgeliefert.
    $resolved = null;
    if ($docs_root !== null && is_string($doc_file)) {
        $candidate = realpath($docs_root . '/' . $doc_file);
        if ($candidate !== false && is_file($candidate)
            && str_starts_with($candidate, $docs_root . DIRECTORY_SEPARATOR)) {
            $resolved = $candidate;
        }
    }

    if ($resolved === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Dokument nicht gefunden.';
        exit;
    }

    header('Content-Type: ' . dokumentation_content_type($resolved));
    header('Content-Length: ' . (string)filesize($resolved));
    header('Content-Disposition: inline; filename="' . basename($resolved) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($resolved);
    exit;
}

$assetBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$assetBase = $assetBase === '' ? '' : $assetBase;
$current_user = auth_current_user($pdo);
$current_username = (string)($current_user['username'] ?? ($_SESSION['username'] ?? 'Admin'));
$current_role = (string)($current_user['role'] ?? ($_SESSION['role'] ?? 'admin'));
$doc_groups = dokumentation_catalog();
?>
<!doctype html>
<html lang="de" data-theme="light">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Dokumentation – <?php echo escape(EVENT_NAME); ?> (<?php echo escape(ORG_NAME); ?>)</title>
    <link rel="stylesheet" href="<?php echo escape($assetBase . '/assets/style.css'); ?>?v=<?php echo escape(app_asset_version('assets/style.css')); ?>" />
    <?php echo user_prefs_island_html($pdo, $current_user ?? null); ?>
    <script src="<?php echo escape($assetBase . '/assets/theme-init.js'); ?>?v=<?php echo escape(app_asset_version('assets/theme-init.js')); ?>"></script>
  </head>
  <body>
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
            <span>Dokumentation</span>
            <span>Handbuch, Technik-Referenz und Testberichte</span>
          </h1>
        </header>

        <div class="page-shell">
          <aside class="page-sidebar">
            <div class="panel sidebar-panel">
              <div class="sidebar-copy">
                <p class="sidebar-label">Dokumentation</p>
                <h2 class="sidebar-title">Projekt-Unterlagen</h2>
                <p class="sidebar-subtitle">Jedes Dokument öffnet in einem neuen Tab und ist ohne Internet nutzbar.</p>
              </div>
              <div class="admin-session-info">
                <span>Angemeldet als: <strong><?php echo escape($current_username); ?></strong></span>
                <span class="admin-session-badge"><?php echo escape($current_role); ?></span>
              </div>
              <div class="sidebar-links">
                <form method="post" action="admin.php" class="u-inline"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>"><button type="submit" class="btn btn-secondary" title="Von der Verwaltung abmelden">Abmelden</button></form>
              </div>
            </div>
          </aside>

          <div class="page-main">
            <?php echo app_back_button($assetBase . '/admin.php'); ?>
            <?php if ($docs_root === null): ?>
              <div class="alert alert-error">
                <strong>Hinweis:</strong> Das Dokumentationsverzeichnis wurde auf diesem Server nicht gefunden.
              </div>
            <?php else: ?>
              <?php foreach ($doc_groups as $group_title => $documents): ?>
                <div class="panel">
                  <h2 class="u-mt-0"><?php echo escape((string)$group_title); ?></h2>
                  <div class="sidebar-links">
                    <?php foreach ($documents as $doc): ?>
                      <a
                        class="btn btn-secondary"
                        href="<?php echo escape($assetBase . '/dokumentation.php?d=' . urlencode((string)$doc['key'])); ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                        title="<?php echo escape((string)$doc['hint']); ?>"
                      ><?php echo escape((string)$doc['title']); ?></a>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  </body>
</html>
