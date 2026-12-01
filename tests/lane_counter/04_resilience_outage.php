<?php
/**
 * @doc-file
 * @doc-id tests.lane_counter.04_resilience_outage
 * @doc-kind test-suite
 * @doc-purpose Resilienz-/Offline-Test der LaneCounter-Aktionsroute: simuliert den Verbindungsausfall
 *             der Bahnenzaehler (im Client gepufferte, noch nicht gesendete Klicks), das Nachsenden des
 *             Puffers nach dem Reconnect sowie die Idempotenz beim erneuten Senden identischer Aktionen.
 *             Gegenprobe ausschliesslich ueber die lesende GET-Aktion (bahnanzahl), ohne externen DB-Zugriff.
 * @doc-entry CLI: php tests/lane_counter/04_resilience_outage.php
 * @doc-input TH_LC_URL, TH_LC_USER, TH_LC_PASS, TH_LC_NUMBER_BASE, TH_LC_RESILIENCE_FLUSH,
 *            TH_LC_RESILIENCE_EXTRA, TH_ABORT_RAM_PERCENT, TH_ABORT_LOAD, TH_ABORT_DISK_PERCENT,
 *            TH_RESILIENCE_ALLOW_SERVICE_RESTART, TH_RESILIENCE_RESTART_CMD, TH_RESILIENCE_RECOVERY_WAIT_S.
 * @doc-output PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Legt Test-Schwimmer und actions an; Test-Schwimmer werden im Teardown wieder entfernt.
 * @doc-note Testdaten werden ueber hohe Schwimmernummern (TH_LC_NUMBER_BASE) von Echtdaten getrennt.
 *           Die actions-Eintraege bleiben mangels Loeschroute bestehen und sind nur auf Testinstanzen
 *           unkritisch. Rein additive Testhilfe; der LaneCounter-Code wird nicht veraendert. Ein optionaler
 *           Server-Neustart (Szenario E) laeuft nur nach ausdruecklicher Freigabe per Konfiguration.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';
require_once dirname(__DIR__) . '/lib/lanecounter.php';

/**
 * Sucht eine noch freie Schwimmernummer im Testbereich.
 *
 * @doc-function tests.lane_counter.04.ro_pick_free_number
 * @doc-purpose Stellt sicher, dass die Simulation auf einem unbenutzten Schwimmer startet.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @param int $numBase Basis der Zufallssuche.
 * @return int|null Freie Nummer oder null.
 */
function ro_pick_free_number(string $cookies, string $base, int $numBase): ?int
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
 * Liest die aktuelle bahnanzahl eines Schwimmers als Ganzzahl.
 *
 * @doc-function tests.lane_counter.04.ro_bahnanzahl
 * @doc-purpose Gegenprobe der serverseitig gespeicherten Bahnanzahl fuer die Szenario-Vergleiche.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @param int $nummer Schwimmernummer.
 * @return int bahnanzahl oder -1, wenn der Schwimmer nicht ermittelbar ist.
 */
function ro_bahnanzahl(string $cookies, string $base, int $nummer): int
{
    $sw = lc_get_swimmer($cookies, $base, $nummer);
    return $sw === null ? -1 : (int)($sw['bahnanzahl'] ?? 0);
}

/**
 * Prueft, ob eine HTTP-Antwort als Serverfehler zu werten ist.
 *
 * @doc-function tests.lane_counter.04.ro_server_error
 * @doc-purpose Zaehlt Verbindungsabbrueche und 5xx-Antworten als Serverfehler.
 * @param array{status:int,error:string} $r Antwort der Aktionsroute.
 * @return bool true bei Transportfehler, Status 0 oder Status >= 500.
 */
function ro_server_error(array $r): bool
{
    $status = (int)($r['status'] ?? 0);
    return (($r['error'] ?? '') !== '') || $status === 0 || $status >= 500;
}

th_boot('lane_counter/04_resilience_outage', 'LaneCounter Offline-Puffer/Reconnect-Idempotenz (Resilienz)');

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

$numBase   = (int)th_cfg('TH_LC_NUMBER_BASE', 900000);
$flushK    = min(8, max(1, (int)th_cfg('TH_LC_RESILIENCE_FLUSH', 8)));
$extraM    = min(9, max(3, (int)th_cfg('TH_LC_RESILIENCE_EXTRA', 6)));
$ramLimit  = (float)th_cfg('TH_ABORT_RAM_PERCENT', 85);
$loadLimit = (float)th_cfg('TH_ABORT_LOAD', 8.0);
$diskLimit = (float)th_cfg('TH_ABORT_DISK_PERCENT', 90);

$preAbort = lc_host_abort($ramLimit, $loadLimit, $diskLimit);
if ($preAbort !== null) {
    th_finding('hoch', 'LC-STRESS', 'Resilienz-Test vorab abgebrochen', 'Host-Schutzschwelle erreicht: ' . $preAbort, 'Last reduzieren bzw. Host-Ressourcen pruefen.');
    th_resilience(1, 'Vorab-Abbruch wegen Host-Schwelle');
    th_finish();
    exit(th_exit_code());
}

$createdSwimmers = [];
$serverErrors    = 0;
$requestCount    = 0;

// --- Szenario A: Offline-Puffer -> Flush --------------------------------------
$freeA = ro_pick_free_number($cookies, $base, $numBase);
if ($freeA === null) {
    th_skip('Freie Test-Schwimmernummer verfuegbar', 'Keine freie Nummer im Testbereich gefunden.');
    th_finish();
    exit(TH_EXIT_SKIP);
}
$createdSwimmers[] = $freeA;

$seedA = lc_seed_swimmers($cookies, $base, [['nummer' => $freeA, 'vorname' => 'Resilienz', 'nachname' => 'Offline']]);
th_check('LC-Resilienz: Test-Schwimmer angelegt (A)', $seedA['ok'], $seedA['detail'], 'hoch', 'Schwimmer-Anlage im Admin-Kontext pruefen (Rechte/Route).');

$initialA = ro_bahnanzahl($cookies, $base, $freeA);

// Puffer wie im Client: mehrere Klicks werden lokal gesammelt und erst als Batch gesendet.
$puffer = [];
for ($i = 0; $i < $flushK; $i++) {
    $puffer[] = ['kommando' => 'ADD', 'parameter' => [$freeA, 1, 1], 'timestamp' => lc_ts() . '-' . $i];
}

$requestCount++;
$flushA = lc_action($cookies, $base, $puffer);
if (ro_server_error($flushA)) {
    $serverErrors++;
}
$finalA = ro_bahnanzahl($cookies, $base, $freeA);
$expA   = $initialA + $flushK;

th_metric('lc_resilience.flush.size', $flushK, 'Aktionen');
th_metric('lc_resilience.flush.expected_a', $expA, 'bahnanzahl');
th_metric('lc_resilience.flush.final_a', $finalA, 'bahnanzahl');

th_check(
    'LC-Resilienz: gepufferter Flush vollstaendig uebernommen (kein Verlust)',
    $finalA === $expA,
    'bahnanzahl=' . $finalA . ' (erwartet ' . $expA . ', Puffer ' . $flushK . ')',
    'kritisch',
    'Batch-Verarbeitung in handle_action pruefen: alle gepufferten ADD-Kommandos muessen angewendet werden.'
);

// --- Szenario B: Reconnect-Retry / Idempotenz ---------------------------------
$requestCount++;
$flushB = lc_action($cookies, $base, $puffer); // identische Zeitstempel und Parameter wie in A
if (ro_server_error($flushB)) {
    $serverErrors++;
}
$finalB = ro_bahnanzahl($cookies, $base, $freeA);
$expB   = $expA; // erneutes Senden darf nichts aendern

th_metric('lc_resilience.retry.expected_b', $expB, 'bahnanzahl');
th_metric('lc_resilience.retry.final_b_idempotent', $finalB, 'bahnanzahl');

th_check(
    'LC-Resilienz: Reconnect-Nachsenden idempotent (kein Doppelzaehlen)',
    $finalB === $expB,
    'bahnanzahl=' . $finalB . ' (erwartet ' . $expB . ', Puffer ' . $flushK . ' erneut gesendet)',
    'kritisch',
    'Idempotenz in erstelle_action absichern (UNIQUE-Constraint auf zeitstempel+kommando+parameter).'
);

// --- Szenario C: Mehrfach-Flush / Teil-Offline ---------------------------------
$extraActions = [];
for ($i = 0; $i < $extraM; $i++) {
    $extraActions[] = ['kommando' => 'ADD', 'parameter' => [$freeA, 1, 2], 'timestamp' => lc_ts() . '-c' . $i];
}
$chunks = array_chunk($extraActions, (int)ceil($extraM / 3));
foreach ($chunks as $chunk) {
    $requestCount++;
    $flushC = lc_action($cookies, $base, $chunk);
    if (ro_server_error($flushC)) {
        $serverErrors++;
    }
    usleep(200000);
}
$finalC = ro_bahnanzahl($cookies, $base, $freeA);
$expC   = $expA + $extraM;

th_metric('lc_resilience.multi.extra', $extraM, 'Aktionen');
th_metric('lc_resilience.multi.chunks', count($chunks), 'Chunks');
th_metric('lc_resilience.multi.expected_c', $expC, 'bahnanzahl');
th_metric('lc_resilience.multi.final_c', $finalC, 'bahnanzahl');

th_check(
    'LC-Resilienz: mehrere Teil-Flushs kumulativ vollstaendig (kein Verlust)',
    $finalC === $expC,
    'bahnanzahl=' . $finalC . ' (erwartet ' . $expC . ', +' . $extraM . ' in ' . count($chunks) . ' Chunks)',
    'hoch',
    'Teil-Offline-Nachschuebe pruefen: chunkweise Batches duerfen weder verloren gehen noch doppelt zaehlen.'
);

// --- Szenario D: Uhrenversatz / Geraete-Kollision -----------------------------
$counters = lc_spawn_counters($user, $pass, $base, 2);
$deltaD   = null;
$freeD    = null;
if (count($counters) < 2) {
    th_skip('LC-Resilienz: Geraete-Kollision (2 Sessions)', 'Es konnten nicht zwei getrennte Zaehler-Sessions erzeugt werden.');
} else {
    $freeD = ro_pick_free_number($cookies, $base, $numBase);
    if ($freeD === null) {
        th_skip('LC-Resilienz: Geraete-Kollision (freie Nummer)', 'Keine freie Nummer im Testbereich gefunden.');
    } else {
        $createdSwimmers[] = $freeD;
        lc_seed_swimmers($cookies, $base, [['nummer' => $freeD, 'vorname' => 'Resilienz', 'nachname' => 'Kollision']]);
        $initialD = ro_bahnanzahl($cookies, $base, $freeD);

        $tsD    = lc_ts();
        $paramD = [$freeD, 1, 1];
        $cmdD   = [['kommando' => 'ADD', 'parameter' => $paramD, 'timestamp' => $tsD]];

        $requestCount += 2;
        $rD1 = lc_action($counters[0], $base, $cmdD);
        $rD2 = lc_action($counters[1], $base, $cmdD);
        $errD = ro_server_error($rD1) || ro_server_error($rD2);
        if ($errD) {
            $serverErrors++;
        }
        $finalD = ro_bahnanzahl($cookies, $base, $freeD);
        $deltaD = $finalD - $initialD;

        th_check(
            'LC-Resilienz: Geraete-Kollision ohne Serverfehler (D)',
            !$errD,
            'zwei identische Aktionen (Ts=' . $tsD . '), Antworten HTTP ' . (int)$rD1['status'] . '/' . (int)$rD2['status'],
            'hoch',
            'Kollidierende identische Aktionen koennen dieselbe Zeile sperren - Lock-Wartezeit/Fehlerlog pruefen.'
        );
        th_metric('lc_resilience.kollision.delta', (int)$deltaD, 'bahnanzahl');

        if ($deltaD === 1) {
            th_note('Geraete-Kollision: identische Aktion (zeitstempel+kommando+parameter) wurde dedupliziert (delta=1).');
            th_finding(
                'niedrig',
                'LC-RES',
                'Geraete-Kollision dedupliziert (moeglicher legitimer Verlust)',
                'Zwei getrennte Zaehler-Sessions sendeten exakt dieselbe Aktion (ts=' . $tsD . '); der Server zaehlte sie nur einmal.',
                'Bei identischem Uhrenversatz koennen echte Doppelklicks kollabieren - Idempotenzschluessel ggf. um client_id erweitern.',
                'lane_counter'
            );
        } else {
            th_note('Geraete-Kollision: zwei identische Aktionen wurden getrennt verarbeitet (delta=' . $deltaD . ', kein Kollaps).');
        }
    }
}

// --- Szenario E: optionaler Server-Neustart (nur nach Freigabe) ----------------
$allowRestart = (string)th_cfg('TH_RESILIENCE_ALLOW_SERVICE_RESTART', '0') === '1';
$restartCmd   = (string)th_cfg('TH_RESILIENCE_RESTART_CMD', '');
if (!$allowRestart || $restartCmd === '') {
    th_skip('Resilienz: Server-Neustart', 'TH_RESILIENCE_ALLOW_SERVICE_RESTART nicht gesetzt.');
} else {
    shell_exec($restartCmd);

    $waitS      = max(1, (int)th_cfg('TH_RESILIENCE_RECOVERY_WAIT_S', 30));
    $deadline   = microtime(true) + $waitS;
    $reachable  = false;
    $reachMs    = 0.0;
    $tStart     = microtime(true);
    while (microtime(true) < $deadline) {
        $pf = th_preflight($base);
        if ($pf['reachable']) {
            $reachable = true;
            $reachMs   = round((microtime(true) - $tStart) * 1000, 1);
            break;
        }
        usleep(1000000);
    }
    th_metric('lc_resilience.restart.recovery_ms', $reachMs, 'ms');
    th_check(
        'LC-Resilienz: Server nach Neustart erreichbar',
        $reachable,
        $reachable ? 'erreichbar nach ' . $reachMs . ' ms' : 'nicht erreichbar innerhalb ' . $waitS . ' s',
        'hoch',
        'Neustart-/Recovery-Zeit pruefen (z.B. PHP-FPM/DB-Verbindung).'
    );

    if ($reachable) {
        $relogin = lc_login($user, $pass, $base);
        $rc      = $relogin['ok'] ? $relogin['cookies'] : $cookies;

        $freeE = ro_pick_free_number($rc, $base, $numBase);
        if ($freeE === null) {
            th_skip('LC-Resilienz: Batch nach Neustart', 'Keine freie Nummer im Testbereich gefunden.');
        } else {
            $createdSwimmers[] = $freeE;
            lc_seed_swimmers($rc, $base, [['nummer' => $freeE, 'vorname' => 'Resilienz', 'nachname' => 'Neustart']]);
            $initialE = ro_bahnanzahl($rc, $base, $freeE);

            $pufferE = [];
            for ($i = 0; $i < $flushK; $i++) {
                $pufferE[] = ['kommando' => 'ADD', 'parameter' => [$freeE, 1, 1], 'timestamp' => lc_ts() . '-e' . $i];
            }
            $requestCount++;
            $flushE = lc_action($rc, $base, $pufferE);
            if (ro_server_error($flushE)) {
                $serverErrors++;
            }
            $finalE = ro_bahnanzahl($rc, $base, $freeE);
            $expE   = $initialE + $flushK;
            th_metric('lc_resilience.restart.expected_e', $expE, 'bahnanzahl');
            th_metric('lc_resilience.restart.final_e', $finalE, 'bahnanzahl');
            th_check(
                'LC-Resilienz: gepufferter Batch nach Neustart vollstaendig',
                $finalE === $expE,
                'bahnanzahl=' . $finalE . ' (erwartet ' . $expE . ')',
                'kritisch',
                'Nach dem Neustart muessen nachgesendete Puffer vollstaendig und ohne Verlust angewendet werden.'
            );
        }
    } else {
        th_skip('LC-Resilienz: Batch nach Neustart', 'Server war nach dem Neustart nicht erreichbar.');
    }
}

// --- Teardown -----------------------------------------------------------------
$teardown  = lc_login($user, $pass, $base);
$adminCook = $teardown['ok'] ? $teardown['cookies'] : $cookies;
if ($createdSwimmers !== []) {
    $removed = lc_delete_swimmers($adminCook, $base, $createdSwimmers);
    if ($removed !== count($createdSwimmers)) {
        th_note('Teardown teilweise fehlgeschlagen: ' . $removed . '/' . count($createdSwimmers) . ' Test-Schwimmer entfernt (Admin-Recht pruefen).');
    }
}

// --- Abschluss ----------------------------------------------------------------
$dataLoss = ($finalA !== $expA) || ($finalB !== $expB) || ($finalC !== $expC);

th_metric('lc_resilience.requests', $requestCount, 'Anfragen');
th_metric('lc_resilience.server_errors', $serverErrors, 'Fehler');
th_metric('lc_resilience.data_loss', $dataLoss ? 1 : 0, 'bool');

if ($dataLoss) {
    $score = 0;
} elseif ($serverErrors > 0) {
    $score = 2;
} else {
    $score = 4;
}
th_resilience($score, 'LaneCounter Offline-Puffer/Reconnect-Idempotenz');

th_finish();
exit(th_exit_code());
