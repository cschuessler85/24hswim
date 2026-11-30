<?php
/**
 * @doc-file
 * @doc-id tests.infra.i4_logrotate
 * @doc-kind test-suite
 * @doc-purpose Prueft, dass Log- und Storage-Pfade (storage/, storage/logs/, login_attempts.json) nicht
 *             oeffentlich erreichbar sind. Die eigentliche logrotate-Konfiguration liegt auf dem VPS-Dateisystem
 *             und ist per Fern-Test nicht lesbar; dieser Teil wird als SKIP mit Begruendung dokumentiert.
 * @doc-entry CLI: php tests/infra/i4_logrotate.php
 * @doc-input TH_BASE_URL (Test-/Staging-Instanz).
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings, Metriken und Resilience-Ampel;
 *             Exit-Code 0=OK, 1=FAIL, 3=SKIP (kein Ziel).
 * @doc-side-effects Nur lesende HTTP-GET-Anfragen; keine Aenderungen am Zielsystem.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('infra/i4_logrotate', 'Log-/Storage-Hygiene und logrotate-Dokumentation');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$fails = 0;

// --- 1) Log-/Storage-Pfade nicht oeffentlich --------------------------------
$paths = ['/storage/', '/storage/logs/', '/login_attempts.json'];
foreach ($paths as $path) {
    $r = th_http('GET', $base . $path, ['follow' => false, 'timeout' => 12]);
    if ($r['status'] === 0) {
        th_skip('Log-/Storage-Pfad ' . $path . ' gesperrt', 'Keine Antwort: ' . $r['error']);
        continue;
    }
    $exposed = $r['status'] === 200;
    th_metric('logpath_status', $r['status'], 'HTTP ' . $path);
    if (!th_check(
        'Log-/Storage-Pfad ' . $path . ' nicht oeffentlich',
        !$exposed,
        'HTTP ' . $r['status'],
        'hoch',
        'storage/ und Log-Dateien ausserhalb des Webroots bzw. per Nginx deny all sperren.'
    )) {
        $fails++;
    }
}

// --- 2) logrotate-Konfiguration (nicht fernpruefbar) ------------------------
th_skip(
    'logrotate-Konfiguration geprueft',
    'VPS-Dateisystem (/etc/logrotate.d/*) ist per Fern-Test nicht lesbar: manuell Rotation, Aufbewahrung und compress pruefen.'
);

$score = match (true) {
    $fails === 0 => 4,
    $fails <= 1  => 2,
    default      => 0,
};
th_resilience($score, 'Log-/Storage-Hygiene: ' . ($fails === 0 ? 'keine offenen Pfade' : $fails . ' Fund(e)'));

th_finish();
exit(th_exit_code());
