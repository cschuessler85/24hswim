<?php
/**
 * @doc-file
 * @doc-id tests.stress.s1_ramp_concurrency
 * @doc-kind test-suite
 * @doc-purpose Ramp-Test: erhoeht die Nebenlaeufigkeit stufenweise und sucht den Punkt, ab dem Fehlerrate
 *             oder Latenz einbrechen. Schuetzt den Host ueber RAM-, Load- und Disk-Abbruchschwellen.
 * @doc-entry CLI: php tests/stress/s1_ramp_concurrency.php
 * @doc-input TH_BASE_URL, TH_STRESS_MAX_CONCURRENCY, TH_STRESS_MAX_SECONDS, TH_STRESS_REQUESTS_PER_LEVEL,
 *            TH_ABORT_RAM_PERCENT, TH_ABORT_LOAD, TH_ABORT_DISK_PERCENT.
 * @doc-output PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Belastet das oeffentliche index.php mit steigender Nebenlaeufigkeit.
 * @doc-note Vor und nach jeder Stufe werden Host-Kennzahlen geprueft; bei Ueberschreiten einer
 *           Abbruchschwelle endet der Lauf sofort sauber.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('stress/s1_ramp_concurrency', 'Ramp der Nebenlaeufigkeit bis zum Einbruchspunkt');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$maxConcurrency = max(1, (int)th_cfg('TH_STRESS_MAX_CONCURRENCY', 60));
$maxSeconds     = max(1, (int)th_cfg('TH_STRESS_MAX_SECONDS', 120));
$perLevel       = max(1, (int)th_cfg('TH_STRESS_REQUESTS_PER_LEVEL', 40));
$p95Limit       = (float)th_cfg('TH_LOAD_P95_MS', 1500);
$errRateMax     = (float)th_cfg('TH_STRESS_BREAK_ERROR_PERCENT', 10.0);
$ramLimit       = (float)th_cfg('TH_ABORT_RAM_PERCENT', 85);
$loadLimit      = (float)th_cfg('TH_ABORT_LOAD', 8.0);
$diskLimit      = (float)th_cfg('TH_ABORT_DISK_PERCENT', 90);

/**
 * Prueft die Host-Schutzschwellen (RAM, Load, Disk) und liefert die verletzten Grenzen.
 *
 * @doc-function tests.stress.s1.th_stress_host_abort
 * @doc-purpose Verhindert, dass der Stresslauf den Host ueberlastet.
 * @param float $ramLimit RAM-Obergrenze in Prozent.
 * @param float $loadLimit Load-Obergrenze (1 Minute).
 * @param float $diskLimit Disk-Nutzungsobergrenze in Prozent.
 * @return string|null Beschreibung der verletzten Schwellen oder null, wenn alles im Rahmen ist.
 */
function th_stress_host_abort(float $ramLimit, float $loadLimit, float $diskLimit): ?string
{
    $reasons = [];
    $ram  = th_ram_percent();
    $load = th_load1();
    $disk = th_disk_used_percent(TH_TESTS_ROOT);
    if ($ram !== null && $ram >= $ramLimit) {
        $reasons[] = 'RAM ' . $ram . '% >= ' . $ramLimit . '%';
    }
    if ($load !== null && $load >= $loadLimit) {
        $reasons[] = 'Load ' . $load . ' >= ' . $loadLimit;
    }
    if ($disk !== null && $disk >= $diskLimit) {
        $reasons[] = 'Disk ' . $disk . '% >= ' . $diskLimit . '%';
    }
    return $reasons === [] ? null : implode(', ', $reasons);
}

$levels = [1];
for ($c = 5; $c <= $maxConcurrency; $c *= 2) {
    $levels[] = $c;
}
if (end($levels) !== $maxConcurrency) {
    $levels[] = $maxConcurrency;
}
$levels = array_values(array_unique($levels));
sort($levels);

$startTime    = microtime(true);
$breakpoint   = null;
$aborted      = false;
$firstError   = null;
$lastError    = null;
$levelCount   = 0;
$highestLevel = 0;

foreach ($levels as $level) {
    if ((microtime(true) - $startTime) >= $maxSeconds) {
        th_note('Zeitbudget von ' . $maxSeconds . 's erreicht; Ramp gestoppt vor Stufe ' . $level . '.');
        break;
    }

    $preAbort = th_stress_host_abort($ramLimit, $loadLimit, $diskLimit);
    if ($preAbort !== null) {
        th_note('Abbruch vor Stufe ' . $level . ': ' . $preAbort);
        th_finding(
            'hoch',
            'STRESS',
            'Stress-Abbruch vor Nebenlaeufigkeit ' . $level,
            'Host-Schutzschwelle erreicht: ' . $preAbort,
            'Last reduzieren bzw. Host-Ressourcen pruefen, bevor weitere Lasttests laufen.'
        );
        $aborted = true;
        break;
    }

    $requests = [];
    for ($i = 0; $i < $perLevel; $i++) {
        $requests[] = ['method' => 'GET', 'url' => $base . '/index.php', 'opt' => ['follow' => true]];
    }

    $t0       = microtime(true);
    $results  = th_http_multi($requests, $level);
    $duration = microtime(true) - $t0;

    $times  = [];
    $errors = 0;
    foreach ($results as $r) {
        $times[] = (float)$r['time_ms'];
        $status  = (int)$r['status'];
        if ($r['error'] !== '' || $status === 0 || $status >= 400) {
            $errors++;
        }
    }

    $pct = th_percentiles($times);
    $tp  = th_throughput(count($results), $duration, $errors);

    $ramAfter  = th_ram_percent();
    $loadAfter = th_load1();

    th_metric('ramp.level_' . $level . '_p95_ms', (float)$pct['p95'], 'ms');
    th_metric('ramp.level_' . $level . '_error_rate', (float)$tp['error_rate'], '%');
    th_metric('ramp.level_' . $level . '_rps', (float)$tp['rps'], 'req/s');
    if ($ramAfter !== null) {
        th_metric('ramp.level_' . $level . '_ram', $ramAfter, '%');
    }
    if ($loadAfter !== null) {
        th_metric('ramp.level_' . $level . '_load', $loadAfter, '');
    }

    if ($firstError === null) {
        $firstError = (float)$tp['error_rate'];
    }
    $lastError    = (float)$tp['error_rate'];
    $levelCount++;
    $highestLevel = $level;

    th_note('Stufe ' . $level . ': p95=' . $pct['p95'] . 'ms Fehlerrate=' . $tp['error_rate']
        . '% rps=' . $tp['rps']);

    if ($breakpoint === null && ((float)$tp['error_rate'] >= $errRateMax || (float)$pct['p95'] >= $p95Limit)) {
        $breakpoint = $level;
        th_note('Einbruchspunkt bei Nebenlaeufigkeit ' . $level . ' (p95=' . $pct['p95']
            . 'ms, Fehlerrate=' . $tp['error_rate'] . '%).');
    }

    $postAbort = th_stress_host_abort($ramLimit, $loadLimit, $diskLimit);
    if ($postAbort !== null) {
        th_note('Abbruch nach Stufe ' . $level . ': ' . $postAbort);
        th_finding(
            'hoch',
            'STRESS',
            'Stress-Abbruch nach Nebenlaeufigkeit ' . $level,
            'Host-Schutzschwelle erreicht: ' . $postAbort,
            'Last reduzieren bzw. Host-Ressourcen pruefen.'
        );
        $aborted = true;
        break;
    }

    if ($breakpoint !== null) {
        break;
    }
}

th_metric('ramp.levels_run', $levelCount, 'Stufen');
th_metric('ramp.highest_concurrency', $highestLevel, 'parallel');
th_metric('ramp.breakpoint_concurrency', $breakpoint ?? 0, 'parallel');

if ($breakpoint !== null) {
    th_finding(
        'mittel',
        'PERF',
        'Lastgrenze bei Nebenlaeufigkeit ' . $breakpoint,
        'Ab dieser Nebenlaeufigkeit steigt die Latenz bzw. Fehlerrate ueber die Schwelle.',
        'Kapazitaetsgrenze dokumentieren und Skalierung/Optimierung pruefen.'
    );
}

$okStart = th_check(
    'Ramp: Startstufe ohne Fehler',
    ($firstError ?? 1.0) === 0.0,
    'Fehlerrate Stufe 1 = ' . ($firstError ?? 1.0) . '%',
    'hoch',
    'Bereits geringe Last verursacht Fehler - Basiszustand pruefen.'
);
$okLimit = th_check(
    'Ramp: Belastungsgrenze bestimmt oder stabile Skalierung',
    $breakpoint !== null || ($highestLevel >= 5 && ($lastError ?? 1.0) === 0.0),
    $breakpoint !== null
        ? 'Einbruch ab Nebenlaeufigkeit ' . $breakpoint
        : 'Kein Einbruch bis Nebenlaeufigkeit ' . $highestLevel,
    'info',
    'Einbruchspunkt als Kapazitaetsgrenze dokumentieren.'
);
$okHost = th_check(
    'Ramp: Host-Schutzschwellen eingehalten',
    !$aborted,
    $aborted ? 'Lauf wegen Host-Schwelle abgebrochen' : 'Keine Host-Schwelle ueberschritten',
    'hoch',
    'Host-Ressourcen pruefen (RAM/Load/Disk).'
);

if ($aborted) {
    $score = 1;
} elseif ($breakpoint !== null) {
    $score = $breakpoint >= 20 ? 3 : 2;
} else {
    $score = 4;
}
th_resilience($score, 'Ramp der Nebenlaeufigkeit');

th_finish();
exit(th_exit_code());
