<?php
/**
 * @doc-file
 * @doc-id tests.functional.08_timeframes
 * @doc-kind test-suite
 * @doc-purpose Funktionale Pruefung der Zeitfensterverwaltung: Anlegen (action=save), Umschalten
 *             (action=toggle), Loeschen (action=delete) ueber POST mit CSRF sowie Rollen-Schutz fuer
 *             viewer (Deny by Default auf timeframes.manage).
 * @doc-entry CLI: php tests/functional/08_timeframes.php
 * @doc-input TH_BASE_URL, Testkonto mit timeframes.manage (TH_USER_ORGA/TH_PASS_ORGA) und ein
 *            eingeschraenktes Testkonto (TH_USER_VIEWER/TH_PASS_VIEWER) fuer den Negativtest.
 * @doc-output PM3-Ergebnis (tests/_results/...json) inkl. Findings.
 * @doc-side-effects Legt ein Test-Zeitfenster an, schaltet es um und loescht es wieder.
 * @doc-note Der JSON-Endpunkt prueft ausschliesslich per GET; die Schreibaktionen laufen bewusst ohne
 *           format=json, da timeframes.php den JSON-Zweig vor der POST-Verarbeitung beendet.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('functional/08_timeframes', 'Zeitfenster: Anlegen, Umschalten, Loeschen und Rollen-Schutz');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Liest die Zeitfensterliste ueber den JSON-Endpunkt des Controllers.
 *
 * @doc-function tests.functional.08.th_tf_list
 * @doc-purpose Verifiziert Zeitfenster-Aenderungen unabhaengig von der HTML-Ausgabe.
 * @doc-param string $base Basis-URL.
 * @doc-param string $cookies Cookie-Jar der Session.
 * @doc-param bool $includeInactive true liefert auch inaktive Zeitfenster (active=0).
 * @doc-return array<int,array<string,mixed>> Zeitfenster-Zeilen oder leeres Array.
 *
 * @param string $base Basis-URL.
 * @param string $cookies Cookie-Jar der Session.
 * @param bool $includeInactive true liefert auch inaktive Zeitfenster.
 * @return array<int,array<string,mixed>>
 */
function th_tf_list(string $base, string $cookies, bool $includeInactive = true): array
{
    $url = $base . '/timeframes.php?format=json' . ($includeInactive ? '&active=0' : '');
    $r = th_http('GET', $url, ['cookies' => $cookies, 'follow' => true]);
    $data = json_decode($r['body'], true);
    if (!is_array($data) || !isset($data['timeframes']) || !is_array($data['timeframes'])) {
        return [];
    }
    return $data['timeframes'];
}

/**
 * Sucht ein Zeitfenster anhand seines Namens.
 *
 * @doc-function tests.functional.08.th_tf_find
 * @doc-purpose Findet die Test-Zeile in der JSON-Liste unabhaengig von der ID.
 * @param array<int,array<string,mixed>> $rows Zeitfenster-Zeilen.
 * @param string $name Name des gesuchten Zeitfensters.
 * @return array<string,mixed>|null Zeile oder null.
 */
function th_tf_find(array $rows, string $name): ?array
{
    foreach ($rows as $row) {
        if (is_array($row) && (string)($row['name'] ?? '') === $name) {
            return $row;
        }
    }
    return null;
}

$user = (string)th_cfg('TH_USER_ORGA', '');
$pass = (string)th_cfg('TH_PASS_ORGA', '');
if ($user === '' || $pass === '') {
    th_skip('Zeitfenster: Testkonto', 'TH_USER_ORGA/TH_PASS_ORGA nicht konfiguriert.');
    th_resilience(3, 'Zeitfenster (uebersprungen)');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$login = th_login($user, $pass, $base);
th_check(
    'Zeitfenster: Login als orga (timeframes.manage)',
    $login['ok'],
    'HTTP ' . $login['status'],
    'kritisch',
    'Login und Recht timeframes.manage pruefen.'
);

$score = 1;
if ($login['ok']) {
    $cookies = $login['cookies'];

    // 1) JSON-Endpunkt (nur lesend) -----------------------------------------
    $before = th_tf_list($base, $cookies, true);
    $listRead = th_http('GET', $base . '/timeframes.php?format=json', ['cookies' => $cookies, 'follow' => true]);
    $listData = json_decode($listRead['body'], true);
    th_check(
        'Zeitfenster: format=json liefert gueltige Liste',
        $listRead['status'] === 200 && is_array($listData) && isset($listData['timeframes']),
        'HTTP ' . $listRead['status'] . ' vorhanden=' . count($before),
        'mittel',
        'JSON-Zweig des Zeitfenster-Controllers pruefen.'
    );

    // 2) Schreibaktionen (POST + CSRF) --------------------------------------
    $csrf = th_fetch_csrf($base . '/timeframes.php', $cookies);
    if ($csrf === null) {
        th_skip('Zeitfenster: Schreibaktionen', 'Kein CSRF-Token auf timeframes.php gefunden.');
    } else {
        $name = 'TH-Testfenster-' . bin2hex(random_bytes(3));
        $start = '2031-06-01';
        $save = th_http('POST', $base . '/timeframes.php', [
            'cookies' => $cookies,
            'post'    => [
                'csrf_token' => $csrf,
                'action'     => 'save',
                'id'         => '0',
                'name'       => $name,
                'start_date' => $start,
                'start_time' => '12:00',
                'end_date'   => $start,
                'end_time'   => '13:00',
                'sort_order' => '7',
                'active'     => '1',
            ],
            'follow' => true,
        ]);
        $saved = th_tf_find(th_tf_list($base, $cookies, true), $name);
        $saveOk = $save['status'] === 200 && $saved !== null;
        th_check(
            'Zeitfenster: action=save legt ein neues Fenster an',
            $saveOk,
            'HTTP ' . $save['status'] . ' gefunden=' . ($saved !== null ? 'ja' : 'nein'),
            'hoch',
            'POST-Verarbeitung und CSRF-Pruefung in timeframes.php pruefen.'
        );

        if ($saved !== null) {
            $id = (int)($saved['id'] ?? 0);
            $wasActive = (int)($saved['active'] ?? 0) === 1;

            // Toggle: aktiver Datensatz wird deaktiviert.
            $toggle = th_http('POST', $base . '/timeframes.php', [
                'cookies' => $cookies,
                'post'    => ['csrf_token' => $csrf, 'action' => 'toggle', 'id' => (string)$id],
                'follow'  => true,
            ]);
            $toggled = th_tf_find(th_tf_list($base, $cookies, true), $name);
            $toggleOk = $toggle['status'] === 200
                && $toggled !== null
                && (int)($toggled['active'] ?? -1) === 0
                && $wasActive;
            th_check(
                'Zeitfenster: action=toggle deaktiviert das Fenster',
                $toggleOk,
                'HTTP ' . $toggle['status'] . ' vorher=' . ($wasActive ? 'aktiv' : 'inaktiv')
                    . ' nachher=' . (($toggled !== null) ? (int)($toggled['active'] ?? -1) : 'n/a'),
                'mittel',
                'Toggle-Logik (active CASE WHEN) pruefen.'
            );

            // Delete: Datensatz wird entfernt.
            $del = th_http('POST', $base . '/timeframes.php', [
                'cookies' => $cookies,
                'post'    => ['csrf_token' => $csrf, 'action' => 'delete', 'id' => (string)$id],
                'follow'  => true,
            ]);
            $remaining = th_tf_find(th_tf_list($base, $cookies, true), $name);
            $deleteOk = $del['status'] === 200 && $remaining === null;
            th_check(
                'Zeitfenster: action=delete entfernt das Fenster',
                $deleteOk,
                'HTTP ' . $del['status'] . ' entfernt=' . ($remaining === null ? 'ja' : 'nein'),
                'hoch',
                'Loeschzweig von timeframes.php pruefen.'
            );
        }
    }

    // 3) Rollen-Negativtest: viewer darf Zeitfenster nicht verwalten --------
    $vuser = (string)th_cfg('TH_USER_VIEWER', '');
    $vpass = (string)th_cfg('TH_PASS_VIEWER', '');
    if ($vuser === '' || $vpass === '') {
        th_skip('Zeitfenster: Rollen-Negativtest', 'TH_USER_VIEWER/TH_PASS_VIEWER nicht konfiguriert.');
    } else {
        $vlogin = th_login($vuser, $vpass, $base);
        if (!$vlogin['ok']) {
            th_skip('Zeitfenster: Rollen-Negativtest', 'viewer-Login fehlgeschlagen (HTTP ' . $vlogin['status'] . ').');
        } else {
            $vc = $vlogin['cookies'];
            $vread = th_http('GET', $base . '/timeframes.php?format=json', ['cookies' => $vc, 'follow' => true]);
            $vwrite = th_http('POST', $base . '/timeframes.php', [
                'cookies' => $vc,
                'post'    => [
                    'csrf_token' => 'ungueltig',
                    'action'     => 'save',
                    'name'       => 'viewer-darf-nicht',
                    'start_date' => '2031-06-01',
                    'start_time' => '12:00',
                    'end_date'   => '2031-06-01',
                    'end_time'   => '13:00',
                ],
                'follow' => true,
            ]);
            $blocked = $vread['status'] === 403 && $vwrite['status'] === 403;
            th_check(
                'Zeitfenster: viewer wird von Lesen und Schreiben ausgeschlossen',
                $blocked,
                'GET HTTP ' . $vread['status'] . ' POST HTTP ' . $vwrite['status'],
                'hoch',
                'auth_can(timeframes.manage) erzwingen (Deny by Default).'
            );
        }
    }

    $score = 3;
}

th_resilience($score, 'Zeitfenster-Verwaltung');
th_finish();
exit(th_exit_code());
