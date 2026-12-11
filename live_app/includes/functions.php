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
require_once __DIR__ . '/app_settings.php';
require_once __DIR__ . '/user_prefs_endpoints.php';

// @doc-section bug-report
// @doc-purpose Stellt auf jeder (angemeldeten) Seite einen dezenten Melde-Button bereit, ueber den Tester
//             dem Entwickler eine Fehlerbeschreibung samt optionalem Screenshot senden koennen; der Versand
//             laeuft serverseitig ueber live_app/bug_report.php (PHP mail(), MIME-Multipart).
// @doc-note TEMPORAER (nur Testphase): Zum Entfernen diesen gesamten @doc-section bis Dateiende loeschen
//           und alle Aufrufe von bug_report_fab() in den Seiten entfernen.
// @doc-note SEC-16: Der Meldeweg ist striktes Opt-in. Er erscheint nur, wenn (a) der globale Schalter
//           bug_report_enabled in app_settings aktiv ist (Vorbelegung aus BUG_REPORT_ENABLED), (b) eine
//           Empfaengeradresse per BUG_REPORT_EMAIL gesetzt ist und (c) der Betrachter angemeldet ist.

/**
 * Prueft, ob der Meldeweg global aktiviert ist.
 *
 * @doc-function live_app.includes.functions.bug_report_is_enabled
 * @doc-purpose Ermittelt den aktiven Zustand des Meldewegs: Der Datenbank-Schalter app_settings
 *           (bug_report_enabled) hat Vorrang; ohne Datenbank gilt der Umgebungswert BUG_REPORT_ENABLED.
 * @doc-param PDO|null $pdo Aktive Datenbankverbindung oder null.
 * @doc-return bool True, wenn der Meldeweg aktiv ist.
 * @doc-side-effects Liest app_settings; Fehler werden nur protokolliert.
 *
 * @param PDO|null $pdo Aktive Datenbankverbindung oder null.
 * @return bool True, wenn aktiv.
 */
function bug_report_is_enabled(?PDO $pdo): bool
{
    $raw = getenv('BUG_REPORT_ENABLED');
    if ($raw === false) {
        $raw = $_ENV['BUG_REPORT_ENABLED'] ?? '';
    }
    $envDefault = in_array(strtolower(trim((string)$raw)), ['1', 'true', 'yes', 'on'], true);

    if ($pdo instanceof PDO) {
        return app_setting_bool($pdo, 'bug_report_enabled', $envDefault);
    }
    return $envDefault;
}

/**
 * Liefert die konfigurierte Empfaengeradresse fuer Bug-Reports.
 *
 * @doc-function live_app.includes.functions.bug_report_recipient
 * @doc-purpose Liest die Zieladresse aus BUG_REPORT_EMAIL; ohne gueltige Adresse bleibt der Meldeweg aus.
 * @doc-return string Empfaengeradresse oder Leerstring, wenn nicht konfiguriert.
 *
 * @return string Empfaengeradresse oder Leerstring.
 */
function bug_report_recipient(): string
{
    $email = trim((string)(getenv('BUG_REPORT_EMAIL') ?: ''));
    if ($email === '') {
        $email = trim((string)($_ENV['BUG_REPORT_EMAIL'] ?? ''));
    }
    if ($email === '' || strpos($email, '@') === false) {
        return '';
    }
    return $email;
}

/**
 * @doc-function live_app.includes.functions.bug_report_fab
 * @doc-purpose Liefert das Markup des schwebenden Melde-Buttons inklusive Melde-Dialog und der beiden
 *             zugehoerigen Assets (bug-report.css, bug-report.js).
 * @doc-param PDO|null $pdo Aktive Datenbankverbindung, um globalen Schalter und Anmeldung zu pruefen.
 * @doc-return string Fertiges HTML oder leerer String, wenn deaktiviert, nicht angemeldet oder in einem Frame.
 * @doc-note In eingebetteten Frames (z. B. Admin-Inhalts-Iframe) wird bewusst nichts ausgegeben,
 *           damit die Melde-Moeglichkeit pro Seite nur einmal erscheint.
 *
 * @param PDO|null $pdo Aktive Datenbankverbindung oder null.
 * @return string Fertiges HTML oder leerer String.
 */
function bug_report_fab(?PDO $pdo = null): string
{
    if (!bug_report_is_enabled($pdo)) {
        return '';
    }
    if (bug_report_recipient() === '') {
        return '';
    }

    // @doc-note Nur angemeldete Benutzer duerfen melden; oeffentliche Seiten bleiben ohne Meldeweg.
    $currentUser = ($pdo instanceof PDO) ? auth_current_user($pdo) : null;
    if ($pdo instanceof PDO && $currentUser === null) {
        return '';
    }

    // @doc-note Kein Button in eingebetteten Frames, damit er pro Seite nur einmal erscheint.
    if (strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')) === 'iframe') {
        return '';
    }

    // @doc-note Persoenliche Vorbelegung des E-Mail-Schalters aus den servergespeicherten Profil-Einstellungen.
    $emailPref = true;
    if ($pdo instanceof PDO && $currentUser !== null) {
        $state = user_prefs_load($pdo, (int)($currentUser['id'] ?? 0));
        $emailPref = (bool)($state['prefs']['bug_report_email'] ?? true);
    }

    // @doc-note Der Basis-Pfad wird aus dem aufgerufenen Skript abgeleitet und entfernt zugleich ein
    //           etwaiges /dashboard/-Segment, damit auch die Dashboard-Unterseiten den Webroot treffen.
    $scriptPath = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $webBase = rtrim((string)preg_replace('#/(?:dashboard/)?[^/]+\.php$#', '', $scriptPath), '/');
    $cssHref = $webBase . '/assets/bug-report.css?v=' . rawurlencode(app_asset_version('assets/bug-report.css'));
    $jsHref = $webBase . '/assets/bug-report.js?v=' . rawurlencode(app_asset_version('assets/bug-report.js'));
    $endpoint = $webBase . '/bug_report.php';
    $pageUrl = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

    $html = '<link rel="stylesheet" href="' . escape($cssHref) . '">';
    $html .= '<script defer src="' . escape($jsHref) . '"></script>';
    $html .= '<button type="button" class="bug-report-fab" data-bug-report-open'
        . ' data-bug-report-endpoint="' . escape($endpoint) . '"'
        . ' data-bug-report-page="' . escape($pageUrl) . '"'
        . ' aria-haspopup="dialog" title="Fehler an den Entwickler melden">🐞 Bug melden</button>';
    $html .= '<div class="bug-report-dialog" id="bug_report_dialog" role="dialog" aria-modal="true"'
        . ' aria-labelledby="bug_report_title" hidden>';
    $html .= '<div class="bug-report-dialog__backdrop" data-bug-report-close></div>';
    $html .= '<div class="bug-report-dialog__panel" role="document">';
    $html .= '<h2 class="bug-report-dialog__title" id="bug_report_title">Fehler melden</h2>';
    $html .= '<p class="muted u-m-block-10">Beschreibe den Fehler möglichst genau. Optional kannst du einen Screenshot des Bildschirms anhängen.</p>';
    $html .= '<form id="bug_report_form" novalidate>';
    $html .= '<input type="hidden" name="csrf_token" value="' . escape(csrf_token_get()) . '">';
    $html .= '<div class="field"><label for="bug_report_description">Beschreibung</label>'
        . '<textarea id="bug_report_description" name="description" rows="5" maxlength="5000"'
        . ' placeholder="Was ist passiert? Was hast du erwartet?" required></textarea></div>';
    $html .= '<div class="field"><label for="bug_report_screenshot">Screenshot (optional)</label>'
        . '<input type="file" id="bug_report_screenshot" name="screenshot" accept="image/png,image/jpeg,image/webp">'
        . '<div class="bug-report-capture">'
        . '<button type="button" class="btn btn-secondary" data-bug-report-capture>Screenshot aufnehmen</button>'
        . '<span class="muted" data-bug-report-capture-hint></span>'
        . '</div>'
        . '<div class="bug-report-preview" data-bug-report-preview hidden></div></div>';
    $html .= '<label class="bug-report-email-toggle"><input type="checkbox" name="send_email" value="1"'
        . ($emailPref ? ' checked' : '') . '> <span>Bericht per E-Mail an den Entwickler senden</span></label>';
    $html .= '<div class="actions"><button type="submit" class="btn btn-primary" data-bug-report-submit>Bericht senden</button>'
        . '<button type="button" class="btn btn-secondary" data-bug-report-close>Abbrechen</button></div>';
    $html .= '<p class="muted bug-report-dialog__status" role="status" aria-live="polite" data-bug-report-status></p>';
    $html .= '</form></div></div>';

    return $html;
}
