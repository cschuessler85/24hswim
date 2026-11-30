<?php
/**
 * @doc-file
 * @doc-id tests.infra.i2_php_fpm
 * @doc-kind test-suite
 * @doc-purpose Prueft, ob sensitive Dateien/Verzeichnisse (.env, .git, composer.*, phpinfo, setup.sql,
 *             storage/, live_app/) oeffentlich erreichbar sind, und ob der X-Powered-By-Header die exakte
 *             PHP-Version preisgibt (PHP-FPM-Disclosure).
 * @doc-entry CLI: php tests/infra/i2_php_fpm.php
 * @doc-input TH_BASE_URL (Test-/Staging-Instanz).
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel;
 *             Exit-Code 0=OK, 1=FAIL, 3=SKIP (kein Ziel).
 * @doc-side-effects Nur lesende HTTP-GET-Anfragen; keine Aenderungen am Zielsystem.
 * @doc-note Ein HTTP-200 auf einen Leak-Pfad gilt als Fund (hoch); 403/404 gelten als korrekt gesperrt.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('infra/i2_php_fpm', 'Exponierte Dateien und PHP-Disclosure pruefen');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$fails = 0;

// --- 1) Leak-Pfade: kein oeffentlicher Zugriff ------------------------------
$leakPaths = [
    '/.env',
    '/.git/config',
    '/composer.json',
    '/composer.lock',
    '/phpinfo.php',
    '/setup.sql',
    '/storage/',
    '/live_app/',
];

foreach ($leakPaths as $path) {
    $r = th_http('GET', $base . $path, ['follow' => false, 'timeout' => 12]);
    if ($r['status'] === 0) {
        th_skip('Exposure ' . $path . ' gesperrt', 'Keine Antwort: ' . $r['error']);
        continue;
    }
    $exposed = $r['status'] === 200;
    th_metric('exposure_status', $r['status'], 'HTTP ' . $path);
    if (!th_check(
        'Exposure ' . $path . ' nicht oeffentlich',
        !$exposed,
        'HTTP ' . $r['status'],
        'hoch',
        'Datei/Verzeichnis aus dem Webroot entfernen bzw. per Nginx (location ~ ... deny all) sperren.'
    )) {
        $fails++;
    }
}

// --- 2) X-Powered-By ohne exakte PHP-Version --------------------------------
$idx = th_http('GET', $base . '/index.php', ['follow' => true, 'timeout' => 12]);
$xp = (string)($idx['headers']['x-powered-by'] ?? '');
$xpLeak = $xp !== '' && preg_match('/[0-9]+\.[0-9]+/', $xp) === 1;
if (!th_check(
    'Kein X-Powered-By mit exakter PHP-Version',
    !$xpLeak,
    $xp === '' ? 'Header fehlt (gut)' : $xp,
    'niedrig',
    'In php.ini expose_php=Off setzen.'
)) {
    $fails++;
}

$score = match (true) {
    $fails === 0 => 4,
    $fails <= 2  => 2,
    default      => 0,
};
th_resilience($score, 'Webroot-Exposition: ' . ($fails === 0 ? 'keine Funde' : $fails . ' Fund(e)'));

th_finish();
exit(th_exit_code());
