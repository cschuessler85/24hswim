<?php
/**
 * @doc-file
 * @doc-id tests.security.sec6_session
 * @doc-kind test-suite
 * @doc-purpose Prueft die Session-Haertung: Session-Cookie mit HttpOnly und SameSite (sowie Secure bei HTTPS),
 *             die Session-ID-Regeneration nach erfolgreichem Login und die Ungueltigkeit der alten Session nach Logout.
 * @doc-entry CLI: php tests/security/sec6_session.php
 * @doc-input TH_BASE_URL, Admin-Testkonto (TH_USER_ADMIN/TH_PASS_ADMIN).
 * @doc-output JSON-Ergebnis (tests/_results/security_sec6_session.json) inkl. Findings.
 * @doc-side-effects Fuehrt Login und Logout auf einer Wegwerf-Session aus.
 * @doc-note Cookie-Attribute werden direkt aus dem Set-Cookie-Header der Login-Antwort gelesen. Das Secure-Flag
 *           ist nur ueber HTTPS pruefbar und wird ueber HTTP lediglich dokumentiert.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('security/sec6_session', 'Session-Haertung: Cookie-Attribute, Session-ID-Rotation und Logout');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Liest Name, Wert und Rohwert des Session-Cookies aus den Antwort-Headern.
 *
 * @doc-function tests.security.sec6.session_cookie
 * @doc-purpose Extrahiert das Session-Cookie (http.php liefert lowercase-Header-Schluessel).
 * @param array<string,string> $headers Antwort-Header.
 * @return array{raw:string,name:string,value:string} Rohwert, Name und Wert des Cookies.
 */
function sec6_session_cookie(array $headers): array
{
    $raw = '';
    foreach ($headers as $k => $v) {
        if (strtolower((string)$k) === 'set-cookie' && stripos((string)$v, 'sess') !== false) {
            $raw = trim((string)$v);
            break;
        }
    }
    $name = 'PHPSESSID';
    $value = '';
    if ($raw !== '' && preg_match('/^([^=;]+)=([^;]*)/', $raw, $m) === 1) {
        $name = trim($m[1]);
        $value = trim($m[2]);
    }
    return ['raw' => $raw, 'name' => $name, 'value' => $value];
}

$scheme = strtolower((string)parse_url($base, PHP_URL_SCHEME));
$jar = th_session('sec6_login');

// --- 1) Ausgangs-Cookie vom Login-Formular -----------------------------------
$r0 = th_http('GET', $base . '/admin.php', ['cookies' => $jar, 'follow' => false]);
$c0 = sec6_session_cookie($r0['headers']);

$csrf = (string)(th_fetch_csrf($base . '/admin.php', $jar) ?? '');

// --- 2) Login: Antwort liefert einen neuen Session-Cookie --------------------
$r1 = th_http('POST', $base . '/admin.php', [
    'cookies' => $jar,
    'post'    => [
        'login_username' => (string)th_cfg('TH_USER_ADMIN', 'admin_root'),
        'login_password' => (string)th_cfg('TH_PASS_ADMIN', ''),
        'csrf_token'     => $csrf,
    ],
    'follow'  => false,
]);

$status = (int)$r1['status'];
$loginOk = in_array($status, [301, 302, 303, 307, 308], true)
    || ($status === 200 && !str_contains($r1['body'], 'falsch') && !str_contains($r1['body'], 'fehlgeschlagen'));

if (!$loginOk) {
    th_skip('Session-Haertung', 'Admin-Login nicht moeglich (TH_USER_ADMIN/TH_PASS_ADMIN pruefen).');
    th_resilience(0, 'Session - kein Ziel-Login');
    th_finish();
    exit(th_exit_code());
}

$c1 = sec6_session_cookie($r1['headers']);
$cookie = $c1['raw'] !== '' ? $c1 : $c0;

// --- 3) Cookie-Attribute ------------------------------------------------------
if ($cookie['raw'] === '') {
    th_skip('Session-Cookie-Attribute', 'Kein Set-Cookie-Header in der Antwort gefunden.');
} else {
    th_check(
        'Session-Cookie mit HttpOnly',
        preg_match('/;\s*httponly\b/i', $cookie['raw']) === 1,
        'Set-Cookie=' . $cookie['raw'],
        'hoch',
        'session.cookie_httponly=1 auf PHP-/Webserver-Ebene setzen.'
    );

    th_check(
        'Session-Cookie mit SameSite (Strict/Lax)',
        preg_match('/;\s*samesite=(strict|lax)\b/i', $cookie['raw']) === 1,
        'Set-Cookie=' . $cookie['raw'],
        'hoch',
        'session.cookie_samesite=Strict setzen.'
    );

    if ($scheme === 'https') {
        th_check(
            'Session-Cookie mit Secure (HTTPS)',
            preg_match('/;\s*secure\b/i', $cookie['raw']) === 1,
            'Set-Cookie=' . $cookie['raw'],
            'hoch',
            'session.cookie_secure=1 bei HTTPS setzen.'
        );
    } else {
        th_skip('Session-Cookie mit Secure', 'Ziel laeuft ueber http; Secure ist nur unter https pruefbar.');
        th_note('Secure-Flag nicht pruefbar (http-Ziel): ' . $base);
    }
}

// --- 4) Session-ID-Rotation nach Login ---------------------------------------
if ($c0['value'] !== '' && $c1['value'] !== '') {
    th_check(
        'Session-ID wird nach Login regeneriert',
        $c0['value'] !== $c1['value'],
        'vorher=' . substr($c0['value'], 0, 6) . '..., nachher=' . substr($c1['value'], 0, 6) . '...',
        'hoch',
        'session_regenerate_id(true) nach Login erzwingen (Schutz vor Session-Fixation).'
    );
} else {
    th_skip('Session-ID-Rotation', 'Session-Cookie vor/nach Login nicht eindeutig erfassbar.');
}

// --- 5) Logout: alte Session wird ungueltig ----------------------------------
$csrfLogout = (string)(th_fetch_csrf($base . '/admin.php', $jar) ?? $csrf);
th_http('POST', $base . '/admin.php', [
    'cookies' => $jar,
    'post'    => ['action' => 'logout', 'csrf_token' => $csrfLogout],
    'follow'  => false,
]);

$rAfter = th_http('GET', $base . '/admin.php', ['cookies' => $jar, 'follow' => true]);
th_check(
    'Nach Logout zeigt admin.php wieder das Login-Formular',
    str_contains((string)$rAfter['body'], 'name="login_username"'),
    'HTTP ' . $rAfter['status'],
    'hoch',
    'auth_clear_session() und Cookie-Loeschung im Logout-Pfad sicherstellen.'
);

if ($c1['value'] !== '') {
    $rOld = th_http('GET', $base . '/admin.php', ['headers' => ['Cookie' => $c1['name'] . '=' . $c1['value']], 'follow' => false]);
    $oldInvalid = str_contains((string)$rOld['body'], 'name="login_username"') || (int)$rOld['status'] === 302;
    th_check(
        'Alte Session-ID ist nach Logout ungueltig',
        $oldInvalid,
        'HTTP ' . $rOld['status'],
        'hoch',
        'session_destroy() beim Logout erzwingen, damit alte Session-IDs nicht weiter gelten.'
    );
} else {
    th_skip('Alte Session-ID ungueltig', 'Keine Session-ID nach Login erfassbar.');
}

th_resilience(4, 'Session-Haertung');
th_finish();
exit(th_exit_code());
