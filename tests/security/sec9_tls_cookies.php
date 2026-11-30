<?php
/**
 * @doc-file
 * @doc-id tests.security.sec9_tls_cookies
 * @doc-kind test-suite
 * @doc-purpose Prueft Transport- und Server-Header: HSTS ueber HTTPS, kein Versionsleck ueber X-Powered-By
 *             und kein Verzeichnis-Listing auf statischen Pfaden.
 * @doc-entry CLI: php tests/security/sec9_tls_cookies.php
 * @doc-input TH_BASE_URL.
 * @doc-output JSON-Ergebnis (tests/_results/security_sec9_tls_cookies.json) inkl. Findings.
 * @doc-side-effects Fuehrt nur lesende HTTP-Anfragen aus; keine Datenbankaenderungen.
 * @doc-note HSTS ist nur ueber HTTPS pruefbar; bei einem http-Ziel wird dieser Teil uebersprungen. Die Header
 *           werden auf Webserver-Ebene gesetzt (live_web/.htaccess bzw. nginx).
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('security/sec9_tls_cookies', 'Transport-Haertung (HSTS), Header-Leaks und Verzeichnis-Listing');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Liest einen Antwort-Header case-insensitiv (http.php liefert lowercase-Schluessel).
 *
 * @doc-function tests.security.sec9.header
 * @doc-purpose Robustes Auslesen eines Header-Werts.
 * @param array<string,string> $headers Headerarray.
 * @param string $name Headername.
 * @return string Wert oder Leerstring.
 */
function sec9_header(array $headers, string $name): string
{
    $name = strtolower($name);
    foreach ($headers as $k => $v) {
        if (strtolower((string)$k) === $name) {
            return (string)$v;
        }
    }
    return '';
}

$scheme = strtolower((string)parse_url($base, PHP_URL_SCHEME));

$home = th_http('GET', $base . '/index.php', ['follow' => true]);

// --- 1) HSTS (nur ueber HTTPS) -----------------------------------------------
if ($scheme === 'https') {
    $hsts = sec9_header($home['headers'], 'strict-transport-security');
    th_check(
        'Strict-Transport-Security gesetzt (HTTPS)',
        $hsts !== '',
        'HSTS="' . ($hsts !== '' ? $hsts : '-') . '"',
        'hoch',
        'HSTS per Header setzen: max-age>=31536000, includeSubDomains.'
    );
} else {
    th_skip('Strict-Transport-Security (HSTS)', 'Ziel laeuft ueber http; HSTS ist nur unter https pruefbar.');
    th_note('Transportpruefung uebersprungen (http-Ziel): ' . $base);
}

// --- 2) Kein Versionsleck ueber X-Powered-By ---------------------------------
$xpby = sec9_header($home['headers'], 'x-powered-by');
$leaksVersion = $xpby !== '' && preg_match('/\d/', $xpby) === 1;
th_check(
    'Kein Versionsleck ueber X-Powered-By',
    !$leaksVersion,
    'X-Powered-By="' . ($xpby !== '' ? $xpby : '(nicht gesetzt)') . '"',
    'mittel',
    'expose_php=Off setzen bzw. X-Powered-By auf Webserver-Ebene entfernen.'
);

// --- 3) Kein Verzeichnis-Listing auf statischen Pfaden -----------------------
foreach (['/assets/', '/static/'] as $path) {
    $r = th_http('GET', $base . $path, ['follow' => false]);
    $isListing = stripos((string)$r['body'], 'Index of /') !== false || stripos((string)$r['body'], '<title>Index of') !== false;
    th_check(
        'Kein Verzeichnis-Listing unter ' . $path,
        (int)$r['status'] !== 0 && !$isListing,
        'HTTP ' . $r['status'] . ($isListing ? ', Autoindex erkannt' : ''),
        'mittel',
        'Options -Indexes (Apache) bzw. autoindex off (nginx) auf Webserver-Ebene setzen.'
    );
}

th_resilience(4, 'Transport/Header-Haertung');
th_finish();
exit(th_exit_code());
