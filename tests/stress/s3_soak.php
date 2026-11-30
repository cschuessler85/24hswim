<?php
/**
 * @doc-file
 * @doc-id tests.stress.s3_soak
 * @doc-kind test-suite
 * @doc-purpose Dauerlauf (Soak): pollt ueber ca. TH_SOAK_SECONDS die Live-JSON-Route, protokolliert die
 *             RAM-Auslastung (Anfang vs. Ende) und prueft auf Speicherwachstum als Leak-Indikator.
 * @doc-entry CLI: php tests/stress/s3_soak.php
 * @doc-input TH_BASE_URL, TH_USER_VIEWER/TH_PASS_VIEWER, TH_SOAK_SECONDS, TH_STRESS_SOAK_INTERVAL_MS,
 *            TH_ABORT_RAM_PERCENT.
 * @doc-output PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Fragt die JSON-Route wiederholt mit einer angemeldeten Session ab.
 * @doc-note Bei Ueberschreiten der RAM-Abbruchschwelle endet der Lauf sofort sauber.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('stress/s3_soak', 'Dauerlauf (Soak) mit RAM-Beobachtung');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$user = (string)th_cfg('TH_USER_VIEWER', 'viewer_tim');
$pass = (string)th_cfg('TH_PASS_VIEWER', '');
if ($pass === '') {
    th_skip('Login-Testkonto konfiguriert (TH_USER_VIEWER/TH_PASS_VIEWER)', 'Kein Passwort gesetzt.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$soakSeconds    = max(1, (int)th_cfg('TH_SOAK_SECONDS', 60));
$intervalMs     = max(100, (int)th_cfg('TH_STRESS_SOAK_INTERVAL_MS', 1000));
$ramLimit       = (float)th_cfg('TH_ABORT_RAM_PERCENT', 85);
$ramGrowthLimit = (float)th_cfg('TH_STRESS_SOAK_RAM_GROWTH_PERCENT', 20.0);

$login = th_login($user, $pass, $base);
if (!$login['ok']) {
    th_skip('Angemeldete Live-Session verfuegbar', 'Login als Viewer fehlgeschlagen.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$url      = $base . '/dashboard/json_live.php?format=json';
$ramStart = th_ram_percent();

$requests  = 0;
$count200  = 0;
$validJson = 0;
$errors    = 0;
$aborted   = false;
$start     = microtime(true);

while ((microtime(true) - $start) < $soakSeconds) {
    $r = th_http('GET', $url, [
        'cookies' => $login['cookies'],
        'headers' => ['Accept' => 'application/json'],
        'follow'  => true,
    ]);
    $requests++;
    if ((int)$r['status'] === 200) {
        $count200++;
    } else {
        $errors++;
    }
    if (is_array(json_decode((string)$r['body'], true))) {
        $validJson++;
    }

    $ram = th_ram_percent();
    if ($ram !== null && $ram >= $ramLimit) {
        th_note('RAM-Schwelle ' . $ramLimit . '% erreicht (' . $ram . '%); Soak abgebrochen.');
        th_finding(
            'hoch',
            'PERF',
            'Soak-Abbruch: RAM-Schwelle erreicht',
            'RAM-Auslastung ' . $ram . '% ueberschreitet die Schwelle ' . $ramLimit . '%.',
            'Speicherverbrauch der Live-Route und Server-Ressourcen pruefen.'
        );
        $aborted = true;
        break;
    }

    usleep($intervalMs * 1000);
}

$ramEnd    = th_ram_percent();
$elapsed   = microtime(true) - $start;
$ramGrowth = ($ramStart !== null && $ramEnd !== null) ? round($ramEnd - $ramStart, 2) : null;

th_metric('soak.duration_s', round($elapsed, 3), 's');
th_metric('soak.requests', $requests, 'Anfragen');
th_metric('soak.errors', $errors, 'Fehler');
if ($ramStart !== null) {
    th_metric('soak.ram_start', $ramStart, '%');
}
if ($ramEnd !== null) {
    th_metric('soak.ram_end', $ramEnd, '%');
}
if ($ramGrowth !== null) {
    th_metric('soak.ram_growth', $ramGrowth, '%');
}

$okPoll = th_check(
    'Soak: alle Polls mit HTTP 200',
    $requests > 0 && $count200 === $requests,
    $count200 . '/' . $requests . ' mit HTTP 200',
    'hoch',
    'Verbindungsabbrueche/Timeouts der Live-Route pruefen.'
);
$okJson = th_check(
    'Soak: gueltige JSON-Antworten',
    $requests > 0 && $validJson === $requests,
    $validJson . '/' . $requests . ' gueltig',
    'mittel',
    'JSON-Stabilitaet der Route pruefen.'
);
$okDuration = th_check(
    'Soak: Zieldauer erreicht oder kontrolliert abgebrochen',
    $elapsed >= ($soakSeconds * 0.9) || $aborted,
    'Dauer=' . round($elapsed, 1) . 's (Ziel ' . $soakSeconds . 's)',
    'info',
    'Bei sehr kurzen Laeufen TH_SOAK_SECONDS pruefen.'
);

if ($ramStart !== null && $ramEnd !== null && $ramGrowth !== null) {
    th_check(
        'Soak: RAM-Anstieg unter ' . $ramGrowthLimit . ' Prozentpunkten',
        $ramGrowth < $ramGrowthLimit,
        'RAM ' . $ramStart . '% -> ' . $ramEnd . '% (Delta ' . $ramGrowth . ' pp)',
        'hoch',
        'Speicherleck in der Live-Route oder im Frontend-Cache pruefen.'
    );
} else {
    th_skip('Soak: RAM-Anstieg messbar', 'RAM auf dieser Plattform nicht ermittelbar (z.B. Windows).');
}

if ($aborted) {
    $score = 1;
} elseif ($errors > 0) {
    $score = 2;
} else {
    $score = 4;
}
th_resilience($score, 'Dauerlauf-Stabilitaet');

th_finish();
exit(th_exit_code());
