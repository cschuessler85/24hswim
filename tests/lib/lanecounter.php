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
 * Fuehrt ein Admin-Kommando per JSON-Body an POST /admin aus.
 *
 * @doc-function tests.lib.lanecounter.lc_admin
 * @doc-purpose Zentrale Huelle fuer Admin-Kommandos (import_schwimmer, delete_swimmer, get_checkAnzahlTable).
 * @param string $cookies Cookie-Jar eines Admin-Logins.
 * @param string $base Basis-URL.
 * @param array<string,mixed> $payload Admin-Payload (mindestens action).
 * @return array{status:int,headers:array<string,string>,body:string,time_ms:float,error:string,final_url:string}
 */
function lc_admin(string $cookies, string $base, array $payload): array
{
    return th_http('POST', $base . '/admin', [
        'cookies' => $cookies,
        'json'    => $payload,
        'follow'  => false,
    ]);
}

/**
 * Legt Schwimmerdatensaetze idempotent ueber die Admin-Route an.
 *
 * @doc-function tests.lib.lanecounter.lc_seed_swimmers
 * @doc-purpose Stellt sicher, dass alle fuer die Simulation benoetigten Schwimmer vor dem Testlauf
 *             vollstaendig in der LaneCounter-Datenbank existieren.
 * @param string $cookies Admin-Cookie-Jar.
 * @param string $base Basis-URL.
 * @param array<int,array{nummer:int,vorname:string,nachname?:string,istKind?:int,gruppe?:string}> $swimmers Schwimmerliste.
 * @return array{ok:bool,status:int,importiert:int,detail:string}
 */
function lc_seed_swimmers(string $cookies, string $base, array $swimmers): array
{
    $r = lc_admin($cookies, $base, ['action' => 'import_schwimmer', 'data' => array_values($swimmers)]);
    $d = json_decode((string)$r['body'], true);
    $ok = (int)$r['status'] === 200 && is_array($d) && (($d['status'] ?? '') === 'ok');
    return [
        'ok'         => $ok,
        'status'     => (int)$r['status'],
        'importiert' => is_array($d) ? (int)($d['importiert'] ?? 0) : 0,
        'detail'     => 'HTTP ' . (int)$r['status'],
    ];
}

/**
 * Erzeugt getrennte Bahnenzaehler-Sessions (je eigener Login/clientID).
 *
 * @doc-function tests.lib.lanecounter.lc_spawn_counters
 * @doc-purpose Bildet die simultanen Bahnenzaehler als eigenstaendige Sessions ab, damit das
 *             PHP-Session-Locking die Parallelitaet nicht serialisiert.
 * @param string $user Benutzername.
 * @param string $pass Passwort.
 * @param string $base Basis-URL.
 * @param int $count Anzahl gewuenschter Zaehler.
 * @return array<int,string> Liste der Cookie-Jars (ggf. kuerzer, wenn ein Login fehlschlaegt).
 */
function lc_spawn_counters(string $user, string $pass, string $base, int $count): array
{
    $sessions = [];
    for ($i = 0; $i < max(0, $count); $i++) {
        $login = lc_login($user, $pass, $base);
        if (!$login['ok']) {
            break;
        }
        $sessions[] = $login['cookies'];
    }
    return $sessions;
}

/**
 * Setzt einen einzelnen ADD-Klick eines Bahnenzaehlers ab.
 *
 * @doc-function tests.lib.lanecounter.lc_click_add
 * @doc-purpose Simuliert den Live-Klick eines Bahnenzaehlers, der eine Bahn hinzufuegt.
 * @param string $cookies Cookie-Jar des Zaehlers.
 * @param string $base Basis-URL.
 * @param int $nummer Schwimmernummer.
 * @param int $anzahl Anzahl Bahnen (Default 1).
 * @param int $bahnnr Bahnnummer.
 * @param string $ts Optionaler Idempotenz-Zeitstempel (leer = automatisch).
 * @return array{status:int,headers:array<string,string>,body:string,time_ms:float,error:string,final_url:string}
 */
function lc_click_add(string $cookies, string $base, int $nummer, int $anzahl = 1, int $bahnnr = 0, string $ts = ''): array
{
    return lc_action($cookies, $base, [[
        'kommando'  => 'ADD',
        'parameter' => [$nummer, $anzahl, $bahnnr],
        'timestamp' => $ts !== '' ? $ts : lc_ts(),
    ]]);
}

/**
 * Liest mehrere Schwimmer ueber die GET-Aktion (Gegenprobe der gespeicherten Werte).
 *
 * @doc-function tests.lib.lanecounter.lc_get_swimmers
 * @doc-purpose Prueft die serverseitig gespeicherte bahnanzahl mehrerer Testschwimmer.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @param array<int,int> $nummern Schwimmernummern.
 * @return array<int,array<string,mixed>> Schwimmerdatensaetze, indiziert nach Nummer (fehlende entfallen).
 */
function lc_get_swimmers(string $cookies, string $base, array $nummern): array
{
    $byNum = [];
    foreach ($nummern as $nummer) {
        $sw = lc_get_swimmer($cookies, $base, (int)$nummer);
        if ($sw !== null) {
            $byNum[(int)$nummer] = $sw;
        }
    }
    return $byNum;
}

/**
 * Liest die Schwimmer einer Bahn ueber GETB (Echtzeit-Anzeige-Quelle).
 *
 * @doc-function tests.lib.lanecounter.lc_get_lane
 * @doc-purpose Gegenprobe der bahnbezogenen Anzeige des Bahnenzaehlers.
 * @param string $cookies Cookie-Jar.
 * @param string $base Basis-URL.
 * @param int $bahnnr Bahnnummer.
 * @return array<int,array<string,mixed>> Schwimmer auf der Bahn.
 */
function lc_get_lane(string $cookies, string $base, int $bahnnr): array
{
    $r = lc_action($cookies, $base, [['kommando' => 'GETB', 'parameter' => [$bahnnr], 'timestamp' => lc_ts()]]);
    $d = json_decode((string)$r['body'], true);
    return is_array($d) && isset($d['updates']) && is_array($d['updates']) ? array_values($d['updates']) : [];
}

/**
 * Entfernt mehrere Testschwimmer ueber die Admin-Route (Teardown).
 *
 * @doc-function tests.lib.lanecounter.lc_delete_swimmers
 * @doc-purpose Stellt die Wiederholbarkeit her: raeumt angelegte Testschwimmer wieder auf.
 * @param string $cookies Admin-Cookie-Jar.
 * @param string $base Basis-URL.
 * @param array<int,int> $nummern Schwimmernummern.
 * @return int Anzahl erfolgreich entfernter Schwimmer.
 */
function lc_delete_swimmers(string $cookies, string $base, array $nummern): int
{
    $done = 0;
    foreach ($nummern as $nummer) {
        if (lc_delete_swimmer($cookies, $base, (int)$nummer)) {
            $done++;
        }
    }
    return $done;
}

/**
 * Ruft die serverseitige Konsistenzpruefung der Bahnanzahlen ab.
 *
 * @doc-function tests.lib.lanecounter.lc_check_bahnanzahlen
 * @doc-purpose Gegenprobe: vergleicht actions-Summe und schwimmer.bahnanzahl je Schwimmer.
 * @param string $cookies Admin-Cookie-Jar.
 * @param string $base Basis-URL.
 * @return array<int,array<string,mixed>> Abweichende Schwimmer (leer = konsistent).
 */
function lc_check_bahnanzahlen(string $cookies, string $base): array
{
    $r = lc_admin($cookies, $base, ['action' => 'get_checkAnzahlTable']);
    $d = json_decode((string)$r['body'], true);
    return is_array($d) ? $d : [];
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
