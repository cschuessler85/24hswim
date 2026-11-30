<?php
/**
 * @doc-file
 * @doc-id tests.security.sec8_datenschutz_dsgvo
 * @doc-kind test-suite
 * @doc-purpose Prueft Datensparsamkeit und DSGVO-relevante Zugriffsschranken: json_live.php darf Volllisten
 *             (toplists.*_full) nur mit ?full=1 ausliefern, Exporte nur mit Berechtigung, ohne Login keine
 *             Daten und sensible Antworten mit Cache-Control: no-store.
 * @doc-entry CLI: php tests/security/sec8_datenschutz_dsgvo.php
 * @doc-input TH_BASE_URL, Testkonto TH_USER_VIEWER/TH_PASS_VIEWER.
 * @doc-output JSON-Ergebnis (tests/_results/security_sec8_datenschutz_dsgvo.json) inkl. Findings.
 * @doc-side-effects Fuehrt nur lesende HTTP-Anfragen aus; keine Datenbankaenderungen.
 * @doc-note Ohne Viewer-Login werden die personenbezogenen Detailpruefungen uebersprungen, die anonymen
 *           Zugriffsschranken aber weiterhin geprueft.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('security/sec8_datenschutz_dsgvo', 'Datensparsamkeit und DSGVO-Zugriffsschranken');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Liest einen Antwort-Header case-insensitiv (http.php liefert lowercase-Schluessel).
 *
 * @doc-function tests.security.sec8.header
 * @doc-purpose Robustes Auslesen eines Header-Werts.
 * @param array<string,string> $headers Headerarray.
 * @param string $name Headername.
 * @return string Wert oder Leerstring.
 */
function sec8_header(array $headers, string $name): string
{
    $name = strtolower($name);
    foreach ($headers as $k => $v) {
        if (strtolower((string)$k) === $name) {
            return (string)$v;
        }
    }
    return '';
}

/**
 * Sammelt Pfade von gefuellten *-_full-Listen in einer JSON-Struktur.
 *
 * @doc-function tests.security.sec8.full_filled
 * @doc-purpose Erkennt nicht-leere Volllisten (Datensparsamkeitsverstoss).
 * @param array<string,mixed> $data Dekodierte JSON-Struktur.
 * @param string $prefix Pfadpraefix.
 * @return array<int,string> Pfade gefuellter *-_full-Schluessel.
 */
function sec8_full_filled(array $data, string $prefix = ''): array
{
    $hits = [];
    foreach ($data as $k => $v) {
        $path = $prefix === '' ? (string)$k : $prefix . '.' . (string)$k;
        if (is_string($k) && str_ends_with($k, '_full')) {
            $empty = is_array($v) ? $v === [] : ($v === null || $v === '');
            if (!$empty) {
                $hits[] = $path;
            }
        }
        if (is_array($v)) {
            $hits = array_merge($hits, sec8_full_filled($v, $path));
        }
    }
    return $hits;
}

/**
 * Erkennt den angemeldeten Zustand anhand der Admin-Seite.
 *
 * @doc-function tests.security.sec8.logged_in
 * @doc-purpose Unterscheidet Login-Formular von authentifizierter Ansicht.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @return bool true, wenn angemeldet.
 */
function sec8_logged_in(string $cookies, string $base): bool
{
    $r = th_http('GET', $base . '/admin.php', ['cookies' => $cookies, 'follow' => true]);
    if ($r['status'] === 0 || str_contains($r['body'], 'name="login_username"')) {
        return false;
    }
    return str_contains($r['body'], 'logout') || str_contains($r['body'], 'Abmelden');
}

// --- 1) Anonyme Zugriffsschranken (immer pruefbar) ---------------------------
$anonJar = th_session('sec8_anon');

$anonExport = th_http('GET', $base . '/export.php?action=export&source=participants', ['cookies' => $anonJar, 'follow' => false]);
th_check(
    'export.php ohne Login -> 403',
    (int)$anonExport['status'] === 403,
    'HTTP ' . $anonExport['status'],
    'hoch',
    'Personenexport ausschliesslich mit exports.participants zulassen.'
);
$anonExportBody = (string)$anonExport['body'];
th_check(
    'export.php ohne Login liefert keine Daten (kein CSV-Inhalt)',
    (int)$anonExport['status'] !== 0 && !str_contains($anonExportBody, 'vorname') && !str_contains($anonExportBody, 'nachname'),
    'HTTP ' . $anonExport['status'] . ', Body-Bytes=' . strlen($anonExportBody),
    'kritisch',
    'Bei fehlender Berechtigung fail-closed ohne jeglichen Datenexport antworten.'
);

$anonJson = th_http('GET', $base . '/dashboard/json_live.php?format=json', ['cookies' => $anonJar, 'follow' => false]);
th_check(
    'json_live.php ohne Login -> 403',
    (int)$anonJson['status'] === 403,
    'HTTP ' . $anonJson['status'],
    'hoch',
    'Live-Daten (inkl. Personenlisten) nur mit participants.read ausliefern.'
);

// --- 2) Viewer-Pruefungen: Volllisten, Export, no-store ----------------------
$viewer = th_login((string)th_cfg('TH_USER_VIEWER', 'viewer_tim'), (string)th_cfg('TH_PASS_VIEWER', ''), $base);
if ($viewer['ok'] && sec8_logged_in($viewer['cookies'], $base)) {
    $jar = $viewer['cookies'];

    $jl = th_http('GET', $base . '/dashboard/json_live.php?format=json', ['cookies' => $jar, 'follow' => true]);
    $data = json_decode((string)$jl['body'], true);
    if ((int)$jl['status'] === 200 && is_array($data)) {
        $filled = sec8_full_filled($data);
        th_check(
            'json_live.php ohne ?full=1 liefert keine gefuellten Volllisten',
            $filled === [],
            $filled === [] ? 'keine *_full-Daten' : 'gefuellt: ' . implode(', ', $filled),
            'hoch',
            'Datensparsamkeit: toplists.*_full nur bei berechtigtem ?full=1 ausliefern.'
        );
    } else {
        th_skip('json_live.php Volllisten', 'Keine gueltige JSON-Antwort (HTTP ' . $jl['status'] . ').');
    }

    $cache = strtolower(sec8_header($jl['headers'], 'cache-control'));
    th_check(
        'json_live.php?format=json sendet Cache-Control: no-store',
        (int)$jl['status'] === 200 && str_contains($cache, 'no-store'),
        'HTTP ' . $jl['status'] . ', Cache-Control="' . ($cache !== '' ? $cache : '-') . '"',
        'mittel',
        'Live-Daten ohne no-store koennen in Shared-Caches verweilen.'
    );

    $vExp = th_http('GET', $base . '/export.php?action=export&source=participants', ['cookies' => $jar, 'follow' => false]);
    th_check(
        'viewer (ohne exports.participants) darf nicht exportieren (403)',
        (int)$vExp['status'] === 403,
        'HTTP ' . $vExp['status'],
        'hoch',
        'Exportrecht (exports.participants) nicht an viewer vergeben.'
    );
} else {
    th_skip('Viewer-Datensparsamkeitspruefungen', 'Viewer-Login nicht moeglich (TH_USER_VIEWER/TH_PASS_VIEWER pruefen).');
}

// --- 3) Einwilligungsformulierung (Dokumentation) ----------------------------
$idx = th_http('GET', $base . '/index.php', ['follow' => true]);
th_note('Einwilligungstexte (index.php, HTTP ' . $idx['status'] . ') muessen freiwillig formuliert sein und duerfen '
    . 'bei Ablehnung keine Nachteile suggerieren (DSGVO Art. 7: freiwillige, informierte Einwilligung).');

th_resilience(4, 'Datenschutz/DSGVO');
th_finish();
exit(th_exit_code());
