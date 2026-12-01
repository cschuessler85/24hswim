<?php
/**
 * @doc-file
 * @doc-id tests.lane_counter.03_event_day_simulation
 * @doc-kind test-suite
 * @doc-purpose Verhaltens- und Lastsimulation eines Veranstaltungstages: erzeugt N simultane
 *             Bahnenzaehler (je eigene Session/clientID), die zeitgetaktet Bahnen hinzufuegen (ADD),
 *             prueft Konsistenz von App/Server/Datenbank, ueberwacht Latenz/Durchsatz/Ressourcen und
 *             belegt Wiederholbarkeit ueber mehrere Parameterprofile in einem Aufruf.
 * @doc-entry CLI: php tests/lane_counter/03_event_day_simulation.php
 * @doc-input tests/.env.test bzw. Umgebungsvariablen (TH_LC_URL, TH_LC_USER, TH_LC_PASS,
 *            TH_LC_SIM_*, TH_ABORT_*) sowie die Profildatei TH_LC_SIM_PROFILES_FILE.
 * @doc-output Harness-JSON (tests/_results/lane_counter_03_event_day_simulation.json) je Profil/Lauf;
 *             Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Legt Test-Schwimmer an, sendet viele POST /action (ADD) an die LaneCounter-Instanz
 *                  und entfernt die Test-Schwimmer im Teardown wieder.
 * @doc-note Rein additive Testhilfe; der LaneCounter-Code wird nicht veraendert. Testdaten leben in einem
 *           reservierten hohen Nummernbereich (TH_LC_SIM_NUMBER_BASE) fern der Echtdaten. Host-Schutz
 *           ueber TH_ABORT_*.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';
require_once dirname(__DIR__) . '/lib/lanecounter.php';

/**
 * Laedt die Profildatei; faellt bei fehlender/ungueltiger Datei auf ein einzelnes Default-Profil zurueck.
 *
 * @doc-function tests.lane_counter.03.ed_load_profiles
 * @doc-purpose Liefert die Liste der zu simulierenden Parameterprofile.
 * @param string $file Pfad zur JSON-Profildatei.
 * @return array<int,array<string,mixed>> Profil-Liste (mindestens ein leeres Profil).
 */
function ed_load_profiles(string $file): array
{
    if (is_file($file)) {
        $raw = json_decode((string)@file_get_contents($file), true);
        if (is_array($raw) && isset($raw['profiles']) && is_array($raw['profiles']) && $raw['profiles'] !== []) {
            return array_values($raw['profiles']);
        }
    }
    return [[]];
}

/**
 * Verdichtet ein Profil mit den .env.test-Defaults zu einer vollstaendigen Parameterliste.
 *
 * @doc-function tests.lane_counter.03.ed_resolve
 * @doc-purpose Macht das Konfigurationsinterface robust: Profilwerte schlagen Env-Defaults, sonst Default.
 * @param array<string,mixed> $profile Profil aus der JSON-Datei (kann leer sein).
 * @return array<string,mixed> Aufgeloeste Parameter.
 */
function ed_resolve(array $profile): array
{
    $i = static fn (mixed $v, int $d): int => (int)($v ?? $d);
    $f = static fn (mixed $v, float $d): float => (float)($v ?? $d);
    return [
        'name'                 => (string)($profile['name'] ?? 'default'),
        'swimmer_scope'        => in_array((string)($profile['swimmer_scope'] ?? th_cfg('TH_LC_SIM_SWIMMER_SCOPE', 'per_counter')), ['per_counter', 'shared'], true)
            ? (string)($profile['swimmer_scope'] ?? th_cfg('TH_LC_SIM_SWIMMER_SCOPE', 'per_counter'))
            : 'per_counter',
        'clients'              => max(1, $i($profile['clients'] ?? null, (int)th_cfg('TH_LC_SIM_CLIENTS', 16))),
        'swimmers_per_counter' => max(1, $i($profile['swimmers_per_counter'] ?? null, (int)th_cfg('TH_LC_SIM_SWIMMERS', 4))),
        'interval_ms'          => max(50, $i($profile['interval_ms'] ?? null, (int)th_cfg('TH_LC_SIM_INTERVAL_MS', 1000))),
        'jitter_ms'            => max(0, $i($profile['jitter_ms'] ?? null, (int)th_cfg('TH_LC_SIM_JITTER_MS', 250))),
        'stagger_ms'           => max(0, $i($profile['stagger_ms'] ?? null, (int)th_cfg('TH_LC_SIM_STAGGER_MS', 0))),
        'duration_s'           => max(0.0, $f($profile['duration_s'] ?? null, (float)th_cfg('TH_LC_SIM_DURATION_S', 20))),
        'clicks_per_counter'   => max(0, $i($profile['clicks_per_counter'] ?? null, (int)th_cfg('TH_LC_SIM_CLICKS_PER_COUNTER', 0))),
        'repeats'              => max(1, $i($profile['repeats'] ?? null, (int)th_cfg('TH_LC_SIM_REPEATS', 2))),
        'number_base'          => max(1, $i($profile['number_base'] ?? null, (int)th_cfg('TH_LC_SIM_NUMBER_BASE', 900000))),
        'p95_ms'               => max(1.0, $f($profile['p95_ms'] ?? null, (float)th_cfg('TH_LC_SIM_P95_MS', 1500))),
        'max_error_percent'    => max(0.0, $f($profile['max_error_percent'] ?? null, (float)th_cfg('TH_LC_SIM_MAX_ERROR_PERCENT', 1.0))),
    ];
}

/**
 * Entfernt Test-Zeilen (actions + schwimmer) eines Nummernbands aus der Testdatenbank (Stand 0).
 *
 * @doc-function tests.lane_counter.03.ed_purge_range
 * @doc-purpose Stellt deterministische Startbedingungen her, indem Vorlauf-Reste der Testnummern entfernt werden.
 * @param PDO|null $pdo Test-Datenbankverbindung (null = nicht verfuegbar).
 * @param int $from Untere Nummerngrenze (inklusive).
 * @param int $to Obere Nummerngrenze (inklusive).
 * @return array{ok:bool,actions:int,swimmer:int,reason:string}
 */
function ed_purge_range(?PDO $pdo, int $from, int $to): array
{
    if ($pdo === null) {
        return ['ok' => false, 'actions' => 0, 'swimmer' => 0, 'reason' => 'keine Testdatenbank'];
    }
    try {
        $pdo->beginTransaction();
        $a = $pdo->prepare("DELETE FROM actions WHERE CAST(JSON_EXTRACT(parameter, '\$[0]') AS SIGNED) BETWEEN ? AND ?");
        $a->execute([$from, $to]);
        $actions = $a->rowCount();
        $s = $pdo->prepare('DELETE FROM schwimmer WHERE nummer BETWEEN ? AND ?');
        $s->execute([$from, $to]);
        $swimmer = $s->rowCount();
        $pdo->commit();
        return ['ok' => true, 'actions' => $actions, 'swimmer' => $swimmer, 'reason' => ''];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'actions' => 0, 'swimmer' => 0, 'reason' => 'DB-Purge nicht moeglich (Tabelle fehlt?)'];
    }
}

/**
 * Liest eine Momentaufnahme aller Schwimmer ueber die GET-Aktion (einzelner Aufruf).
 *
 * @doc-function tests.lane_counter.03.ed_snapshot
 * @doc-purpose Effiziente Gegenprobe des gespeicherten Zustands ohne eine Anfrage je Schwimmer.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @return array<int,array<string,mixed>> Schwimmer, indiziert nach Nummer.
 */
function ed_snapshot(string $cookies, string $base): array
{
    $r = lc_action($cookies, $base, [['kommando' => 'GET', 'parameter' => [], 'timestamp' => lc_ts()]]);
    $d = json_decode((string)$r['body'], true);
    $map = [];
    foreach ((array)($d['updates'] ?? []) as $sw) {
        if (is_array($sw) && isset($sw['nummer'])) {
            $map[(int)$sw['nummer']] = $sw;
        }
    }
    return $map;
}

/**
 * Verbucht ein einzelnes Aktions-Ergebnis in die laufende Statistik.
 *
 * @doc-function tests.lane_counter.03.ed_tally
 * @doc-purpose Zaehlt Latenzen, Fehler, gueltige JSON-Antworten und akzeptierte Bahnen je Schwimmer.
 * @param array<string,mixed> $r HTTP-Ergebnis.
 * @param int $nummer Zugehoerige Schwimmernummer.
 * @param array<int,float> $latencies Latenzsammler (Referenz).
 * @param int $errors Fehlerzaehler (Referenz).
 * @param int $serverErrors Serverfehler (5xx/curl) (Referenz).
 * @param int $jsonOk Zaehler plausibler JSON-Antworten (Referenz).
 * @param array<int,int> $accepted Akzeptierte Bahnen je Nummer (Referenz).
 * @param int $totalReq Anfragenzaehler (Referenz).
 * @return void
 */
function ed_tally(array $r, int $nummer, array &$latencies, int &$errors, int &$serverErrors, int &$jsonOk, array &$accepted, int &$totalReq): void
{
    $totalReq++;
    $latencies[] = (float)($r['time_ms'] ?? 0.0);
    $status = (int)($r['status'] ?? 0);
    if (($r['error'] ?? '') !== '' || $status === 0) {
        $errors++;
        $serverErrors++;
        return;
    }
    if ($status >= 500) {
        $errors++;
        $serverErrors++;
        return;
    }
    if ($status >= 400) {
        $errors++;
        return;
    }
    $d = json_decode((string)($r['body'] ?? ''), true);
    if (!is_array($d) || !array_key_exists('results', $d)) {
        $errors++;
        return;
    }
    $jsonOk++;
    foreach ((array)$d['results'] as $res) {
        if (is_array($res) && ($res['kommando'] ?? '') === 'ADD' && (string)($res['status'] ?? '') === 'erfolgreich') {
            $accepted[$nummer] = ($accepted[$nummer] ?? 0) + (int)($res['anzahl'] ?? 1);
        }
    }
}

// ---------------------------------------------------------------------------
// Setup
// ---------------------------------------------------------------------------
th_boot('lane_counter/03_event_day_simulation', 'Veranstaltungstag-Simulation: N simultane Bahnenzaehler im Live-Betrieb');

$base = lc_url();
th_require_target($base, 'LaneCounter');

$user = (string)th_cfg('TH_LC_USER', 'admin');
$pass = (string)th_cfg('TH_LC_PASS', '');
if ($pass === '') {
    th_skip('LaneCounter-Login konfiguriert (TH_LC_USER/TH_LC_PASS)', 'Kein Passwort gesetzt.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$ramLimit  = (float)th_cfg('TH_ABORT_RAM_PERCENT', 85);
$loadLimit = (float)th_cfg('TH_ABORT_LOAD', 8.0);
$diskLimit = (float)th_cfg('TH_ABORT_DISK_PERCENT', 90);
$maxTicks  = max(1, (int)th_cfg('TH_LC_SIM_MAX_TICKS', 100000));

// Admin-Session fuer Seed, Gegenproben und Teardown.
$adminLogin = lc_login($user, $pass, $base);
if (!$adminLogin['ok']) {
    th_skip('Angemeldete LaneCounter-Session verfuegbar', 'Login fehlgeschlagen (TH_LC_USER/TH_LC_PASS pruefen).');
    th_finish();
    exit(TH_EXIT_SKIP);
}
$admin = $adminLogin['cookies'];

$db = th_db();
$profilesFile = (string)th_cfg('TH_LC_SIM_PROFILES_FILE', '');
if ($profilesFile === '') {
    $profilesFile = TH_TESTS_ROOT . '/lane_counter/event_day.profiles.json';
}
$profiles = ed_load_profiles($profilesFile);

th_metric('sim.profile_file_found', is_file($profilesFile) ? 1 : 0, 'bool');
th_metric('sim.profiles', count($profiles), 'Profile');
th_note('Profildatei: ' . (is_file($profilesFile) ? $profilesFile : '(nicht gefunden - Env-Defaults aktiv)'));

$preAbort = lc_host_abort($ramLimit, $loadLimit, $diskLimit);
if ($preAbort !== null) {
    th_finding('hoch', 'LC-SIM', 'Simulation vorab abgebrochen', 'Host-Schutzschwelle erreicht: ' . $preAbort, 'Last reduzieren bzw. Host-Ressourcen pruefen.');
    th_resilience(1, 'Vorab-Abbruch wegen Host-Schwelle');
    th_finish();
    exit(th_exit_code());
}

$overallScore = 4;
$anyRun      = false;

// ---------------------------------------------------------------------------
// Profil-Laeufe
// ---------------------------------------------------------------------------
foreach ($profiles as $profIndex => $rawProfile) {
    $p = ed_resolve((array)$rawProfile);
    $label = $p['name'];

    th_note(sprintf(
        'Profil "%s": %d Zaehler, %d Schwimmer/Zaehler (%s), Intervall=%dms, Jitter=%dms, Stagger=%dms, Dauer=%.1fs, Klicks=%d, Wiederholungen=%d',
        $label, $p['clients'], $p['swimmers_per_counter'], $p['swimmer_scope'], $p['interval_ms'], $p['jitter_ms'],
        $p['stagger_ms'], $p['duration_s'], $p['clicks_per_counter'], $p['repeats']
    ));

    for ($rep = 0; $rep < $p['repeats']; $rep++) {
        $runTag = sprintf('%s#%d', $label, $rep + 1);
        $anyRun = true;

        // 1) Zaehler-Sessions (je eigener Login -> eigener clientID)
        $sessions = lc_spawn_counters($user, $pass, $base, $p['clients']);
        $activeClients = count($sessions);
        if ($activeClients < 1) {
            th_skip('Sim ' . $runTag . ': Zaehler-Sessions', 'Keine Session konnte erzeugt werden.');
            continue;
        }
        if ($activeClients < $p['clients']) {
            th_note(sprintf('Sim %s: nur %d/%d Zaehler-Sessions verfuegbar.', $runTag, $activeClients, $p['clients']));
        }

        $swimmers  = $p['swimmers_per_counter'];
        $shared    = $p['swimmer_scope'] === 'shared';
        $span      = $shared ? $swimmers : $activeClients * $swimmers;
        $bandStart = $p['number_base'] + $profIndex * 10000;

        // 2) Stand 0: Vorlauf-Reste im Nummernband entfernen (deterministisch) ODER frisches Band (keine DB).
        $purge = ed_purge_range($db, $bandStart, $bandStart + $span - 1);
        if ($purge['ok']) {
            $runBase = $bandStart;
        } else {
            $maxMul = max(1, intdiv(9000, max(1, $span)));
            $runBase = $bandStart + random_int(0, $maxMul - 1) * $span;
        }

        // Nummernzuordnung: per_counter -> je Zaehler eigene Schwimmer/Bahn c+1; shared -> gemeinsamer Pool.
        $nummern = [];
        if ($shared) {
            for ($s = 0; $s < $swimmers; $s++) {
                $nummern[] = $runBase + $s;
            }
        } else {
            for ($c = 0; $c < $activeClients; $c++) {
                for ($s = 0; $s < $swimmers; $s++) {
                    $nummern[] = $runBase + $c * $swimmers + $s;
                }
            }
        }

        // 3) Schwimmerdatensaetze vor dem Test vollstaendig anlegen und verifizieren.
        $seedList = [];
        foreach ($nummern as $n) {
            $seedList[] = ['nummer' => $n, 'vorname' => 'Sim', 'nachname' => 'Schwimmer ' . $n];
        }
        $seed = lc_seed_swimmers($admin, $base, $seedList);
        $seedSnap = ed_snapshot($admin, $base);
        $missing = [];
        foreach ($nummern as $n) {
            if (!isset($seedSnap[$n])) {
                $missing[] = $n;
            }
        }
        th_check(
            'Sim ' . $runTag . ': Schwimmerdatensaetze vor dem Lauf angelegt (' . $span . ')',
            $seed['ok'] && $missing === [] && $seedSnap[$nummern[0]]['bahnanzahl'] !== null,
            'Seed=' . $seed['detail'] . ' importiert=' . $seed['importiert'] . ' fehlend=' . count($missing),
            'hoch',
            'Admin-Import pruefen (Admin-Recht/Route) und DB-Erreichbarkeit der LaneCounter-Instanz pruefen.'
        );
        if ($missing !== []) {
            // Ohne vollstaendige Daten ist die Verifikation wertlos -> Lauf ueberspringen.
            lc_delete_swimmers($admin, $base, $nummern);
            th_skip('Sim ' . $runTag . ': Simulationslauf', count($missing) . ' Schwimmer konnten nicht angelegt werden.');
            $overallScore = min($overallScore, 2);
            continue;
        }

        // 4) Simulation: zeitgetaktete ADD-Klicks aller Zaehler.
        $ticks = $p['clicks_per_counter'] > 0
            ? $p['clicks_per_counter']
            : (int)floor(($p['duration_s'] * 1000) / $p['interval_ms']);
        $ticks = max(1, min($ticks, $maxTicks));

        $accepted    = array_fill_keys($nummern, 0);
        $latencies   = [];
        $errors      = 0;
        $serverErrors = 0;
        $jsonOk      = 0;
        $totalReq    = 0;
        $hostRamMax  = 0.0;
        $hostLoadMax = 0.0;
        $midOk       = true;
        $midSamples  = 0;
        $aborted     = null;

        $loopStart = microtime(true);
        for ($tick = 0; $tick < $ticks; $tick++) {
            $tickT0 = microtime(true);

            $batch  = [];
            $idxMap = [];
            for ($c = 0; $c < $activeClients; $c++) {
                $nummer = $shared
                    ? $runBase + (($c + $tick) % $swimmers)
                    : $runBase + $c * $swimmers + ($tick % $swimmers);
                $ts     = lc_ts() . '-c' . $c . '-t' . $tick;
                $batch[] = [
                    'method' => 'POST',
                    'url'    => $base . '/action',
                    'opt'    => [
                        'cookies' => $sessions[$c],
                        'json'    => [['kommando' => 'ADD', 'parameter' => [$nummer, 1, $c + 1], 'timestamp' => $ts]],
                        'follow'  => false,
                        'headers' => ['Accept' => 'application/json'],
                    ],
                ];
                $idxMap[count($batch) - 1] = $nummer;
            }

            if ($p['stagger_ms'] > 0 && $tick === 0) {
                // Gestaffelter Start: Zaehler treten nacheinander mit definiertem Zeitversatz an.
                foreach ($batch as $i => $req) {
                    if ($i > 0) {
                        usleep($p['stagger_ms'] * 1000);
                    }
                    $one = th_http_multi([$req], 1);
                    if (isset($one[0])) {
                        ed_tally($one[0], $idxMap[$i], $latencies, $errors, $serverErrors, $jsonOk, $accepted, $totalReq);
                    }
                }
            } else {
                foreach (th_http_multi($batch, $activeClients) as $i => $res) {
                    ed_tally($res, $idxMap[$i] ?? 0, $latencies, $errors, $serverErrors, $jsonOk, $accepted, $totalReq);
                }
            }

            // Monitoring waehrend des Laufs (Ressourcen).
            $ram  = th_ram_percent();
            $load = th_load1();
            if ($ram !== null) {
                $hostRamMax = max($hostRamMax, $ram);
            }
            if ($load !== null) {
                $hostLoadMax = max($hostLoadMax, $load);
            }

            // Zwischenkonsistenz: serverseitige Bahnanzahl-Pruefung in der Laufmitte.
            if ($ticks >= 4 && ($tick + 1) === (int)round($ticks / 2)) {
                $midRows = lc_check_bahnanzahlen($admin, $base);
                $set = array_flip($nummern);
                foreach ($midRows as $row) {
                    $sid = (int)($row['schwimmerID'] ?? -1);
                    if (isset($set[$sid])) {
                        $midOk = false;
                    }
                }
                $midSamples++;
            }

            // Host-Abbruch.
            $abort = lc_host_abort($ramLimit, $loadLimit, $diskLimit);
            if ($abort !== null) {
                $aborted = $abort;
                th_finding('hoch', 'LC-SIM', 'Sim ' . $runTag . ': Lauf abgebrochen', 'Host-Schutzschwelle erreicht: ' . $abort, 'Last/Intervall reduzieren bzw. Host-Ressourcen pruefen.');
                break;
            }

            // Intervall mit Jitter.
            $elapsedMs = (microtime(true) - $tickT0) * 1000.0;
            $target    = $p['interval_ms'] + ($p['jitter_ms'] > 0 ? random_int(-$p['jitter_ms'], $p['jitter_ms']) : 0);
            $sleepMs   = (int)max(0, $target - $elapsedMs);
            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
            if ($p['duration_s'] > 0 && (microtime(true) - $loopStart) >= $p['duration_s']) {
                break;
            }
        }
        $durationRun = microtime(true) - $loopStart;

        // 5) Verifikation: gespeicherte bahnanzahl == akzeptierte Klicks je Schwimmer (kein Lost-Update).
        $finalSnap = ed_snapshot($admin, $base);
        $lostTotal = 0;
        $mismatch  = [];
        foreach ($nummern as $n) {
            $expected = (int)($accepted[$n] ?? 0);
            $actual   = isset($finalSnap[$n]) ? (int)($finalSnap[$n]['bahnanzahl'] ?? 0) : -1;
            if ($actual !== $expected) {
                $lostTotal += max(0, $expected - $actual);
                if (count($mismatch) < 5) {
                    $mismatch[] = $n . ':' . $actual . '!=' . $expected;
                }
            }
        }

        // Konsistenzpruefung (actions-Summe vs. schwimmer.bahnanzahl), gefiltert auf den Testbereich.
        $finalCheck = lc_check_bahnanzahlen($admin, $base);
        $set = array_flip($nummern);
        $inconsistencies = 0;
        foreach ($finalCheck as $row) {
            if (isset($set[(int)($row['schwimmerID'] ?? -1)])) {
                $inconsistencies++;
            }
        }

        // Echtzeit-Anzeige: GETB je Bahn liefert die erwarteten Schwimmer (nur bei disjunkten Bahnen sinnvoll).
        if (!$shared) {
            $touchedPerCounter = min($ticks, $swimmers);
            $laneOk = true;
            for ($c = 0; $c < $activeClients; $c++) {
                $lane = lc_get_lane($sessions[$c], $base, $c + 1);
                if (count($lane) !== $touchedPerCounter) {
                    $laneOk = false;
                    break;
                }
            }
            $okLane = th_check(
                'Sim ' . $runTag . ': Anzeige korrekt (GETB je Bahn liefert erwartete Schwimmer)',
                $laneOk,
                'je Bahn ' . $touchedPerCounter . ' erwartet',
                'mittel',
                'GETB/auf_bahn-Zuordnung der Aktionsroute pruefen.'
            );
        } else {
            $okLane = true;
            th_note('Sim ' . $runTag . ': GETB-Bahnenpruefung im Modus "shared" uebersprungen (auf_bahn wird von allen Zaehlern ueberschrieben).');
        }

        // 6) Teardown: Test-Schwimmer entfernen (Wiederholbarkeit).
        $removed = lc_delete_swimmers($admin, $base, $nummern);
        if ($removed < $span) {
            th_note(sprintf('Sim %s: Teardown entfernte %d/%d Schwimmer (Admin-Recht pruefen).', $runTag, $removed, $span));
        }

        // 7) Metriken
        $pct = th_percentiles($latencies);
        $tp  = th_throughput($totalReq, $durationRun, $errors);
        $prefix = 'sim.' . $label . '.' . ($rep + 1);
        th_metric($prefix . '.clients', $activeClients, 'Zaehler');
        th_metric($prefix . '.ticks', $ticks, 'Ticks');
        th_metric($prefix . '.requests', (int)$tp['requests'], 'Anfragen');
        th_metric($prefix . '.rps', (float)$tp['rps'], 'req/s');
        th_metric($prefix . '.error_rate', (float)$tp['error_rate'], '%');
        th_metric($prefix . '.p50_ms', (float)$pct['p50'], 'ms');
        th_metric($prefix . '.p95_ms', (float)$pct['p95'], 'ms');
        th_metric($prefix . '.p99_ms', (float)$pct['p99'], 'ms');
        th_metric($prefix . '.max_ms', (float)$pct['max'], 'ms');
        th_metric($prefix . '.lost_updates', $lostTotal, 'verloren');
        th_metric($prefix . '.db_inconsistencies', $inconsistencies, 'Schwimmer');
        th_metric($prefix . '.host_ram_max', $hostRamMax, '%');
        th_metric($prefix . '.host_load_max', $hostLoadMax, 'Load');
        th_metric($prefix . '.duration_s', round($durationRun, 3), 's');

        // 8) Checks / Erfolgskriterien
        $okErrors = th_check(
            'Sim ' . $runTag . ': Klicks fehlerfrei verarbeitet (keine Serverfehler)',
            $serverErrors === 0,
            $serverErrors . ' Serverfehler von ' . $totalReq . ' Anfragen',
            'hoch',
            'PHP-FPM-Pool/LaneCounter-Log unter Last pruefen (Deadlocks, Timeouts).'
        );
        $okErrRate = th_check(
            'Sim ' . $runTag . ': Fehlerrate unter ' . $p['max_error_percent'] . ' %',
            (float)$tp['error_rate'] < $p['max_error_percent'],
            'Fehlerrate=' . $tp['error_rate'] . '% (' . $errors . '/' . $totalReq . ')',
            'hoch',
            'Fehlerursachen im LaneCounter-Log pruefen und Kapazitaet (PHP-FPM/DB) anpassen.'
        );
        $okP95 = th_check(
            'Sim ' . $runTag . ': p95 unter ' . $p['p95_ms'] . ' ms',
            (float)$pct['p95'] < $p['p95_ms'],
            'p50=' . $pct['p50'] . 'ms p95=' . $pct['p95'] . 'ms p99=' . $pct['p99'] . 'ms',
            'mittel',
            'Indizes/Queries der Aktionsroute und PHP-FPM-Pool pruefen.'
        );
        $okLost = th_check(
            'Sim ' . $runTag . ': kein Lost-Update (bahnanzahl == akzeptierte Klicks)',
            $lostTotal === 0,
            'verloren=' . $lostTotal . ($mismatch !== [] ? ' (' . implode(', ', $mismatch) . ')' : ''),
            'kritisch',
            'aendere_bahnanzahl_um atomar machen: UPDATE ... SET bahnanzahl = bahnanzahl + ? bzw. SELECT ... FOR UPDATE.'
        );
        $okConsistency = th_check(
            'Sim ' . $runTag . ': DB konsistent (actions-Summe == bahnanzahl)',
            $inconsistencies === 0 && $midOk,
            'Abweichungen=' . $inconsistencies . ' (Zwischenprobe ok=' . ($midOk ? 'ja' : 'nein') . ', ' . $midSamples . 'x)',
            'kritisch',
            'Idempotenz/Atomaritat der Aktionsroute absichern (UNIQUE auf zeitstempel+kommando+parameter).'
        );
        $okHost = th_check(
            'Sim ' . $runTag . ': Host stabil (RAM/Load im Rahmen)',
            $aborted === null,
            $aborted === null ? ('RAM max=' . $hostRamMax . '%, Load max=' . $hostLoadMax) : ('Abbruch: ' . $aborted),
            'hoch',
            'Intervall erhoehen bzw. Host-Ressourcen pruefen.'
        );

        $passes = (int)$okErrors + (int)$okErrRate + (int)$okP95 + (int)$okLost + (int)$okConsistency + (int)$okLane + (int)$okHost;
        if ($lostTotal > 0 || $inconsistencies > 0 || !$midOk) {
            $score = 0;
        } elseif ($serverErrors > 0 || $aborted !== null) {
            $score = 2;
        } elseif ($passes >= 7) {
            $score = 4;
        } elseif ($passes >= 5) {
            $score = 3;
        } else {
            $score = 2;
        }
        $overallScore = min($overallScore, $score);

        if (!$okLost) {
            lc_delete_swimmers($admin, $base, $nummern);
        }
    }
}

// ---------------------------------------------------------------------------
// Optionale Check-Deck-Smoke-Pruefung (nur wenn konfiguriert)
// ---------------------------------------------------------------------------
$cdBase = th_base_url();
if ($cdBase !== '') {
    $cdUser = (string)th_cfg('TH_USER_ADMIN', '');
    $cdPass = (string)th_cfg('TH_PASS_ADMIN', '');
    if ($cdUser !== '' && $cdPass !== '') {
        $cdLogin = th_login($cdUser, $cdPass, $cdBase);
        if ($cdLogin['ok']) {
            $r = th_http('GET', $cdBase . '/dashboard/json_live.php?format=json', [
                'cookies' => $cdLogin['cookies'],
                'headers' => ['Accept' => 'application/json'],
            ]);
            $ok = (int)$r['status'] === 200 && is_array(json_decode((string)$r['body'], true));
            th_check(
                'Check-Deck: Live-Endpunkt antwortet unter Ereignislast',
                $ok,
                'HTTP ' . (int)$r['status'],
                'mittel',
                'Dashboard/json_live-Erreichbarkeit und PHP-FPM-Kapazitaet pruefen.'
            );
        } else {
            th_skip('Check-Deck: Live-Endpunkt', 'Login fehlgeschlagen (TH_USER_ADMIN/TH_PASS_ADMIN pruefen).');
        }
    } else {
        th_skip('Check-Deck: Live-Endpunkt', 'TH_USER_ADMIN/TH_PASS_ADMIN nicht konfiguriert.');
    }
} else {
    th_skip('Check-Deck: Live-Endpunkt', 'TH_BASE_URL nicht konfiguriert.');
}

$postAbort = lc_host_abort($ramLimit, $loadLimit, $diskLimit);
if ($postAbort !== null) {
    th_finding('hoch', 'LC-SIM', 'Host-Schwelle nach Simulation erreicht', 'Host-Schutzschwelle erreicht: ' . $postAbort, 'Last reduzieren bzw. Host-Ressourcen pruefen.');
    $overallScore = min($overallScore, 2);
}

if (!$anyRun) {
    th_skip('Simulation ausgefuehrt', 'Kein Simulationslauf konnte gestartet werden.');
    th_finish();
    exit(th_exit_code());
}

th_resilience($overallScore, 'Veranstaltungstag-Simulation (Bahnenzaehler unter Live-Bedingungen)');

th_finish();
exit(th_exit_code());
