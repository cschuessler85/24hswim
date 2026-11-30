<?php
/**
 * @doc-file
 * @doc-id tests.security.sec1_headers_csp
 * @doc-kind test-suite
 * @doc-purpose Prueft die HTTP-Sicherheits-Header (X-Frame-Options/CSP frame-ancestors, nosniff, CSP) auf
 *             oeffentlichen und geschuetzten Seiten sowie Cache-Control: no-store auf sensiblen Endpunkten.
 * @doc-entry CLI: php tests/security/sec1_headers_csp.php
 * @doc-input TH_BASE_URL, Testkonten fuer die no-store-Gegenprobe (TH_USER_VIEWER/TH_USER_ADMIN).
 * @doc-output JSON-Ergebnis (tests/_results/security_sec1_headers_csp.json) inkl. Findings.
 * @doc-side-effects Fuehrt nur lesende HTTP-Anfragen aus; keine Datenbankaenderungen.
 * @doc-note Die Header werden in der Produktion vom Webserver (live_web/.htaccess bzw. nginx) gesetzt,
 *           nicht von PHP. Fehlende Header zeigen daher auf eine Fehlkonfiguration der Serverebene.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('security/sec1_headers_csp', 'Sicherheits-Header und CSP auf oeffentlichen und geschuetzten Seiten');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Liest einen Antwort-Header case-insensitiv aus (http.php liefert lowercase-Schluessel).
 *
 * @doc-function tests.security.sec1.header
 * @doc-purpose Robustes Auslesen eines Header-Werts.
 * @param array<string,string> $headers Headerarray.
 * @param string $name Headername.
 * @return string Wert oder Leerstring.
 */
function sec1_header(array $headers, string $name): string
{
    $name = strtolower($name);
    foreach ($headers as $k => $v) {
        if (strtolower((string)$k) === $name) {
            return (string)$v;
        }
    }
    return '';
}

/**
 * Erkennt den angemeldeten Zustand anhand der Admin-Seite.
 *
 * @doc-function tests.security.sec1.logged_in
 * @doc-purpose Unterscheidet Login-Formular von authentifizierter Ansicht.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @return bool true, wenn angemeldet.
 */
function sec1_logged_in(string $cookies, string $base): bool
{
    $r = th_http('GET', $base . '/admin.php', ['cookies' => $cookies, 'follow' => true]);
    if ($r['status'] === 0) {
        return false;
    }
    if (str_contains($r['body'], 'name="login_username"')) {
        return false;
    }
    return str_contains($r['body'], 'logout') || str_contains($r['body'], 'Abmelden');
}

// --- 1) Header auf oeffentlichen und geschuetzten Seiten ---------------------
$pages = [
    'index.php' => $base . '/index.php',
    'admin.php' => $base . '/admin.php',
    'export.php' => $base . '/export.php',
];

$unsafeInlineScript = [];
$unsafeInlineStyle = [];

foreach ($pages as $label => $url) {
    $r = th_http('GET', $url, ['follow' => true, 'timeout' => 12]);
    if ($r['status'] === 0) {
        th_skip('Header pruefen (' . $label . ')', 'Nicht erreichbar: ' . $r['error']);
        continue;
    }

    $xfo = sec1_header($r['headers'], 'x-frame-options');
    $csp = sec1_header($r['headers'], 'content-security-policy');
    $nosniff = sec1_header($r['headers'], 'x-content-type-options');
    $hasFrameAncestors = stripos($csp, 'frame-ancestors') !== false;

    $frameOk = strtoupper($xfo) === 'SAMEORIGIN' || $hasFrameAncestors;
    th_check(
        'Clickjacking-Schutz (' . $label . ')',
        $frameOk,
        'X-Frame-Options="' . ($xfo !== '' ? $xfo : '-') . '", CSP frame-ancestors=' . ($hasFrameAncestors ? 'ja' : 'nein'),
        'hoch',
        'X-Frame-Options: SAMEORIGIN oder CSP frame-ancestors \'self\' setzen (Webserver-Ebene).'
    );

    th_check(
        'X-Content-Type-Options: nosniff (' . $label . ')',
        strtolower($nosniff) === 'nosniff',
        'Wert="' . ($nosniff !== '' ? $nosniff : '-') . '"',
        'mittel',
        'X-Content-Type-Options: nosniff auf Webserver-Ebene setzen.'
    );

    th_check(
        'Content-Security-Policy vorhanden (' . $label . ')',
        $csp !== '',
        $csp !== '' ? 'gesetzt' : 'fehlt',
        'hoch',
        'Zero-CDN-CSP auf Webserver-Ebene setzen.'
    );

    if (preg_match("/script-src[^;]*'unsafe-inline'/i", $csp) === 1) {
        $unsafeInlineScript[$label] = true;
    }
    if (preg_match("/style-src[^;]*'unsafe-inline'/i", $csp) === 1) {
        $unsafeInlineStyle[$label] = true;
    }
}

// --- 2) CSP: 'unsafe-inline' in script-src darf nicht vorhanden sein ---------
$scriptPages = $unsafeInlineScript === [] ? '-' : implode(', ', array_keys($unsafeInlineScript));
th_check(
    'CSP script-src ohne \'unsafe-inline\'',
    $unsafeInlineScript === [],
    $unsafeInlineScript === [] ? 'keine Fundstellen' : 'betroffen: ' . $scriptPages,
    'hoch',
    'Inline-Skripte/on*-Handler auslagern und \'unsafe-inline\' aus script-src entfernen.'
);

// --- 2b) CSP: 'unsafe-inline' in style-src darf nicht vorhanden sein ---------
$stylePages = $unsafeInlineStyle === [] ? '-' : implode(', ', array_keys($unsafeInlineStyle));
th_check(
    'CSP style-src ohne \'unsafe-inline\'',
    $unsafeInlineStyle === [],
    $unsafeInlineStyle === [] ? 'keine Fundstellen' : 'betroffen: ' . $stylePages,
    'mittel',
    'Inline-style-Attribute in lokale Stylesheets auslagern und \'unsafe-inline\' aus style-src entfernen.'
);

// --- 3) Sensible Endpunkte: Cache-Control: no-store --------------------------
$viewer = th_login((string)th_cfg('TH_USER_VIEWER', 'viewer_tim'), (string)th_cfg('TH_PASS_VIEWER', ''), $base);
if ($viewer['ok'] && sec1_logged_in($viewer['cookies'], $base)) {
    $jl = th_http('GET', $base . '/dashboard/json_live.php?format=json', ['cookies' => $viewer['cookies'], 'follow' => true]);
    $jlCache = strtolower(sec1_header($jl['headers'], 'cache-control'));
    th_check(
        'json_live.php?format=json sendet Cache-Control: no-store',
        $jl['status'] === 200 && str_contains($jlCache, 'no-store'),
        'HTTP ' . $jl['status'] . ', Cache-Control="' . ($jlCache !== '' ? $jlCache : '-') . '"',
        'mittel',
        'Live-Daten ohne no-store koennen in Shared-Caches verweilen; Cache-Control: no-store setzen.'
    );
} else {
    th_skip('json_live.php Cache-Control (no-store)', 'Viewer-Login nicht moeglich (TH_USER_VIEWER/TH_PASS_VIEWER pruefen).');
}

$admin = th_login((string)th_cfg('TH_USER_ADMIN', 'admin_root'), (string)th_cfg('TH_PASS_ADMIN', ''), $base);
if ($admin['ok'] && sec1_logged_in($admin['cookies'], $base)) {
    $ex = th_http('GET', $base . '/export.php?action=export&source=participants', ['cookies' => $admin['cookies'], 'follow' => true]);
    $exCache = strtolower(sec1_header($ex['headers'], 'cache-control'));
    th_check(
        'export.php (CSV-Download) sendet Cache-Control: no-store',
        $ex['status'] === 200 && str_contains($exCache, 'no-store'),
        'HTTP ' . $ex['status'] . ', Cache-Control="' . ($exCache !== '' ? $exCache : '-') . '"',
        'mittel',
        'Export-Daten mit Cache-Control: no-store, no-cache ausliefern.'
    );
} else {
    th_skip('export.php Cache-Control (no-store)', 'Admin-Login nicht moeglich (TH_USER_ADMIN/TH_PASS_ADMIN pruefen).');
}

th_resilience($unsafeInlineScript === [] ? 3 : 1, 'Header/CSP');
th_finish();
exit(th_exit_code());
