<?php
/**
 * @doc-file
 * @doc-id tests.infra.i1_nginx_headers
 * @doc-kind test-suite
 * @doc-purpose Prueft die HTTP-Header-Hygiene des Webservers (Nginx/Proxy) am oeffentlichen Einstieg:
 *             kein Versions-Leak im Server-Header, Schutzheader (nosniff, Anti-Framing, Referrer-Policy)
 *             sowie kein automatisches Directory-Listing.
 * @doc-entry CLI: php tests/infra/i1_nginx_headers.php
 * @doc-input TH_BASE_URL (Test-/Staging-Instanz).
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel;
 *             Exit-Code 0=OK, 1=FAIL, 3=SKIP (kein Ziel).
 * @doc-side-effects Nur lesende HTTP-GET-Anfragen; keine Aenderungen am Zielsystem.
 * @doc-note Header-Namen werden vom Test-Client kleingeschrieben ausgeliefert.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('infra/i1_nginx_headers', 'Nginx-/HTTP-Header-Hygiene und Directory-Listing');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$fails = 0;

$resp = th_http('GET', $base . '/index.php', [
    'follow'  => true,
    'timeout' => (int)th_cfg('TH_HTTP_TIMEOUT', 15),
]);
th_metric('index_status', $resp['status'], 'HTTP');
th_metric('index_time_ms', $resp['time_ms'], 'ms');
$h = $resp['headers'];

// --- 1) Server-Header ohne Versions-Leak ------------------------------------
$server = (string)($h['server'] ?? '');
$serverLeak = $server !== '' && preg_match('/[0-9]+\.[0-9]+/', $server) === 1;
if (!th_check(
    'Server-Header ohne Versionsangabe',
    !$serverLeak,
    $server === '' ? 'kein Server-Header' : $server,
    'niedrig',
    'In Nginx server_tokens off setzen und Versions-Header (Server/X-Powered-By) reduzieren.'
)) {
    $fails++;
}

// --- 2) X-Content-Type-Options: nosniff -------------------------------------
$xcto = strtolower((string)($h['x-content-type-options'] ?? ''));
if (!th_check(
    'X-Content-Type-Options: nosniff',
    $xcto === 'nosniff',
    $xcto === '' ? 'Header fehlt' : $xcto,
    'mittel',
    'add_header X-Content-Type-Options nosniff always; ergaenzen.'
)) {
    $fails++;
}

// --- 3) Anti-Framing: X-Frame-Options oder CSP frame-ancestors --------------
$csp = strtolower((string)($h['content-security-policy'] ?? ''));
$xfo = (string)($h['x-frame-options'] ?? '');
$antiFrame = $xfo !== '' || str_contains($csp, 'frame-ancestors');
if (!th_check(
    'Anti-Framing (X-Frame-Options oder CSP frame-ancestors)',
    $antiFrame,
    $xfo !== '' ? 'X-Frame-Options: ' . $xfo : (str_contains($csp, 'frame-ancestors') ? 'CSP frame-ancestors gesetzt' : 'fehlt'),
    'mittel',
    'X-Frame-Options: SAMEORIGIN bzw. CSP frame-ancestors self setzen.'
)) {
    $fails++;
}

// --- 4) Referrer-Policy vorhanden -------------------------------------------
$rp = (string)($h['referrer-policy'] ?? '');
if (!th_check(
    'Referrer-Policy gesetzt',
    $rp !== '',
    $rp === '' ? 'Header fehlt' : $rp,
    'niedrig',
    'Referrer-Policy: strict-origin-when-cross-origin setzen.'
)) {
    $fails++;
}

// --- 5) Kein Directory-Listing ----------------------------------------------
$dirCandidates = ['/', '/assets/', '/static/', '/live_app/'];
$listing = null;
foreach ($dirCandidates as $dir) {
    $r = th_http('GET', $base . $dir, ['follow' => false, 'timeout' => 12]);
    if ($r['status'] === 200 && preg_match('/<title>\s*Index of/i', $r['body']) === 1) {
        $listing = $dir . ' (HTTP ' . $r['status'] . ')';
        break;
    }
}
if (!th_check(
    'Kein Directory-Listing aktiv',
    $listing === null,
    $listing ?? 'kein "Index of" gefunden',
    'mittel',
    'Nginx autoindex off (Default) belassen und Verzeichnis-Listing explizit verbieten.'
)) {
    $fails++;
}

$score = match (true) {
    $fails === 0 => 4,
    $fails <= 2  => 3,
    $fails <= 4  => 2,
    default      => 1,
};
th_resilience($score, 'Header-Hygiene: ' . ($fails === 0 ? 'vollstaendig' : $fails . ' Abweichung(en)'));

th_finish();
exit(th_exit_code());
