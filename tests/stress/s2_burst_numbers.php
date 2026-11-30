<?php
/**
 * @doc-file
 * @doc-id tests.stress.s2_burst_numbers
 * @doc-kind test-suite
 * @doc-purpose Burst-/Atomicity-Test: mehrere parallele schreibende Startnummern-Operationen auf
 *             verschiedene Teilnehmer; anschliessend DB-Gegenprobe auf doppelt vergebene Startnummern.
 * @doc-entry CLI: php tests/stress/s2_burst_numbers.php
 * @doc-input TH_BASE_URL, TH_DB_*, TH_USER_ADMIN/TH_PASS_ADMIN, TH_STRESS_NUMBER_BURST,
 *            TH_STRESS_NUMBER_BURST_MAX.
 * @doc-output PM3-Ergebnis (tests/_results/...) inkl. Metriken und Findings; Exit 0=OK, 1=FAIL, 2=SETUP, 3=SKIP.
 * @doc-side-effects Legt Teilnehmer-Fixtures an, schreibt Startnummern und raeumt im Teardown auf.
 * @doc-note Ohne Test-DB wird die Suite als SKIP beendet, da die Gegenprobe eine Datenbank voraussetzt.
 *           Fuer echte Parallelitaet wird pro Operation eine eigene Admin-Session genutzt (kein Session-Locking).
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('stress/s2_burst_numbers', 'Parallele Startnummernvergabe (Atomicity)');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$user = (string)th_cfg('TH_USER_ADMIN', 'admin_root');
$pass = (string)th_cfg('TH_PASS_ADMIN', '');
if ($pass === '') {
    th_skip('Admin-Testkonto konfiguriert (TH_USER_ADMIN/TH_PASS_ADMIN)', 'Kein Passwort gesetzt.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$pdo = th_db_required();

$burst = max(1, min((int)th_cfg('TH_STRESS_NUMBER_BURST', 8), (int)th_cfg('TH_STRESS_NUMBER_BURST_MAX', 20)));

$ops         = [];
$usedNumbers = [];
$attempts    = 0;
while (count($ops) < $burst && $attempts < ($burst * 40)) {
    $attempts++;
    $num = th_fixture_free_number($pdo);
    if ($num === null) {
        break;
    }
    if (isset($usedNumbers[$num])) {
        continue;
    }
    $p = th_fixture_participant($pdo);
    $usedNumbers[$num] = true;
    $ops[] = ['id' => $p['id'], 'code' => $p['code'], 'nummer' => $num];
}

if ($ops === []) {
    th_skip('Freie Startnummern/Teilnehmer-Fixtures verfuegbar', 'Keine freien Startnummern gefunden.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$requests  = [];
$activeOps = [];
foreach ($ops as $op) {
    $login = th_login($user, $pass, $base);
    if (!$login['ok']) {
        continue;
    }
    $csrf = th_fetch_csrf($base . '/admin.php', $login['cookies']);
    if ($csrf === null) {
        continue;
    }
    $requests[]  = [
        'method' => 'POST',
        'url'    => $base . '/admin.php',
        'opt'    => [
            'cookies' => $login['cookies'],
            'post'    => [
                'ajax_action' => 'change_startnummer',
                'code'        => $op['code'],
                'neue_nummer' => $op['nummer'],
                'csrf_token'  => $csrf,
            ],
            'follow'  => false,
        ],
    ];
    $activeOps[] = $op;
}

if ($requests === []) {
    th_skip('Parallele Startnummern-Operationen moeglich', 'Kein Admin-Login/CSRF-Token verfuegbar.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$t0       = microtime(true);
$results  = th_http_multi($requests, count($requests));
$duration = microtime(true) - $t0;

$success      = 0;
$serverErrors = 0;
foreach ($results as $r) {
    $status = (int)$r['status'];
    if ($r['error'] !== '' || $status >= 500) {
        $serverErrors++;
    }
    $decoded = json_decode((string)$r['body'], true);
    if (is_array($decoded) && ($decoded['success'] ?? false) === true) {
        $success++;
    }
}

$dupes     = th_db_rows($pdo, "SELECT nummer FROM startnummern WHERE status = 'vergeben' GROUP BY nummer HAVING COUNT(*) > 1");
$dupeCount = count($dupes);

$mismatch = 0;
foreach ($activeOps as $i => $op) {
    $decoded = json_decode((string)($results[$i]['body'] ?? ''), true);
    if (is_array($decoded) && ($decoded['success'] ?? false) === true) {
        $sn = th_db_scalar($pdo, 'SELECT startnummer FROM teilnehmer WHERE id = ?', [$op['id']]);
        if ((int)$sn !== (int)$op['nummer']) {
            $mismatch++;
        }
    }
}

th_metric('burst.requests', count($activeOps), 'Anfragen');
th_metric('burst.success', $success, 'Erfolge');
th_metric('burst.duration_s', round($duration, 3), 's');
th_metric('burst.duplicate_numbers', $dupeCount, 'Duplikate');

$okDupes = th_check(
    'Burst: keine doppelt vergebenen Startnummern',
    $dupeCount === 0,
    $dupeCount . ' mehrfach vergebene Nummern',
    'kritisch',
    'Transaktionssperren (FOR UPDATE) in assign_startnummer pruefen.'
);
$okServer = th_check(
    'Burst: keine Serverfehler (5xx/curl)',
    $serverErrors === 0,
    $serverErrors . ' fehlerhafte Antworten',
    'hoch',
    'Fehler im Serverlog der parallelen Vergabe pruefen.'
);
$okSuccess = th_check(
    'Burst: alle parallelen Vergaben erfolgreich',
    $success === count($activeOps),
    $success . '/' . count($activeOps) . ' erfolgreich',
    'mittel',
    'Konfliktaufloesung bei paralleler Nummernvergabe pruefen.'
);
$okMapping = th_check(
    'Burst: vergebene Nummer stimmt mit Teilnehmer ueberein',
    $mismatch === 0,
    $mismatch . ' Abweichungen zwischen Anfrage und DB',
    'kritisch',
    'Konsistenz von teilnehmer.startnummer und startnummern pruefen.'
);

// Teardown: Testdaten vollstaendig entfernen.
foreach ($ops as $op) {
    th_fixture_remove_participant($pdo, (int)$op['id']);
}

if ($dupeCount > 0) {
    $score = 0;
} elseif ($serverErrors > 0 || $mismatch > 0) {
    $score = 2;
} elseif ($success === count($activeOps)) {
    $score = 4;
} else {
    $score = 3;
}
th_resilience($score, 'Atomicity der Startnummernvergabe');

th_finish();
exit(th_exit_code());
