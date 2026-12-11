<?php
/**
 * @doc-file
 * @doc-id live_app.includes.functions
 * @doc-kind shared-library
 * @doc-purpose Bietet zentrale Hilfsfunktionen fuer Sicherheit, Authentifizierung, Registrierung, Teams, Analytics und Live-Auswertungen.
 * @doc-entry Wird von privaten PHP-Seiten und APIs eingebunden.
 * @doc-input PDO, Session, Umgebungswerte und Rohdaten aus der gemeinsamen Datenbank.
 * @doc-output Wiederverwendbare Fach- und Infrastruktur-Funktionen.
 * @doc-side-effects Liest Session und Umgebungswerte, erzeugt Tokens, sendet Requests und berechnet Auswertungen.
 */
declare(strict_types=1);

// @doc-section session-bootstrap-delegation
// @doc-purpose Diese Bibliothek startet bewusst keine eigene Session und definiert keine Session-Helfer.
// @doc-note Die Funktionen app_session_configured_path(), app_session_ensure_storage_dir(),
//           app_session_bootstrap_path(), safe_substr() sowie der Session-Start werden ausschliesslich in
//           includes/db_connect.php bereitgestellt (Single Source of Truth).
// @doc-note Reihenfolge: includes/db_connect.php wird vor includes/functions.php eingebunden. Diese Datei
//           bleibt auch isoliert ladbar, da sie beim Laden weder eine Session startet noch eine der
//           delegierten Funktionen aufruft und db_connect.php nur zur Laufzeit benoetigt.
// @doc-note Der multibyte-sichere Kurzhelfer safe_substr() wird von dieser Bibliothek intern genutzt und
//           muss daher zur Laufzeit durch includes/db_connect.php bereitgestellt sein.
// @doc-input Keine.
// @doc-output Keine.

// @doc-note ARCH-08: Zentrale Veranstaltungs-Konfiguration (EVENT_NAME, ORG_NAME, POOL_LENGTH_M, LANE_COUNT)
//           wird hier sichergestellt, damit auch Seiten, die nur functions.php einbinden (z. B. impressum.php),
//           die Konstanten zur Verfuegung haben. db_connect.php laedt dieselbe Datei bereits per require_once.
require_once __DIR__ . '/../config/event.php';

// @doc-section session-and-auth-bootstrap
// @doc-purpose Kapselt Session-Schutz, CSRF-Helfer und die grundlegende Login-Verwaltung.
/**
 * @doc-function live_app.includes.functions.escape
 * @doc-purpose Wandelt einen Wert HTML-sicher fuer die Ausgabe um.
 * @doc-param string|null $value Rohwert.
 * @doc-return string HTML-escaped Wert.
 * @doc-note SEC-17: Zentrale HTML-Ausgabe mit ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5. ENT_SUBSTITUTE
 *           ersetzt ungueltige Sequenzen statt einen Leerstring zu liefern; ENT_HTML5 deckt moderne
 *           Entitaeten ab. export_html()/tf_escape()/json_live_html() delegieren hierher.
 *
 * @param string|null $value Rohwert.
 * @return string HTML-escaped Wert.
 */
function escape(?string $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

// @doc-section navigation-helpers
// @doc-purpose Stellt einheitliche Navigations-Bausteine fuer die gesamte Oberflaeche bereit.
/**
 * @doc-function live_app.includes.functions.app_back_button
 * @doc-purpose Rendert den globalen Zurueck-Button mit serverseitigem Fallback-Ziel.
 * @doc-param string $fallbackUrl Ziel-URL, falls kein Verlaufseintrag vorhanden ist.
 * @doc-param string $label Sichtbare und vorgelesene Beschriftung.
 * @doc-return string HTML-Markup des Zurueck-Buttons.
 * @doc-note Ohne JavaScript greift der href als reines Fallback-Ziel; mit JavaScript uebernimmt
 *           window.appBack() (live_web/assets/app.js) und bevorzugt die Browser-Historie.
 *
 * @param string $fallbackUrl Ziel-URL fuer den Fallback (Standard: admin.php).
 * @param string $label Sichtbare Beschriftung (Standard: Zurueck).
 * @return string HTML-Markup.
 */
function app_back_button(string $fallbackUrl = 'admin.php', string $label = 'Zurück'): string
{
    $url = escape($fallbackUrl);
    $text = escape($label);

    return '<div class="app-back-bar">'
        . '<a class="app-back-btn" href="' . $url . '" data-app-back="' . $url . '"'
        . ' title="' . $text . '" aria-label="' . $text . '">'
        . '<span class="app-back-btn__icon" aria-hidden="true">&#8592;</span>'
        . '<span class="app-back-btn__label">' . $text . '</span>'
        . '</a></div>';
}

/**
 * @doc-function live_app.includes.functions.db_escape_like
 * @doc-purpose Entschaerft einen Suchbegriff fuer die Verwendung in einem SQL-LIKE-Muster.
 * @doc-param string $value Roher Suchbegriff.
 * @doc-return string Wert, in dem die Jokerzeichen % und _ sowie der Escape-Backslash maskiert sind.
 * @doc-note SEC-14: Maskiert % und _ mit Backslash. MySQL nutzt den Backslash als Standard-Escape fuer LIKE,
 *           daher erweitert eine Nutzereingabe wie "%" das Suchmuster nicht mehr. Werte bleiben parametrisiert.
 *
 * @param string $value Roher Suchbegriff.
 * @return string Maskierter Suchbegriff.
 */
function db_escape_like(string $value): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
}

// @doc-section asset-helpers
// @doc-purpose Sucht gemeinsame Frontend-Assets robust in privaten und oeffentlichen Projektpfaden und liefert eine stabile Versionskennung.
/**
 * @doc-function live_app.includes.functions.app_asset_candidate_paths
 * @doc-purpose Liefert die moeglichen absoluten Dateipfade fuer ein relatives Frontend-Asset.
 * @doc-param string $relativePath Relativer Asset-Pfad ab dem App-Verzeichnis.
 * @doc-return array Liste der Kandidatenpfade in Prioritaetsreihenfolge (live_web, danach App-Verzeichnis).
 * @doc-note ARCH-07: Single Source of Truth fuer Frontend-Assets ist live_web/. Der Pfad unterhalb von
 *           live_app/ (Duplikat) wird nur noch als letzter Ausweichkandidat geprueft, falls das Asset in
 *           einer aelteren Deployment-Variante ausschliesslich dort liegt.
 *
 * @param string $relativePath Relativer Asset-Pfad ab dem App-Verzeichnis.
 * @return array Liste der Kandidatenpfade in Prioritaetsreihenfolge (live_web, danach App-Verzeichnis).
 */
function app_asset_candidate_paths(string $relativePath): array
{
    $normalized = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $relativePath), DIRECTORY_SEPARATOR);
    $appRoot = dirname(__DIR__);
    $projectRoot = dirname($appRoot);

    return [
        $projectRoot . DIRECTORY_SEPARATOR . 'live_web' . DIRECTORY_SEPARATOR . $normalized,
        $appRoot . DIRECTORY_SEPARATOR . $normalized,
    ];
}

/**
 * @doc-function live_app.includes.functions.app_asset_real_path
 * @doc-purpose Ermittelt den ersten tatsaechlich vorhandenen Dateipfad eines Frontend-Assets.
 * @doc-param string $relativePath Relativer Asset-Pfad ab dem App-Verzeichnis.
 * @doc-return string|null Erster existierender Pfad oder null, wenn kein Kandidat existiert.
 *
 * @param string $relativePath Relativer Asset-Pfad ab dem App-Verzeichnis.
 * @return string|null Erster existierender Pfad oder null, wenn kein Kandidat existiert.
 */
function app_asset_real_path(string $relativePath): ?string
{
    foreach (app_asset_candidate_paths($relativePath) as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

/**
 * @doc-function live_app.includes.functions.app_asset_version
 * @doc-purpose Erzeugt eine cachebare Versionskennung aus dem Aenderungszeitpunkt eines Assets.
 * @doc-param string $relativePath Relativer Asset-Pfad ab dem App-Verzeichnis.
 * @doc-return string Versionskennung (Zeitstempel, 'present' oder 'missing').
 *
 * @param string $relativePath Relativer Asset-Pfad ab dem App-Verzeichnis.
 * @return string Versionskennung (Zeitstempel, 'present' oder 'missing').
 */
function app_asset_version(string $relativePath): string
{
    $realPath = app_asset_real_path($relativePath);
    if ($realPath === null) {
        return 'missing';
    }

    $mtime = @filemtime($realPath);
    if ($mtime === false) {
        return 'present';
    }

    return (string)((int)$mtime);
}

// @doc-section module-delegation
// @doc-purpose Die ehemalige Monolithdatei ist in Themenmodule aufgeteilt (ARCH-01). Sie werden hier
//             gebuendelt eingebunden, damit bestehende require-Aufrufe von functions.php unveraendert bleiben.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/webauthn.php';
require_once __DIR__ . '/registration.php';
require_once __DIR__ . '/live_analytics.php';

// @doc-section bug-report
// @doc-purpose Stellt einen auf jeder Seite sichtbaren Melde-Button bereit, ueber den Tester dem Entwickler
//             mit einem Klick eine vorbereitete Bug-Report-E-Mail senden koennen.
// @doc-note TEMPORAER (nur Testphase): Zum Entfernen diesen gesamten @doc-section bis Dateiende loeschen
//           und alle Aufrufe von bug_report_fab() in den Seiten entfernen.
// @doc-note SEC-16: Der Button ist striktes Opt-in. Er wird ausschliesslich ausgegeben, wenn
//           BUG_REPORT_ENABLED explizit auf 1/true/yes/on gesetzt ist. Empfaenger ist per BUG_REPORT_EMAIL aenderbar.
/**
 * @doc-function live_app.includes.functions.bug_report_fab
 * @doc-purpose Liefert das Markup eines schwebenden Melde-Buttons mit vorbereitetem mailto-Link zum Bug-Report.
 * @doc-return string Fertiges HTML (Stylesheet-Link und Anker) oder leerer String, wenn deaktiviert oder in einem eingebetteten Frame.
 * @doc-note Der Mailtext enthaelt die aufgerufene Seite, Uhrzeit und Browserkennung als Kontext,
 *           damit der Entwickler den Fehlerort schneller findet.
 * @doc-note In eingebetteten Frames (z. B. Admin-Inhalts-Iframe) wird bewusst nichts ausgegeben,
 *           damit die Melde-Moeglichkeit pro Seite nur einmal erscheint.
 *
 * @return string Fertiges HTML (Stylesheet-Link und Anker) oder leerer String.
 */
function bug_report_fab(): string
{
    // @doc-note Empfaenger: per Umgebungsvariable ueberschreibbar; die Rueckfalladresse ist ein
    //           neutraler Platzhalter, damit keine echte Adresse im Code steht.
    $defaultEmail = 'bugreport@example.org';

    // @doc-note SEC-16: Striktes Opt-in. Der Schalter BUG_REPORT_ENABLED ist die einzige Steuerung:
    //           ohne explizit gesetzten Wert (1/true/yes/on) wird nichts ausgegeben. Damit ist der
    //           temporaere Melde-Button auch auf dem VPS (APP_ENV=production) per Flag aktivierbar.
    $enabledRaw = getenv('BUG_REPORT_ENABLED');
    if ($enabledRaw === false) {
        $enabledRaw = $_ENV['BUG_REPORT_ENABLED'] ?? '';
    }
    $enabled = strtolower(trim((string)$enabledRaw));
    if (!in_array($enabled, ['1', 'true', 'yes', 'on'], true)) {
        return '';
    }

    $email = trim((string)(getenv('BUG_REPORT_EMAIL') ?: $defaultEmail));
    if ($email === '' || strpos($email, '@') === false) {
        return '';
    }

    // @doc-note Kein Button in eingebetteten Frames, damit er pro Seite nur einmal erscheint.
    if (strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')) === 'iframe') {
        return '';
    }

    // @doc-note SEC-08: Basis-URL stammt aus APP_ORIGIN statt aus dem (faelschbaren) Host-Header; die Query
    //           der aufgerufenen Seite wird entfernt, damit keine Parameter in den Mailtext gelangen.
    $origin = webauthn_expected_origin();
    $host = $origin !== '' ? (string)(parse_url($origin, PHP_URL_HOST) ?: '') : '';
    $requestPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $pageUrl = $origin !== '' ? $origin . $requestPath : $requestPath;

    $subject = 'Bug-Report 24h-Schwimmen' . ($host !== '' ? ' (' . $host . ')' : '');
    $body = "Beschreibung des Fehlers:\n\n\n---\nSeite: " . $pageUrl
        . "\nZeitpunkt: " . date('d.m.Y H:i:s')
        . "\nBrowser: " . (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $href = 'mailto:' . $email
        . '?subject=' . rawurlencode($subject)
        . '&body=' . rawurlencode($body);

    // @doc-note ARCH-01: Die Styles des Buttons liegen als eigenes Asset vor (live_web/assets/bug-report.css);
    //           hier wird nur noch ein <link> ausgegeben, damit die Seiten ohne Inline-<style> auskommen.
    // @doc-note Der Basis-Pfad wird aus dem aufgerufenen Skript abgeleitet und entfernt zugleich ein
    //           etwaiges /dashboard/-Segment, damit auch die Dashboard-Unterseiten den Webroot treffen.
    $scriptPath = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $webBase = rtrim((string)preg_replace('#/(?:dashboard/)?[^/]+\.php$#', '', $scriptPath), '/');
    $cssHref = $webBase . '/assets/bug-report.css?v=' . rawurlencode(app_asset_version('assets/bug-report.css'));

    return '<link rel="stylesheet" href="' . escape($cssHref) . '">'
        . '<a class="bug-report-fab" href="' . escape($href) . '" title="Fehler an den Entwickler melden" rel="noopener">🐞 Bug melden</a>';
}


