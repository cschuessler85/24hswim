<?php
/**
 * @doc-file
 * @doc-id tests.functional.09_bridge_e2e
 * @doc-kind test-suite
 * @doc-purpose Ende-zu-Ende-Pruefung der LaneCounter-Bruecke: Uebernahme bezahlter Teilnehmer in die
 *             Zeitnahme (schwimmer), Spiegelung der ADD-Ereignisse nach bahn_ereignisse, Idempotenz ueber
 *             das Bindungs-Wasserzeichen sowie Nicht-Vererbung der Bahnen bei einem Nummernwechsel.
 * @doc-entry CLI: php tests/functional/09_bridge_e2e.php
 * @doc-input TH_BASE_URL (Check Deck), TH_DB_* (Testdatenbank), TH_LC_URL/TH_LC_USER/TH_LC_PASS (LaneCounter),
 *            optional TH_USER_ADMIN/TH_PASS_ADMIN sowie TH_LC_NUMBER_BASE/TH_LC_BRIDGE_EVENTS.
 * @doc-output PM3-Ergebnis (tests/_results/...json) inkl. Findings, Metriken und Resilience-Ampel.
 * @doc-side-effects Legt Testteilnehmer, schwimmer-/lc_bindung-Zeilen und bahn_ereignisse an und raeumt sie
 *                  im Teardown wieder auf; setzt Test-Aktionen an der LaneCounter-Testinstanz ab.
 * @doc-note Rein additive Testsuite; es wird kein Anwendungscode veraendert. Der Bruecken-Lauf wird bewusst
 *           ueber die CSRF-geschuetzte Route bridge.php ausgeloest.
 * @doc-note Testnummern werden im hohen Band (TH_LC_NUMBER_BASE, Standard 900000) angelegt, um die echten
 *           Veranstaltungsnummern nicht zu beruehren. LaneCounter-actions besitzen keine Loeschroute, daher
 *           verbleiben die Test-Aktionen im hohen Band auf der Testinstanz.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';
require_once dirname(__DIR__) . '/lib/lanecounter.php';

/**
 * @var array<string,mixed>|null $GLOBALS['be_teardown_state'] Daten fuer das Aufraeumen (PDO, Nummer, IDs, Session).
 */
$GLOBALS['be_teardown_state'] = null;
/** @var bool $GLOBALS['be_teardown_done'] Verhindert doppeltes Aufraeumen. */
$GLOBALS['be_teardown_done'] = false;

/**
 * Loest einen Bruecken-Lauf ueber die CSRF-geschuetzte Route bridge.php aus.
 *
 * @doc-function tests.functional.09.be_run_bridge
 * @doc-purpose Sendet den POST action=run mit frischem CSRF-Token und liefert Status und Meldung zurueck.
 * @doc-param string $base Check-Deck-Basis-URL.
 * @doc-param string $cookies Admin-Cookie-Jar.
 * @doc-return array{ok:bool,status:int,body:string,message:string} ok=true bei HTTP 200; message enthaelt die
 *         "Bruecke ausgefuehrt:"-Zeile, sofern die Antwort sie enthaelt.
 *
 * @param string $base Check-Deck-Basis-URL.
 * @param string $cookies Admin-Cookie-Jar.
 * @return array{ok:bool,status:int,body:string,message:string}
 */
function be_run_bridge(string $base, string $cookies): array
{
    $url = $base . '/bridge.php';
    $csrf = th_fetch_csrf($url, $cookies);
    if ($csrf === null) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'message' => 'Kein CSRF-Token auf bridge.php gefunden.'];
    }

    $r = th_http('POST', $url, [
        'cookies' => $cookies,
        'post'    => ['action' => 'run', 'csrf_token' => $csrf],
        'follow'  => true,
        'timeout' => (int)th_cfg('TH_HTTP_TIMEOUT', 30),
    ]);

    $body = (string)$r['body'];
    $message = '';
    if (preg_match('/Brücke ausgeführt:[^<]*/u', $body, $m) === 1) {
        $message = trim($m[0]);
    }

    return ['ok' => (int)$r['status'] === 200, 'status' => (int)$r['status'], 'body' => $body, 'message' => $message];
}

/**
 * Sucht eine freie Test-Startnummer im hohen Band.
 *
 * @doc-function tests.functional.09.be_free_number
 * @doc-purpose Liefert eine Nummer, die weder in teilnehmer.startnummer noch in lc_bindung oder schwimmer belegt ist.
 * @doc-param PDO $pdo Testdatenbank-Verbindung.
 * @doc-param int $base Untere Grenze des Testbands.
 * @doc-param int $span Zahl der zu pruefenden Nummern.
 * @doc-return int|null Freie Nummer oder null, wenn im Bereich keine frei ist.
 *
 * @param PDO $pdo Testdatenbank-Verbindung.
 * @param int $base Untere Grenze des Testbands.
 * @param int $span Zahl der zu pruefenden Nummern.
 * @return int|null
 */
function be_free_number(PDO $pdo, int $base, int $span = 10000): ?int
{
    for ($n = $base; $n < $base + $span; $n++) {
        $inT = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM teilnehmer WHERE startnummer = ?', [$n]);
        $inB = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM lc_bindung WHERE nummer = ?', [$n]);
        $inS = 0;
        try {
            $inS = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM schwimmer WHERE nummer = ?', [$n]);
        } catch (Throwable $e) {
            $inS = 0;
        }
        if ($inT === 0 && $inB === 0 && $inS === 0) {
            return $n;
        }
    }
    return null;
}

/**
 * Raeumt die im Test angelegten Daten wieder auf (Teardown, idempotent).
 *
 * @doc-function tests.functional.09.be_teardown
 * @doc-purpose Entfernt bahn_ereignisse, lc_bindung-Zeile, den LaneCounter-Schwimmer und die Testteilnehmer.
 * @doc-param void
 * @doc-return void
 * @doc-side-effects Loescht ausschliesslich die im Test erzeugten Datensaetze; Fehler werden nicht eskaliert.
 *
 * @return void
 */
function be_teardown(): void
{
    if ($GLOBALS['be_teardown_state'] === null || $GLOBALS['be_teardown_done'] === true) {
        return;
    }
    $GLOBALS['be_teardown_done'] = true;

    $state = $GLOBALS['be_teardown_state'];
    $pdo = $state['pdo'];
    $nummer = (int)$state['nummer'];
    $ids = array_values(array_filter(
        [(int)$state['id1'], (int)$state['id2']],
        static fn(int $v): bool => $v > 0
    ));

    try {
        if ($ids !== []) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare('DELETE FROM bahn_ereignisse WHERE teilnehmer_id IN (' . $placeholders . ')')->execute($ids);
        }
        if ($nummer > 0) {
            $pdo->prepare('DELETE FROM lc_bindung WHERE nummer = ?')->execute([$nummer]);
        }
    } catch (Throwable $e) {
        // Teardown-Fehler bewusst nicht eskalieren.
    }

    if ($nummer > 0 && (string)$state['lcCookies'] !== '' && (string)$state['lcBase'] !== '') {
        lc_delete_swimmer((string)$state['lcCookies'], (string)$state['lcBase'], $nummer);
    }

    foreach ($ids as $id) {
        th_fixture_remove_participant($pdo, $id);
    }
}

register_shutdown_function('be_teardown');

th_boot('functional/09_bridge_e2e', 'LaneCounter-Bruecke Ende-zu-Ende (Spiegelung, Idempotenz, Nicht-Vererbung)');

// --- Guard 1: Check-Deck-Ziel -------------------------------------------------
$base = th_base_url();
th_require_target($base, 'Check Deck');

// --- Guard 2: Testdatenbank ---------------------------------------------------
$pdo = th_db_required();

// --- Guard 3: LaneCounter-Ziel ------------------------------------------------
$lc = lc_url();
th_require_target($lc, 'LaneCounter');

// --- Guard 4: Admin-Login (Check Deck) ----------------------------------------
$login = th_login((string)th_cfg('TH_USER_ADMIN', ''), (string)th_cfg('TH_PASS_ADMIN', ''), $base);
if (!$login['ok']) {
    th_skip('Bridge E2E', 'Check-Deck-Admin-Login fehlgeschlagen (' . $login['detail'] . ').');
    th_finish();
    exit(TH_EXIT_SKIP);
}
$cookies = $login['cookies'];

// --- Guard 5: Bruecke konfiguriert? -------------------------------------------
$bridgeProbe = th_http('GET', $base . '/bridge.php', [
    'cookies' => $cookies,
    'follow'  => true,
    'timeout' => (int)th_cfg('TH_HTTP_TIMEOUT', 15),
]);
if (str_contains((string)$bridgeProbe['body'], 'nicht konfiguriert')) {
    th_skip('Bridge E2E', 'LC_DB_USER/LC_DB_PASS nicht konfiguriert.');
    th_finish();
    exit(TH_EXIT_SKIP);
}

// --- LaneCounter-Login (fuer ADD-Aktionen und Live-Gegenprobe) ----------------
$lcLogin = lc_login((string)th_cfg('TH_LC_USER', ''), (string)th_cfg('TH_LC_PASS', ''), $lc);
if (!$lcLogin['ok']) {
    th_skip('Bridge E2E', 'LaneCounter-Login fehlgeschlagen (' . $lcLogin['detail'] . ').');
    th_finish();
    exit(TH_EXIT_SKIP);
}
$lcCookies = $lcLogin['cookies'];

$score = 4;

// --- a) Freie Test-Startnummer im hohen Band bestimmen ------------------------
$nummer = be_free_number($pdo, (int)th_cfg('TH_LC_NUMBER_BASE', 900000));
if ($nummer === null) {
    th_skip('Bridge E2E', 'Keine freie Test-Startnummer im hohen Band gefunden.');
    th_finish();
    exit(TH_EXIT_SKIP);
}
th_metric('be_test_nummer', $nummer, 'nummer');

$GLOBALS['be_teardown_state'] = [
    'pdo'       => $pdo,
    'nummer'    => $nummer,
    'id1'       => 0,
    'id2'       => 0,
    'lcCookies' => $lcCookies,
    'lcBase'    => $lc,
];

// --- b) Teilnehmer 1 anlegen (bezahlt, mit Startnummer) -----------------------
$t1 = th_fixture_participant($pdo, ['startnummer' => $nummer, 'bezahlt' => 1, 'vorname' => 'BridgeT1']);
$id1 = (int)$t1['id'];
$GLOBALS['be_teardown_state']['id1'] = $id1;

// --- c) Bruecke ausloesen: Bindung und Live-Zeile pruefen ---------------------
$run1 = be_run_bridge($base, $cookies);
th_metric('be_run1_status', $run1['status'], 'HTTP');
th_check(
    'Bruecke: Lauf 1 liefert HTTP 200',
    $run1['ok'],
    'HTTP ' . $run1['status'] . ($run1['message'] !== '' ? ' - ' . $run1['message'] : ''),
    'kritisch',
    'live_app/includes/lc_bridge.php pruefen.'
);

$bindTid = th_db_scalar($pdo, 'SELECT teilnehmer_id FROM lc_bindung WHERE nummer = ?', [$nummer]);
$bindOk = $bindTid !== null && (int)$bindTid === $id1;
th_check(
    'Bruecke: lc_bindung enthaelt die Nummer fuer Teilnehmer 1',
    $bindOk,
    $bindTid === null ? 'keine Bindung fuer Nummer ' . $nummer : 'teilnehmer_id=' . (int)$bindTid,
    'kritisch',
    'live_app/includes/lc_bridge.php pruefen.'
);

$sw1 = lc_get_swimmer($lcCookies, $lc, $nummer);
$liveOk = $sw1 !== null;
th_check(
    'Bruecke: Live-Zeile (schwimmer) existiert in der Zeitnahme',
    $liveOk,
    $liveOk ? 'bahnanzahl=' . (int)($sw1['bahnanzahl'] ?? 0) : 'keine Live-Zeile gefunden',
    'hoch',
    'live_app/includes/lc_bridge.php pruefen.'
);

// --- d) K ADD-Aktionen an der Zeitnahme absetzen ------------------------------
$k = max(1, (int)th_cfg('TH_LC_BRIDGE_EVENTS', 3));
$addsOk = 0;
for ($i = 0; $i < $k; $i++) {
    $add = lc_click_add($lcCookies, $lc, $nummer, 1, 0);
    if ((int)$add['status'] === 200) {
        $addsOk++;
    }
}
th_metric('be_adds_submitted', $k, 'count');
th_metric('be_adds_ok', $addsOk, 'count');
th_check(
    'Bruecke: K ADD-Aktionen wurden an die Zeitnahme gesendet',
    $addsOk === $k,
    $addsOk . '/' . $k . ' ADD-Aktionen mit HTTP 200',
    'hoch',
    'LaneCounter-Testinstanz und Session pruefen.'
);

// --- e) Bruecke erneut ausloesen: Spiegelung pruefen --------------------------
$run2 = be_run_bridge($base, $cookies);
th_check(
    'Bruecke: Lauf 2 liefert HTTP 200',
    $run2['ok'],
    'HTTP ' . $run2['status'] . ($run2['message'] !== '' ? ' - ' . $run2['message'] : ''),
    'hoch',
    'live_app/includes/lc_bridge.php pruefen.'
);

$evCount = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM bahn_ereignisse WHERE teilnehmer_id = ?', [$id1]);
$evSum = (int)th_db_scalar($pdo, 'SELECT COALESCE(SUM(bahnen), 0) FROM bahn_ereignisse WHERE teilnehmer_id = ?', [$id1]);
th_metric('be_events_count', $evCount, 'count');
th_metric('be_events_bahnen_sum', $evSum, 'count');

$eventsOk = $evCount === $k;
th_check(
    'Bruecke: ADD-Ereignisse wurden nach bahn_ereignisse gespiegelt',
    $eventsOk,
    'COUNT=' . $evCount . ' (erwartet ' . $k . ')',
    'kritisch',
    'live_app/includes/lc_bridge.php pruefen.'
);

$sumOk = $evSum === $k;
th_check(
    'Bruecke: Summe der gespiegelten Bahnen stimmt',
    $sumOk,
    'SUM(bahnen)=' . $evSum . ' (erwartet ' . $k . ')',
    'hoch',
    'live_app/includes/lc_bridge.php pruefen.'
);

$evDistinct = (int)th_db_scalar($pdo, 'SELECT COUNT(DISTINCT quelle_action_id) FROM bahn_ereignisse WHERE teilnehmer_id = ?', [$id1]);
$uniqueOk = $evCount === $evDistinct;
th_check(
    'Bruecke: quelle_action_id ist eindeutig (keine Doppelaufnahme)',
    $uniqueOk,
    'COUNT=' . $evCount . ', COUNT(DISTINCT quelle_action_id)=' . $evDistinct,
    'kritisch',
    'live_app/includes/lc_bridge.php pruefen.'
);

$tsBad = (int)th_db_scalar(
    $pdo,
    "SELECT COUNT(*) FROM bahn_ereignisse WHERE teilnehmer_id = ? AND (zeitstempel IS NULL OR zeitstempel = '0000-00-00 00:00:00')",
    [$id1]
);
$tsOk = $tsBad === 0;
th_check(
    'Bruecke: gespiegelte Zeitstempel sind gesetzt',
    $tsOk,
    'leere/ungueltige Zeitstempel: ' . $tsBad,
    'hoch',
    'live_app/includes/lc_bridge.php pruefen.'
);

// --- f) Idempotenz: weiterer Lauf darf die Ereigniszahl nicht erhoehen --------
$run3 = be_run_bridge($base, $cookies);
$evCount2 = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM bahn_ereignisse WHERE teilnehmer_id = ?', [$id1]);
$idemOk = $evCount2 === $evCount;
th_metric('be_events_count_repeat', $evCount2, 'count');
th_check(
    'Bruecke: erneuter Lauf ist idempotent (keine Doppel-Ereignisse)',
    $idemOk,
    'COUNT vor=' . $evCount . ', nach=' . $evCount2 . ' (HTTP ' . $run3['status'] . ')',
    'kritisch',
    'live_app/includes/lc_bridge.php pruefen.'
);

// --- g) Wasserzeichen deckt alle gespiegelten Ereignisse ab -------------------
$maxMirrored = (int)th_db_scalar($pdo, 'SELECT COALESCE(MAX(quelle_action_id), 0) FROM bahn_ereignisse WHERE teilnehmer_id = ?', [$id1]);
$watermark = (int)th_db_scalar($pdo, 'SELECT letzte_action_id FROM lc_bindung WHERE nummer = ?', [$nummer]);
$wmOk = $maxMirrored > 0 && $watermark >= $maxMirrored;
th_metric('be_watermark', $watermark, 'action_id');
th_metric('be_max_mirrored_action', $maxMirrored, 'action_id');
th_check(
    'Bruecke: Wasserzeichen (letzte_action_id) deckt alle gespiegelten Ereignisse ab',
    $wmOk,
    'letzte_action_id=' . $watermark . ', MAX(quelle_action_id)=' . $maxMirrored,
    'hoch',
    'live_app/includes/lc_bridge.php pruefen.'
);

// --- h) Nicht-Vererbung: Nummer entziehen und an Teilnehmer 2 geben -----------
$pdo->prepare('UPDATE teilnehmer SET startnummer = NULL WHERE id = ?')->execute([$id1]);
$t2 = th_fixture_participant($pdo, ['startnummer' => $nummer, 'bezahlt' => 1, 'vorname' => 'BridgeT2']);
$id2 = (int)$t2['id'];
$GLOBALS['be_teardown_state']['id2'] = $id2;

$run4 = be_run_bridge($base, $cookies);
th_check(
    'Bruecke: Lauf 4 (Bindungswechsel) liefert HTTP 200',
    $run4['ok'],
    'HTTP ' . $run4['status'] . ($run4['message'] !== '' ? ' - ' . $run4['message'] : ''),
    'hoch',
    'live_app/includes/lc_bridge.php pruefen.'
);

$evId1After = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM bahn_ereignisse WHERE teilnehmer_id = ?', [$id1]);
$inherit1Ok = $evId1After === $evCount;
th_check(
    'Bruecke: Bahn-Ereignisse bleiben beim Vorgaenger (Teilnehmer 1)',
    $inherit1Ok,
    'COUNT Teilnehmer 1 nach Wechsel=' . $evId1After . ' (vorher ' . $evCount . ')',
    'kritisch',
    'live_app/includes/lc_bridge.php pruefen.'
);

$evId2After = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM bahn_ereignisse WHERE teilnehmer_id = ?', [$id2]);
$inherit2Ok = $evId2After === 0;
th_check(
    'Bruecke: neuer Inhaber erbt keine Bahnen (Teilnehmer 2)',
    $inherit2Ok,
    'COUNT Teilnehmer 2=' . $evId2After . ' (erwartet 0)',
    'kritisch',
    'live_app/includes/lc_bridge.php pruefen.'
);

// --- i) Teardown --------------------------------------------------------------
be_teardown();
th_note('Hinweis: LaneCounter-actions besitzen keine Loeschroute; die Test-Aktionen im hohen Nummernband verbleiben auf der Testinstanz.');

if (!$eventsOk || !$idemOk) {
    $score = 0;
} elseif (!$bindOk || !$liveOk || !$uniqueOk || !$wmOk || !$inherit1Ok || !$inherit2Ok || !$sumOk || !$tsOk) {
    $score = 2;
}
th_resilience($score, 'LaneCounter-Bruecke Ende-zu-Ende');

th_finish();
exit(th_exit_code());
