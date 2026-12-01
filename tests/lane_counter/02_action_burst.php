<?php
/**
 * @doc-file
 * @doc-id tests.lane_counter.02_action_burst
 * @doc-kind test-suite
 * @doc-purpose Atomicity-/Burst-Test der LaneCounter-Aktionsroute: parallele ADD-Kommandos auf denselben
 *             Schwimmer pruefen auf Lost-Update (Read-Modify-Write-Race in aendere_bahnanzahl_um) und auf
 *             Idempotenz-Durchbruch (doppelte actions trotz identischem Zeitstempel). Gegenprobe
 *             ausschliesslich ueber die lesende GET-Aktion (bahnanzahl), ohne externen DB-Zugriff.
 * @doc-entry CLI: php tests/lane_counter/02_action_burst.php
 * @doc-input TH_LC_URL, TH_LC_USER, TH_LC_PASS, TH_LC_BURST, TH_LC_NUMBER_BASE,
 *            TH_ABORT_RAM_PERCENT, TH_ABORT_LOAD, TH_ABORT_DISK_PERCENT.
 * @doc-output PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Legt Test-Schwimmer und actions an; Test-Schwimmer werden im Teardown wieder entfernt.
 * @doc-note Testdaten werden ueber hohe Schwimmernummern (TH_LC_NUMBER_BASE) von Echtdaten getrennt. Die
 *           actions-Eintraege bleiben mangels Loeschroute bestehen und sind nur auf Testinstanzen unkritisch.
 *           Der Test-Schwimmer wird vor dem Burst regulär angelegt, damit die Messung nicht von der
 *           gleichzeitigen Anlage (Create-Race) ueberlagert wird.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';
require_once dirname(__DIR__) . '/lib/lanecounter.php';

/**
 * Sucht eine noch freie Schwimmernummer im Testbereich.
 *
 * @doc-function tests.lane_counter.02.lc_pick_free_number
 * @doc-purpose Stellt sicher, dass der Burst auf einem unbenutzten Schwimmer startet.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @param int $numBase Basis der Zufallssuche.
 * @return int|null Freie Nummer oder null.
 */
function lc_pick_free_number(string $cookies, string $base, int $numBase): ?int
{
    for ($i = 0; $i < 20; $i++) {
        $cand = $numBase + random_int(0, 9999);
        if (lc_get_swimmer($cookies, $base, $cand) === null) {
            return $cand;
        }
    }
    return null;
}

/**
 * Legt einen Test-Schwimmer mit einem einzelnen ADD an.
 *
 * @doc-function tests.lane_counter.02.lc_precreate
 * @doc-purpose Erzeugt den Ausgangszustand (bahnanzahl) vor dem parallelen Burst.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @param int $nummer Schwimmernummer.
 * @return int bahnanzahl nach der Anlage (-1, wenn nicht ermittelbar).
 */
function lc_precreate(string $cookies, string $base, int $nummer): int
{
    lc_action($cookies, $base, [['kommando' => 'ADD', 'parameter' => [$nummer, 1, 1], 'timestamp' => lc_ts()]]);
    $sw = lc_get_swimmer($cookies, $base, $nummer);
    return $sw === null ? -1 : (int)($sw['bahnanzahl'] ?? 0);
}

/**
 * Sendet eine Liste von ADD-Kommandos parallel und verdichtet das Ergebnis.
 *
 * @doc-function tests.lane_counter.02.lc_send_burst
 * @doc-purpose Fuehrt die parallelen Schreiboperationen aus und zaehlt Serverfehler sowie gueltige Antworten.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @param array<int,array<string,mixed>> $cmds Kommandos.
 * @param int $concurrency Nebenlaeufigkeit.
 * @return array{count:int,duration_s:float,server_errors:int,json_ok:int}
 */
function lc_send_burst(string $cookies, string $base, array $cmds, int $concurrency): array
{
    $requests = [];
    foreach ($cmds as $cmd) {
        $requests[] = [
            'method' => 'POST',
            'url'    => $base . '/action',
            'opt'    => ['cookies' => $cookies, 'json' => [$cmd], 'follow' => false, 'headers' => ['Accept' => 'application/json']],
        ];
    }

    $t0       = microtime(true);
    $results  = th_http_multi($requests, $concurrency);
    $duration = microtime(true) - $t0;

    $serverErrors = 0;
    $jsonOk       = 0;
    foreach ($results as $r) {
        $status = (int)$r['status'];
        if ($r['error'] !== '' || $status === 0 || $status >= 500) {
            $serverErrors++;
        }
        $decoded = json_decode((string)$r['body'], true);
        if (is_array($decoded) && array_key_exists('results', $decoded)) {
            $jsonOk++;
        }
    }

    return ['count' => count($results), 'duration_s' => round($duration, 3), 'server_errors' => $serverErrors, 'json_ok' => $jsonOk];
}

th_boot('lane_counter/02_action_burst', 'LaneCounter parallele ADD-Atomicity (Lost-Update/Duplikate)');

$base = lc_url();
th_require_target($base, 'LaneCounter');

$user = (string)th_cfg('TH_LC_USER', 'admin');
$pass = (string)th_cfg('TH_LC_PASS', '');
if ($pass === '') {
    th_skip('LaneCounter-Login konfiguriert (TH_LC_USER/TH_LC_PASS)', 'Kein Passwort gesetzt.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$login = lc_login($user, $pass, $base);
if (!$login['ok']) {
    th_skip('Angemeldete LaneCounter-Session verfuegbar', 'Login fehlgeschlagen (TH_LC_USER/TH_LC_PASS pruefen).');
    th_finish();
    exit(TH_EXIT_SKIP);
}
$cookies = $login['cookies'];

$burst     = max(2, min((int)th_cfg('TH_LC_BURST', 10), 50));
$numBase   = (int)th_cfg('TH_LC_NUMBER_BASE', 900000);
$ramLimit  = (float)th_cfg('TH_ABORT_RAM_PERCENT', 85);
$loadLimit = (float)th_cfg('TH_ABORT_LOAD', 8.0);
$diskLimit = (float)th_cfg('TH_ABORT_DISK_PERCENT', 90);

$preAbort = lc_host_abort($ramLimit, $loadLimit, $diskLimit);
if ($preAbort !== null) {
    th_finding('hoch', 'LC-STRESS', 'Burst-Test vorab abgebrochen', 'Host-Schutzschwelle erreicht: ' . $preAbort, 'Last reduzieren bzw. Host-Ressourcen pruefen.');
    th_resilience(1, 'Vorab-Abbruch wegen Host-Schwelle');
    th_finish();
    exit(th_exit_code());
}

// --- Teil A: Lost-Update (parallele ADDs mit unterschiedlichen Zeitstempeln) --
$freeA = lc_pick_free_number($cookies, $base, $numBase);
if ($freeA === null) {
    th_skip('Freie Test-Schwimmernummer verfuegbar', 'Keine freie Nummer im Testbereich gefunden.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$initialA = lc_precreate($cookies, $base, $freeA);
$cmdsA    = [];
for ($i = 0; $i < $burst; $i++) {
    $cmdsA[] = ['kommando' => 'ADD', 'parameter' => [$freeA, 1, 1], 'timestamp' => lc_ts() . '-' . $i];
}
$burstA = lc_send_burst($cookies, $base, $cmdsA, $burst);

$swA    = lc_get_swimmer($cookies, $base, $freeA);
$finalA = $swA === null ? -1 : (int)($swA['bahnanzahl'] ?? 0);
$expectedA = max(0, $initialA) + $burst;
$lostA  = max(0, $expectedA - max(0, $finalA));

// --- Teil B: Idempotenz (parallele ADDs mit identischem Zeitstempel) ----------
$finalB    = null;
$expectedB = null;
$burstB    = null;
$cleanB    = null;
$freeB     = lc_pick_free_number($cookies, $base, $numBase);
if ($freeB === null) {
    th_note('Keine zweite freie Nummer gefunden; Idempotenz-Teil uebersprungen.');
} else {
    $initialB = lc_precreate($cookies, $base, $freeB);
    $ts    = lc_ts();
    $cmdsB = [];
    for ($i = 0; $i < $burst; $i++) {
        $cmdsB[] = ['kommando' => 'ADD', 'parameter' => [$freeB, 1, 1], 'timestamp' => $ts];
    }
    $burstB = lc_send_burst($cookies, $base, $cmdsB, $burst);
    $swB    = lc_get_swimmer($cookies, $base, $freeB);
    $finalB = $swB === null ? -1 : (int)($swB['bahnanzahl'] ?? 0);
    $expectedB = max(0, $initialB) + 1; // nur eine Anwendung trotz burst-fachem Senden
}

// --- Teardown -----------------------------------------------------------------
$cleanA = lc_delete_swimmer($cookies, $base, $freeA);
if ($freeB !== null) {
    $cleanB = lc_delete_swimmer($cookies, $base, $freeB);
}
if (!$cleanA || $cleanB === false) {
    th_note('Teardown teilweise fehlgeschlagen: Test-Schwimmer konnten nicht entfernt werden (Admin-Recht pruefen).');
}

$serverErrors = $burstA['server_errors'] + (int)($burstB['server_errors'] ?? 0);

th_metric('lc_burst.size', $burst, 'parallel');
th_metric('lc_burst.initial_a', max(0, $initialA), 'bahnanzahl');
th_metric('lc_burst.expected_a', $expectedA, 'bahnanzahl');
th_metric('lc_burst.final_a', $finalA, 'bahnanzahl');
th_metric('lc_burst.lost_updates', $lostA, 'verloren');
th_metric('lc_burst.duration_a_s', $burstA['duration_s'], 's');
th_metric('lc_burst.server_errors', $serverErrors, 'Fehler');
if ($finalB !== null) {
    th_metric('lc_burst.expected_b', (int)$expectedB, 'bahnanzahl');
    th_metric('lc_burst.final_b_idempotent', $finalB, 'bahnanzahl');
}

$okErrors = th_check(
    'LC-Burst: keine Serverfehler (5xx/curl)',
    $serverErrors === 0,
    $serverErrors . ' fehlerhafte Antworten',
    'hoch',
    'Deadlock/Lock-Timeout der parallelen Schreibvorgaenge pruefen (LaneCounter-Log/DB).'
);
$okLost = th_check(
    'LC-Burst: kein Lost-Update bei parallelem ADD',
    $lostA === 0,
    'bahnanzahl=' . $finalA . ' (erwartet ' . $expectedA . ', verloren ' . $lostA . ')',
    'kritisch',
    'aendere_bahnanzahl_um atomar machen: UPDATE ... SET bahnanzahl = bahnanzahl + ? bzw. SELECT ... FOR UPDATE.'
);
if ($finalB !== null) {
    th_check(
        'LC-Burst: Idempotenz haelt (identischer Zeitstempel -> nur eine Anwendung)',
        $finalB === $expectedB,
        'bahnanzahl=' . $finalB . ' (erwartet ' . $expectedB . ')',
        'kritisch',
        'Idempotenz in erstelle_action absichern (UNIQUE-Constraint auf zeitstempel+kommando+parameter).'
    );
} else {
    th_skip('LC-Burst: Idempotenz-Teil', 'Keine zweite freie Nummer verfuegbar.');
}

if ($lostA > 0 || ($finalB !== null && $finalB > $expectedB)) {
    $score = 0;
} elseif ($serverErrors > 0) {
    $score = 2;
} else {
    $score = 4;
}
th_resilience($score, 'LaneCounter parallele ADD-Atomicity');

th_finish();
exit(th_exit_code());
