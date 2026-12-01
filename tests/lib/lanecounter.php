<?php
/**
 * @doc-file
 * @doc-id tests.lib.lanecounter
 * @doc-kind test-library
 * @doc-purpose Helfer der LaneCounter-Testsuite: Login an der PHP-Variante, Absetzen von Aktions-Kommandos
 *             an POST /action, lesende Gegenproben ueber die GET-Aktion sowie ein Host-Schutzschwellen-Check
 *             fuer Last-/Stresslaeufe.
 * @doc-entry Wird von tests/lane_counter/*.php nach lib/harness.php eingebunden.
 * @doc-input TH_LC_URL, TH_LC_USER, TH_LC_PASS sowie die Lastparameter der LaneCounter-Suiten.
 * @doc-output Rueckgabewerte je Helferfunktion (Sessions, HTTP-Ergebnisse, Schwimmerdatensaetze, Strings).
 * @doc-side-effects Fuehrt HTTP-Anfragen an die LaneCounter-Instanz aus (POST /login, POST /action, POST /admin).
 * @doc-note Rein additive Testhilfe; der LaneCounter-Code wird nicht veraendert.
 */
declare(strict_types=1);

/**
 * Normalisiert die LaneCounter-Basis-URL (ohne Slash am Ende).
 *
 * @doc-function tests.lib.lanecounter.lc_url
 * @doc-purpose Liefert die konfigurierte LaneCounter-Basis-URL aus TH_LC_URL.
 * @return string Basis-URL oder leerer String.
 */
function lc_url(): string
{
    return rtrim((string)th_cfg('TH_LC_URL', ''), '/');
}

/**
 * Erzeugt einen Zeitstempel mit Mikrosekunden fuer Aktions-Kommandos.
 *
 * @doc-function tests.lib.lanecounter.lc_ts
 * @doc-purpose Liefert einen Zeitstempel; dient zugleich als Idempotenzschluessel der LaneCounter-App.
 * @return string Zeitstempel im Format Y-m-d H:i:s.u.
 */
function lc_ts(): string
{
    return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
}

/**
 * Meldet einen Testbenutzer an der LaneCounter-PHP-Variante an.
 *
 * @doc-function tests.lib.lanecounter.lc_login
 * @doc-purpose Fuehrt den Formular-Login aus und liefert die Cookie-Session fuer Folgeanfragen.
 * @param string $user Benutzername.
 * @param string $pass Passwort.
 * @param string $base Basis-URL.
 * @return array{cookies:string,ok:bool,status:int,detail:string}
 * @doc-note Erfolg wird am Fehlen des Passwortfelds in der Antwort erkannt (die Login-Seite enthaelt es sonst).
 */
function lc_login(string $user, string $pass, string $base): array
{
    $cookies = th_session('lc_login_' . $user);
    $r = th_http('POST', $base . '/login', [
        'cookies' => $cookies,
        'post'    => ['benutzername' => $user, 'passwort' => $pass],
        'follow'  => true,
    ]);
    $body      = (string)$r['body'];
    $loginForm = preg_match('/type=["\']password["\']/i', $body) === 1;
    $ok        = (int)$r['status'] === 200 && !$loginForm;
    return ['cookies' => $cookies, 'ok' => $ok, 'status' => (int)$r['status'], 'detail' => 'HTTP ' . $r['status']];
}

/**
 * Setzt eine Liste von Aktions-Kommandos an POST /action ab.
 *
 * @doc-function tests.lib.lanecounter.lc_action
 * @doc-purpose Sendet die Kommandos (z.B. ADD/GETB/GET/VIEW) als JSON-Body an die Aktionsroute.
 * @param string $cookies Cookie-Jar einer angemeldeten Session.
 * @param string $base Basis-URL.
 * @param array<int,array<string,mixed>> $actions Kommandos mit kommando/parameter/timestamp.
 * @param array<string,mixed> $opt Zusaetzliche HTTP-Optionen (timeout, follow, headers).
 * @return array{status:int,headers:array<string,string>,body:string,time_ms:float,error:string,final_url:string}
 */
function lc_action(string $cookies, string $base, array $actions, array $opt = []): array
{
    $opt = $opt + ['follow' => false, 'headers' => ['Accept' => 'application/json']];
    return th_http('POST', $base . '/action', $opt + ['cookies' => $cookies, 'json' => $actions]);
}

/**
 * Liest einen Schwimmer ueber die GET-Aktion.
 *
 * @doc-function tests.lib.lanecounter.lc_get_swimmer
 * @doc-purpose Gegenprobe: liefert den Schwimmerdatensatz (inkl. bahnanzahl) ueber die Aktionsroute.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @param int $nummer Schwimmernummer.
 * @return array<string,mixed>|null Datensatz oder null, wenn nicht vorhanden.
 */
function lc_get_swimmer(string $cookies, string $base, int $nummer): ?array
{
    $r = lc_action($cookies, $base, [['kommando' => 'GET', 'parameter' => [$nummer], 'timestamp' => lc_ts()]]);
    $d = json_decode((string)$r['body'], true);
    foreach ((array)($d['updates'] ?? []) as $u) {
        if (is_array($u) && (int)($u['nummer'] ?? -1) === $nummer) {
            return $u;
        }
    }
    return null;
}

/**
 * Entfernt einen Test-Schwimmer ueber die Admin-Route.
 *
 * @doc-function tests.lib.lanecounter.lc_delete_swimmer
 * @doc-purpose Teardown: raeumt angelegte Test-Schwimmer wieder auf.
 * @param string $cookies Cookie-Jar eines Admin-Logins.
 * @param string $base Basis-URL.
 * @param int $nummer Schwimmernummer.
 * @return bool true, wenn die Route "Erfolg" meldet.
 */
function lc_delete_swimmer(string $cookies, string $base, int $nummer): bool
{
    $r = th_http('POST', $base . '/admin', [
        'cookies' => $cookies,
        'json'    => ['action' => 'delete_swimmer', 'nummer' => $nummer],
        'follow'  => false,
    ]);
    return str_contains((string)$r['body'], 'Erfolg');
}

/**
 * Prueft die Host-Schutzschwellen (RAM, Load, Disk) fuer LaneCounter-Lastlaeufe.
 *
 * @doc-function tests.lib.lanecounter.lc_host_abort
 * @doc-purpose Verhindert, dass ein Lastlauf den Host ueberlastet.
 * @param float $ramLimit RAM-Obergrenze in Prozent.
 * @param float $loadLimit Load-Obergrenze (1 Minute).
 * @param float $diskLimit Disk-Nutzungsobergrenze in Prozent.
 * @return string|null Beschreibung der verletzten Schwellen oder null, wenn alles im Rahmen ist.
 */
function lc_host_abort(float $ramLimit, float $loadLimit, float $diskLimit): ?string
{
    $reasons = [];
    $ram  = th_ram_percent();
    $load = th_load1();
    $disk = th_disk_used_percent(TH_TESTS_ROOT);
    if ($ram !== null && $ram >= $ramLimit) {
        $reasons[] = 'RAM ' . $ram . '% >= ' . $ramLimit . '%';
    }
    if ($load !== null && $load >= $loadLimit) {
        $reasons[] = 'Load ' . $load . ' >= ' . $loadLimit;
    }
    if ($disk !== null && $disk >= $diskLimit) {
        $reasons[] = 'Disk ' . $disk . '% >= ' . $diskLimit . '%';
    }
    return $reasons === [] ? null : implode(', ', $reasons);
}
