<?php
/**
 * @doc-file
 * @doc-id tests.lib.http
 * @doc-kind test-library
 * @doc-purpose HTTP-Client der Testsuite auf Basis von cURL, der Einzelanfragen und parallele Anfragen
 *             (curl_multi) mit Zeitmessung, Cookie-Session und optionalem Timeout bereitstellt.
 * @doc-entry Wird von lib/harness.php eingebunden.
 * @doc-input HTTP-Methode, URL und Optionen (Formular-/JSON-Body, Header, Cookies, Timeout, Redirect).
 * @doc-output Ergebnisarray je Anfrage: Status, Header, Body, Dauer, Fehler und End-URL.
 * @doc-side-effects Fuehrt Netzwerkanfragen aus; keine Datenbankaenderungen.
 * @doc-note Bewusst schlank und ohne Framework. Zeitmessung in Millisekunden fuer p50/p95/p99-Auswertung.
 */
declare(strict_types=1);

/** @var array<int,array<string,string>> $GLOBALS['th_curl_headers'] Sammelt Antwort-Header je Handle. */
$GLOBALS['th_curl_headers'] = $GLOBALS['th_curl_headers'] ?? [];

/**
 * Fuehrt eine einzelne HTTP-Anfrage aus.
 *
 * @doc-function tests.lib.http.th_http
 * @doc-purpose Sendet eine HTTP-Anfrage und liefert Status, Header, Body, Dauer und Fehler zurueck.
 * @param string $method HTTP-Methode (GET, POST, HEAD, PUT, DELETE, OPTIONS).
 * @param string $url Ziel-URL.
 * @param array<string,mixed> $opt Optionen: post(array), json(array|string), raw(string), headers(array),
 *        cookies(string Pfad), timeout(int s), follow(bool), auth(array), ua(string), insecure(bool),
 *        ca_bundle(string Pfad zu CA-Bundle, ueberschreibt TH_CA_BUNDLE).
 * @return array{status:int,headers:array<string,string>,body:string,time_ms:float,error:string,final_url:string}
 */
function th_http(string $method, string $url, array $opt = []): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'headers' => [], 'body' => '', 'time_ms' => 0.0, 'error' => 'cURL nicht verfuegbar', 'final_url' => $url];
    }

    $ch = th_curl_prepare($method, $url, $opt);
    $t0 = microtime(true);
    $body = curl_exec($ch);
    $timeMs = (microtime(true) - $t0) * 1000.0;

    $result = th_collect_curl_result($ch, is_string($body) ? $body : '', $timeMs, $url);
    $key = spl_object_id($ch);
    curl_close($ch);
    unset($GLOBALS['th_curl_headers'][$key]);

    return $result;
}

/**
 * Fuehrt mehrere HTTP-Anfragen parallel aus (curl_multi) mit begrenzter Nebenlaeufigkeit.
 *
 * @doc-function tests.lib.http.th_http_multi
 * @doc-purpose Last-/Stressbaustein: schickt eine Liste von Anfragen parallel und misst jede einzeln.
 * @param array<int,array{method:string,url:string,opt?:array<string,mixed>}> $requests Anfragen.
 * @param int $concurrency Maximale gleichzeitige Verbindungen (>=1).
 * @return array<int,array{status:int,headers:array<string,string>,body:string,time_ms:float,error:string,final_url:string}>
 * @doc-note Die Nebenlaeufigkeit wird bewusst begrenzt, damit der Zielhost erreichbar bleibt.
 */
function th_http_multi(array $requests, int $concurrency = 5): array
{
    if (!function_exists('curl_multi_init')) {
        return [];
    }
    $concurrency = max(1, $concurrency);
    $queue = array_values($requests);
    $total = count($queue);
    $next = 0;
    $results = [];
    $active = [];

    $mh = curl_multi_init();

    $fill = static function () use (&$active, &$queue, &$next, $total, $concurrency, $mh): void {
        while (count($active) < $concurrency && $next < $total) {
            $req = $queue[$next];
            $ch = th_curl_prepare((string)($req['method'] ?? 'GET'), (string)$req['url'], (array)($req['opt'] ?? []));
            curl_multi_add_handle($mh, $ch);
            $active[spl_object_id($ch)] = ['ch' => $ch, 'idx' => $next, 't0' => microtime(true), 'url' => (string)$req['url']];
            $next++;
        }
    };

    $fill();
    do {
        do {
            $status = curl_multi_exec($mh, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);

        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $key = spl_object_id($ch);
            $meta = $active[$key] ?? null;
            $timeMs = $meta ? (microtime(true) - $meta['t0']) * 1000.0 : 0.0;
            $content = (string)curl_multi_getcontent($ch);
            $results[$meta['idx'] ?? 0] = th_collect_curl_result($ch, $content, $timeMs, $meta['url'] ?? '');
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            unset($active[$key], $GLOBALS['th_curl_headers'][$key]);
        }

        if ($running > 0) {
            curl_multi_select($mh, 0.5);
        }
        $fill();
    } while ($running > 0 || $next < $total);

    curl_multi_close($mh);
    ksort($results);
    return array_values($results);
}

/**
 * Baut das Ergebnisarray einer Anfrage zusammen.
 *
 * @doc-function tests.lib.http.th_collect_curl_result
 * @doc-purpose Vereinheitlicht Status/Header/Body/Fehler/Dauer je Anfrage.
 * @param \CurlHandle $ch Handle.
 * @param string $body Antwortbody.
 * @param float $timeMs Dauer in Millisekunden.
 * @param string $fallbackUrl Fallback-URL.
 * @return array{status:int,headers:array<string,string>,body:string,time_ms:float,error:string,final_url:string}
 */
function th_collect_curl_result($ch, string $body, float $timeMs, string $fallbackUrl): array
{
    $errno = curl_errno($ch);
    return [
        'status'    => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
        'headers'   => $GLOBALS['th_curl_headers'][spl_object_id($ch)] ?? [],
        'body'      => $body,
        'time_ms'   => round($timeMs, 3),
        'error'     => $errno !== 0 ? (curl_error($ch) ?: ('curl error ' . $errno)) : '',
        'final_url' => (string)(curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $fallbackUrl),
    ];
}

/**
 * Bereitet einen cURL-Handle inklusive Optionen und Header-Sammler vor.
 *
 * @doc-function tests.lib.http.th_curl_prepare
 * @doc-purpose Zentrale cURL-Konfiguration fuer Einzel- und Parallelanfragen.
 * @param string $method HTTP-Methode.
 * @param string $url Ziel-URL.
 * @param array<string,mixed> $opt Optionen (siehe th_http).
 * @return \CurlHandle Konfigurierter Handle.
 */
function th_curl_prepare(string $method, string $url, array $opt = [])
{
    $method = strtoupper((string)($opt['method'] ?? $method));
    $ch = curl_init();

    $headers = [];
    foreach ((array)($opt['headers'] ?? []) as $k => $v) {
        $headers[] = $k . ': ' . $v;
    }
    $ua = (string)($opt['ua'] ?? 'CheckDeckTestSuite/1.0');

    $body = null;
    if (isset($opt['json'])) {
        $body = is_string($opt['json']) ? $opt['json'] : (string)json_encode($opt['json'], JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
    } elseif (isset($opt['raw'])) {
        $body = (string)$opt['raw'];
    } elseif (isset($opt['post'])) {
        $body = is_array($opt['post']) ? http_build_query($opt['post']) : (string)$opt['post'];
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }

    $insecure = (bool)($opt['insecure'] ?? (th_cfg('TH_INSECURE', '0') === '1'));

    $opts = [
        CURLOPT_URL            => $url,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => false,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_TIMEOUT        => (int)($opt['timeout'] ?? (int)th_cfg('TH_HTTP_TIMEOUT', 15)),
        CURLOPT_CONNECTTIMEOUT => (int)($opt['connect_timeout'] ?? 8),
        CURLOPT_FOLLOWLOCATION => (bool)($opt['follow'] ?? false),
        CURLOPT_MAXREDIRS      => (int)($opt['max_redirects'] ?? 5),
        CURLOPT_SSL_VERIFYPEER => !$insecure,
        CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
        CURLOPT_HTTPHEADER     => $headers,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    if (!$insecure) {
        // Lokales CA-Bundle (z.B. TLS-Interception durch Virenscanner) explizit vorgeben;
        // curl.cainfo/CURL_CA_BUNDLE werden in dieser Umgebung nicht zuverlaessig ausgewertet.
        $caBundle = (string)($opt['ca_bundle'] ?? th_cfg('TH_CA_BUNDLE', ''));
        if ($caBundle !== '' && is_file($caBundle)) {
            $opts[CURLOPT_CAINFO] = $caBundle;
        }
    }
    if (!empty($opt['auth'])) {
        $opts[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
        $opts[CURLOPT_USERPWD] = (string)$opt['auth'][0] . ':' . (string)$opt['auth'][1];
    }
    $cookies = (string)($opt['cookies'] ?? $opt['session'] ?? '');
    if ($cookies !== '') {
        $opts[CURLOPT_COOKIEJAR] = $cookies;
        $opts[CURLOPT_COOKIEFILE] = $cookies;
    }
    curl_setopt_array($ch, $opts);

    // Antwort-Header je Handle mitschneiden (letzter Block gewinnt, Reset bei Statuszeile).
    $GLOBALS['th_curl_headers'][spl_object_id($ch)] = [];
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line): int {
        $key = spl_object_id($ch);
        $trim = trim($line);
        if ($trim === '') {
            return strlen($line);
        }
        if (stripos($trim, 'HTTP/') === 0) {
            $GLOBALS['th_curl_headers'][$key] = []; // Neuer Redirect-/Response-Block
            return strlen($line);
        }
        if (str_contains($trim, ':')) {
            [$k, $v] = explode(':', $trim, 2);
            $GLOBALS['th_curl_headers'][$key][strtolower(trim($k))] = trim($v);
        }
        return strlen($line);
    });

    return $ch;
}

/**
 * Erstellt eine Cookie-Session (Cookie-Jar) fuer Folgeanfragen.
 *
 * @doc-function tests.lib.http.th_session
 * @doc-purpose Legt eine temporaere Cookie-Datei fuer eine logische Test-Session an.
 * @param string $label Kurzname (Dateiname).
 * @return string Pfad zur Cookie-Datei.
 */
function th_session(string $label = 'default'): string
{
    $dir = TH_TESTS_ROOT . '/_results/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $path = $dir . '/' . th_slug($label) . '_' . bin2hex(random_bytes(4)) . '.cookies';
    @touch($path);
    return $path;
}

/**
 * Liest ein CSRF-Token aus dem HTML-Feld csrf_token einer Seite.
 *
 * @doc-function tests.lib.http.th_fetch_csrf
 * @doc-purpose Holt ein CSRF-Token aus einer HTML-Seite (hidden input) fuer authentifizierte POSTs.
 * @param string $url Seiten-URL.
 * @param string $cookies Cookie-Jar (Session).
 * @return string|null Token oder null.
 */
function th_fetch_csrf(string $url, string $cookies = ''): ?string
{
    $r = th_http('GET', $url, ['cookies' => $cookies, 'follow' => true]);
    if ($r['status'] === 0 || $r['body'] === '') {
        return null;
    }
    if (preg_match('/name=["\']csrf_token["\'][^>]*value=["\']([^"\']+)["\']/i', $r['body'], $m) === 1) {
        return $m[1];
    }
    if (preg_match('/value=["\']([^"\']+)["\'][^>]*name=["\']csrf_token["\']/i', $r['body'], $m) === 1) {
        return $m[1];
    }
    return null;
}

/**
 * Meldet einen Testbenutzer per Login-Formular an und gibt die Session zurueck.
 *
 * @doc-function tests.lib.http.th_login
 * @doc-purpose Fuehrt den Login gegen Check Deck (admin.php) aus und liefert die Cookie-Session.
 * @param string $user Benutzername.
 * @param string $pass Passwort.
 * @param string $base Basis-URL (Default TH_BASE_URL).
 * @return array{cookies:string,ok:bool,status:int,detail:string}
 * @doc-note Nur fuer Testumgebungen. Nutzt das Feld csrf_token der Login-Seite.
 */
function th_login(string $user, string $pass, string $base = ''): array
{
    $base = $base !== '' ? rtrim($base, '/') : th_base_url();
    $cookies = th_session('login_' . $user);
    $csrf = th_fetch_csrf($base . '/admin.php', $cookies);
    if ($csrf === null) {
        return ['cookies' => $cookies, 'ok' => false, 'status' => 0, 'detail' => 'Kein CSRF-Token auf Login-Seite gefunden'];
    }
    $r = th_http('POST', $base . '/admin.php', [
        'cookies' => $cookies,
        'post'    => [
            'login_username' => $user,
            'login_password' => $pass,
            'csrf_token'     => $csrf,
        ],
        'follow' => true,
    ]);
    $ok = $r['status'] === 200 && !str_contains($r['body'], 'Passwort ist falsch') && !str_contains($r['body'], 'falsch');
    return ['cookies' => $cookies, 'ok' => $ok, 'status' => $r['status'], 'detail' => 'HTTP ' . $r['status']];
}
