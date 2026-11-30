<?php
/**
 * @doc-file
 * @doc-id tests.functional.07_kiosk_json_live
 * @doc-kind test-suite
 * @doc-purpose Funktionale Pruefung des Live-JSON-Endpunkts und der Kiosk-Ansicht: gueltiges JSON,
 *             Datensparsamkeit (toplists.*_full nur mit ?full=1), Kiosk-HTTP-200 und stabile Polls.
 * @doc-entry CLI: php tests/functional/07_kiosk_json_live.php
 * @doc-input TH_BASE_URL, Testkonto mit participants.read_full (TH_USER_ORGA/TH_PASS_ORGA).
 * @doc-output PM3-Ergebnis (tests/_results/...json) inkl. Findings und Latenzmetriken.
 * @doc-side-effects Ausschliesslich lesende HTTP-Aufrufe.
 * @doc-note SEC-11: Die Pruefung der Datensparsamkeit stellt sicher, dass vollstaendige Personenlisten
 *           (toplists.*_full) ohne full=1 nicht ausgeliefert werden.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('functional/07_kiosk_json_live', 'Live-JSON, Datensparsamkeit und Kiosk');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$user = (string)th_cfg('TH_USER_ORGA', '');
$pass = (string)th_cfg('TH_PASS_ORGA', '');
if ($user === '' || $pass === '') {
    th_skip('JSON-Live: Testkonto', 'TH_USER_ORGA/TH_PASS_ORGA nicht konfiguriert.');
    th_resilience(3, 'Kiosk (uebersprungen)');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$login = th_login($user, $pass, $base);
th_check(
    'JSON-Live: Login als orga',
    $login['ok'],
    'HTTP ' . $login['status'],
    'hoch',
    'Login und Rechte participants.read/participants.read_full pruefen.'
);

$score = 1;
if ($login['ok']) {
    $cookies = $login['cookies'];
    $jsonUrl = $base . '/dashboard/json_live.php?format=json';

    $r = th_http('GET', $jsonUrl, ['cookies' => $cookies, 'follow' => true, 'timeout' => 20]);
    $data = json_decode($r['body'], true);
    $validJson = $r['status'] === 200 && is_array($data) && json_last_error() === JSON_ERROR_NONE;
    th_check(
        'JSON-Live: format=json liefert HTTP 200 und gueltiges JSON',
        $validJson,
        'HTTP ' . $r['status'] . ' json_error=' . json_last_error(),
        'hoch',
        'JSON-Endpunkt pruefen.'
    );

    if ($validJson) {
        $toplists = (isset($data['toplists']) && is_array($data['toplists'])) ? $data['toplists'] : [];

        $fullKeys = array_values(array_filter(
            array_map('strval', array_keys($toplists)),
            static fn (string $k): bool => str_ends_with($k, '_full')
        ));
        th_check(
            'JSON-Live: ohne full=1 werden keine toplists.*_full geliefert',
            $fullKeys === [],
            'full-Schluessel=' . ($fullKeys === [] ? '(keine)' : implode(',', $fullKeys)),
            'hoch',
            'Datensparsamkeit in json_live.php sicherstellen.'
        );

        if ($toplists !== []) {
            $rf = th_http('GET', $base . '/dashboard/json_live.php?format=json&full=1', ['cookies' => $cookies, 'follow' => true]);
            $dfull = json_decode($rf['body'], true);
            $fullKeysFull = [];
            if (is_array($dfull) && isset($dfull['toplists']) && is_array($dfull['toplists'])) {
                $fullKeysFull = array_values(array_filter(
                    array_map('strval', array_keys($dfull['toplists'])),
                    static fn (string $k): bool => str_ends_with($k, '_full')
                ));
            }
            th_check(
                'JSON-Live: mit full=1 werden toplists.*_full geliefert',
                $fullKeysFull !== [],
                'full-Schluessel=' . ($fullKeysFull === [] ? '(keine)' : implode(',', $fullKeysFull)),
                'mittel',
                'full=1 liefert Volllisten.'
            );
        } else {
            th_skip('JSON-Live: full=1', 'Endpunkt liefert keine toplists.');
        }
    }

    // Kiosk-Ansicht ----------------------------------------------------------
    $live = th_http('GET', $base . '/dashboard/event_live.php', ['cookies' => $cookies, 'follow' => true]);
    $liveRoute = '/dashboard/event_live.php';
    if ($live['status'] === 404) {
        $live = th_http('GET', $base . '/dashboard/eventlifkiosk.php', ['cookies' => $cookies, 'follow' => true]);
        $liveRoute = '/dashboard/eventlifkiosk.php';
    }
    th_check(
        'Kiosk: Live-Ansicht liefert HTTP 200 fuer angemeldeten Nutzer',
        $live['status'] === 200,
        $liveRoute . ' HTTP ' . $live['status'],
        'mittel',
        'Kiosk-Route bereitstellen.'
    );

    // Wiederholte Polls ------------------------------------------------------
    $times = [];
    $statuses = [];
    for ($i = 0; $i < 5; $i++) {
        $p = th_http('GET', $jsonUrl, ['cookies' => $cookies, 'follow' => true, 'timeout' => 20]);
        $times[] = $p['time_ms'];
        $statuses[] = $p['status'];
    }
    $pct = th_percentiles($times);
    th_metric('json_live_poll_count', 5, 'Aufrufe');
    th_metric('json_live_poll_p50_ms', $pct['p50'], 'ms');
    th_metric('json_live_poll_p95_ms', $pct['p95'], 'ms');
    $okPolls = count(array_filter($statuses, static fn (int $s): bool => $s === 200));
    th_check(
        'JSON-Live: 5 Polls liefern stabil HTTP 200',
        $okPolls === 5,
        'Status=' . implode(',', $statuses) . ' p50=' . $pct['p50'] . 'ms p95=' . $pct['p95'] . 'ms',
        'mittel',
        'Endpunkt-Stabilitaet pruefen.'
    );

    $score = ($validJson && $live['status'] === 200) ? 3 : 2;
}

th_resilience($score, 'Kiosk/JSON-Live');
th_finish();
exit(th_exit_code());
