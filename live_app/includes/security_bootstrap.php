<?php
/**
 * @doc-file
 * @doc-id live_app.includes.security_bootstrap
 * @doc-kind bootstrap
 * @doc-purpose Zentrale Sicherheitsgrundlage der Anwendung. Buendelt Logging, robuste Fehlerbehandlung,
 *             Session-Haertung, Request-Guards und CSV-Schutz und bedient damit SEC-06, SEC-07 und SEC-09.
 * @doc-entry Wird frueh aus includes/db_connect.php eingebunden; die einzelnen Schritte werden dort an der
 *            jeweils passenden Stelle aufgerufen.
 * @doc-input Umgebungswerte (APP_ENV, APP_DEBUG sowie optionale APP_SESSION_*), Session-Status und Request-Kontext.
 * @doc-output Stellt die Funktionen app_log_error(), app_register_error_handlers(), app_session_harden_ini(),
 *             app_session_enforce_timeouts(), app_enforce_request_guards(), app_require_post() und app_csv_safe() bereit.
 * @doc-side-effects Setzt Session-INI-Werte, registriert Fehler-Handler und schreibt Logdateien. Startet selbst
 *                  bewusst keine Session und sendet keine Ausgabe.
 * @doc-note Diese Datei definiert beim Einbinden ausschliesslich Funktionen (jeweils mit function_exists-Guard)
 *           und fuehrt keine Seiteneffekte aus, damit die Aufrufreihenfolge vollstaendig in db_connect.php liegt.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

// @doc-section config-helpers
// @doc-purpose Liest Umgebungswerte robust aus getenv und $_ENV und leitet den Entwicklungsmodus ab.

/**
 * @doc-function live_app.includes.security_bootstrap.app_security_env
 * @doc-purpose Liest einen Umgebungswert bevorzugt aus getenv und ersatzweise aus $_ENV.
 * @doc-param string $key Name des Umgebungswerts.
 * @doc-param string $default Rueckfallwert, wenn der Wert fehlt oder leer ist.
 * @doc-return string Gelesener Wert oder Rueckfallwert.
 *
 * @param string $key Name des Umgebungswerts.
 * @param string $default Rueckfallwert, wenn der Wert fehlt oder leer ist.
 * @return string Gelesener Wert oder Rueckfallwert.
 */
if (!function_exists('app_security_env')) {
    function app_security_env(string $key, string $default = ''): string
    {
        $value = getenv($key);
        if ($value !== false && $value !== '') {
            return (string)$value;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string)$_ENV[$key];
        }
        return $default;
    }
}

/**
 * @doc-function live_app.includes.security_bootstrap.app_security_is_dev
 * @doc-purpose Ermittelt, ob die Anwendung im Entwicklungsmodus laeuft.
 * @doc-return bool True fuer APP_ENV in {development, dev, local}, sonst false.
 *
 * @return bool True im Entwicklungsmodus, sonst false.
 */
if (!function_exists('app_security_is_dev')) {
    function app_security_is_dev(): bool
    {
        $env = strtolower(trim(app_security_env('APP_ENV', 'production')));
        return in_array($env, ['development', 'dev', 'local'], true);
    }
}

/**
 * @doc-function live_app.includes.security_bootstrap.app_storage_dir
 * @doc-purpose Liefert einen absoluten Pfad innerhalb des privaten storage-Verzeichnisses.
 * @doc-param string $sub Optionaler Unterordner relativ zu storage.
 * @doc-return string Absoluter Verzeichnispfad.
 *
 * @param string $sub Optionaler Unterordner relativ zu storage.
 * @return string Absoluter Verzeichnispfad.
 */
if (!function_exists('app_storage_dir')) {
    function app_storage_dir(string $sub = ''): string
    {
        $base = APP_ROOT . DIRECTORY_SEPARATOR . 'storage';
        if ($sub === '') {
            return $base;
        }
        $normalized = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $sub), DIRECTORY_SEPARATOR);
        return $base . DIRECTORY_SEPARATOR . $normalized;
    }
}

/**
 * @doc-function live_app.includes.security_bootstrap.app_timezone_apply
 * @doc-purpose Setzt eine einheitliche Anwendungszeitzone (STAB-21), damit Zeitstempel in Logs
 *             und Journal unabhaengig von der Server-PHP-Konfiguration identisch sind.
 * @doc-return string Die tatsaechlich gesetzte Zeitzone.
 * @doc-note Die Zeitzone stammt aus APP_TIMEZONE; Standard ist Europe/Berlin passend zum Veranstaltungsort.
 *           Ein ungueltiger Wert wird ignoriert und der bisherige Zustand beibehalten.
 *
 * @return string Die tatsaechlich gesetzte Zeitzone.
 */
if (!function_exists('app_timezone_apply')) {
    function app_timezone_apply(): string
    {
        $tz = trim(app_security_env('APP_TIMEZONE', 'Europe/Berlin'));
        if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            @date_default_timezone_set($tz);
        }
        return date_default_timezone_get();
    }
}

// @doc-section error-logging
// @doc-purpose Schreibt Anwendungsfehler in eine eigene Logdatei und registriert dauerhaft aktive Fehler-Handler.

/**
 * @doc-function live_app.includes.security_bootstrap.app_log_error
 * @doc-purpose Schreibt eine Fehlermeldung mit Zeitstempel in storage/logs/app-error.log.
 * @doc-param string $message Zu protokollierende Meldung.
 * @doc-return void
 * @doc-note Faellt auf error_log() zurueck, wenn die Logdatei nicht schreibbar ist.
 *
 * @param string $message Zu protokollierende Meldung.
 * @return void
 */
if (!function_exists('app_log_error')) {
    function app_log_error(string $message): void
    {
        $safe = str_replace(["\r", "\n"], ' ', $message);
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $safe . PHP_EOL;
        $dir = app_storage_dir('logs');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = $dir . DIRECTORY_SEPARATOR . 'app-error.log';
        if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
            error_log($safe);
        }
    }
}

/**
 * @doc-function live_app.includes.security_bootstrap.app_register_error_handlers
 * @doc-purpose Registriert Fehler-, Exception- und Shutdown-Handler dauerhaft, unabhaengig von APP_DEBUG.
 * @doc-return void
 * @doc-note In Produktion bleiben Details verborgen (display_errors=0), in der Entwicklung werden sie angezeigt.
 *           Interne Fehlerdetails gehen immer in die Logdatei und nie an den Client. Der Shutdown-Handler
 *           reagiert nur auf echte Fatalfehler-Typen.
 *
 * @return void
 */
if (!function_exists('app_register_error_handlers')) {
    function app_register_error_handlers(): void
    {
        if (defined('APP_SECURITY_HANDLERS_REGISTERED')) {
            return;
        }
        define('APP_SECURITY_HANDLERS_REGISTERED', true);

        $isDev = app_security_is_dev();
        error_reporting(E_ALL);
        @ini_set('log_errors', '1');
        @ini_set('display_errors', $isDev ? '1' : '0');
        @ini_set('display_startup_errors', $isDev ? '1' : '0');

        $logDir = app_storage_dir('logs');
        if (is_dir($logDir) && is_writable($logDir)) {
            @ini_set('error_log', $logDir . DIRECTORY_SEPARATOR . 'php-error.log');
        }

        set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            app_log_error('PHP-Fehler (' . $severity . '): ' . $message . ' in ' . $file . ':' . $line);
            // Standardbehandlung beibehalten, damit display_errors/error_log weiter greifen.
            return false;
        });

        set_exception_handler(static function (Throwable $e) use ($isDev): void {
            app_log_error('Unbehandelte Exception: ' . get_class($e) . ': ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine());
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
            }
            if ($isDev) {
                echo 'Unbehandelte Exception: ' . get_class($e) . "\n";
                echo $e->getMessage() . "\n";
                return;
            }
            echo 'Interner Serverfehler.';
        });

        register_shutdown_function(static function () use ($isDev): void {
            $err = error_get_last();
            if (!is_array($err)) {
                return;
            }
            $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
            if (((int)($err['type'] ?? 0) & $fatal) === 0) {
                return;
            }
            app_log_error('Fataler Fehler: ' . ($err['message'] ?? '') . ' in ' . ($err['file'] ?? '') . ':' . ($err['line'] ?? 0));
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
            }
            if ($isDev) {
                echo 'Fataler Fehler: ' . ($err['message'] ?? '') . "\n";
                echo ($err['file'] ?? '') . ':' . ($err['line'] ?? 0) . "\n";
                return;
            }
            echo 'Interner Serverfehler.';
        });
    }
}

// @doc-section session-hardening
// @doc-purpose Haertet die PHP-Session (INI, Idle-/Absolut-Timeout, ID-Rotation) gegen Hijacking und Fixation.

/**
 * @doc-function live_app.includes.security_bootstrap.app_session_harden_ini
 * @doc-purpose Setzt die Session-INI-Werte fuer strikte, cookiefreie und ausreichend lange Session-IDs.
 * @doc-return void
 * @doc-note Muss vor session_start() aufgerufen werden und ist im CLI-Betrieb sowie nach Sessionstart wirkungslos.
 *
 * @return void
 */
if (!function_exists('app_session_harden_ini')) {
    function app_session_harden_ini(): void
    {
        if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.use_trans_sid', '0');
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.cookie_samesite', 'Strict');
        @ini_set('session.sid_length', '48');
        @ini_set('session.sid_bits_per_character', '5');

        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        if ($secure) {
            @ini_set('session.cookie_secure', '1');
        }
    }
}

/**
 * @doc-function live_app.includes.security_bootstrap.app_session_expire
 * @doc-purpose Verwirft die aktuelle Session vollstaendig und entfernt das Session-Cookie.
 * @doc-return void
 *
 * @return void
 */
if (!function_exists('app_session_expire')) {
    function app_session_expire(): void
    {
        $_SESSION = [];
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE && ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => (string)($params['path'] ?? '/'),
                'domain' => (string)($params['domain'] ?? ''),
                'secure' => (bool)($params['secure'] ?? false),
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_destroy();
        }
    }
}

/**
 * @doc-function live_app.includes.security_bootstrap.app_session_enforce_timeouts
 * @doc-purpose Erzwingt Idle- und Absolut-Timeout der Session und rotiert die Session-ID regelmaessig.
 * @doc-return void
 * @doc-note Standardwerte: Idle 1800 s, Absolut 43200 s, Rotation 900 s. Ueber APP_SESSION_IDLE,
 *           APP_SESSION_ABSOLUTE und APP_SESSION_REGEN ueberschreibbar (0 deaktiviert die jeweilige Regel).
 *
 * @return void
 */
if (!function_exists('app_session_enforce_timeouts')) {
    function app_session_enforce_timeouts(): void
    {
        if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $now = time();
        $idle = (int)app_security_env('APP_SESSION_IDLE', '1800');
        $absolute = (int)app_security_env('APP_SESSION_ABSOLUTE', '43200');
        $regen = (int)app_security_env('APP_SESSION_REGEN', '900');

        if (!isset($_SESSION['__sec_started'])) {
            $_SESSION['__sec_started'] = $now;
            $_SESSION['__sec_seen'] = $now;
            $_SESSION['__sec_regen'] = $now;
            return;
        }

        $started = (int)$_SESSION['__sec_started'];
        $seen = (int)$_SESSION['__sec_seen'];

        if ($idle > 0 && ($now - $seen) > $idle) {
            app_session_expire();
            return;
        }
        if ($absolute > 0 && ($now - $started) > $absolute) {
            app_session_expire();
            return;
        }

        $_SESSION['__sec_seen'] = $now;
        if ($regen > 0 && ($now - (int)$_SESSION['__sec_regen']) > $regen) {
            @session_regenerate_id(true);
            $_SESSION['__sec_regen'] = $now;
        }
    }
}

// @doc-section request-guards
// @doc-purpose Erzwingt zulaessige HTTP-Methoden und setzt einen Basisschutz gegen MIME-Sniffing.

/**
 * @doc-note N-04: POST-Payload-Limits.
 * @doc-note Standard fuer alle Endpunkte: APP_POST_LIMIT_DEFAULT_BYTES (262144 Byte = 256 KiB).
 * @doc-note Ausnahme nur fuer den Bug-Report-Endpunkt (bug_report.php): APP_POST_LIMIT_BUG_REPORT_BYTES
 *           (6815744 Byte = 6,5 MiB), damit ein Screenshot als Data-URL (bis ~6 MB) den Guard passieren
 *           kann. Alle anderen Endpunkte bleiben unveraendert beim Standardlimit.
 */
if (!defined('APP_POST_LIMIT_DEFAULT_BYTES')) {
    define('APP_POST_LIMIT_DEFAULT_BYTES', 262144);
}
if (!defined('APP_POST_LIMIT_BUG_REPORT_BYTES')) {
    define('APP_POST_LIMIT_BUG_REPORT_BYTES', 6815744);
}

/**
 * Ermittelt das erlaubte POST-Payload-Limit fuer die aktuell angeforderte Route.
 *
 * @doc-function live_app.includes.security_bootstrap.app_post_payload_limit_bytes
 * @doc-purpose Liefert das Bug-Report-Limit nur fuer die Bug-Report-Route und sonst das Standardlimit,
 *           wobei ausschliesslich der Pfadanteil (ohne Query-String) betrachtet wird, damit ein
 *           manipulierter Query-String das Limit nicht auf beliebigen Endpunkten aushebeln kann.
 * @doc-return int Erlaubtes POST-Limit in Bytes.
 *
 * @return int Erlaubtes POST-Limit in Bytes.
 */
if (!function_exists('app_post_payload_limit_bytes')) {
    function app_post_payload_limit_bytes(): int
    {
        $path = (string)parse_url((string)($_SERVER['SCRIPT_NAME'] ?? ''), PHP_URL_PATH);
        if ($path === '') {
            $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        }
        return basename($path) === 'bug_report.php'
            ? APP_POST_LIMIT_BUG_REPORT_BYTES
            : APP_POST_LIMIT_DEFAULT_BYTES;
    }
}

/**
 * @doc-function live_app.includes.security_bootstrap.app_enforce_request_guards
 * @doc-purpose Blockiert unzulaessige HTTP-Methoden, begrenzt POST-Payloads und setzt den nosniff-Header.
 * @doc-return void
 * @doc-note Erlaubt GET, HEAD und POST; alles andere wird mit 405 beendet.
 * @doc-note N-04: Zusaetzlich fuer POST ein Payload-Limit. Standard ist CONTENT_LENGTH >
 *           APP_POST_LIMIT_DEFAULT_BYTES (262144 Byte -> 413); nur die Bug-Report-Route
 *           (basename === bug_report.php) erlaubt APP_POST_LIMIT_BUG_REPORT_BYTES (6815744 Byte).
 *           Ausserdem eine
 *           Sec-Fetch-Site-Pruefung (erlaubt same-origin/same-site/none). Ein fehlender Header blockiert
 *           bewusst nicht (aeltere Browser bzw. Nicht-Browser); dort schuetzt weiterhin der CSRF-Token.
 *
 * @return void
 */
if (!function_exists('app_enforce_request_guards')) {
    function app_enforce_request_guards(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        if (!headers_sent()) {
            header('X-Content-Type-Options: nosniff');
        }
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            if (!headers_sent()) {
                header('Allow: GET, HEAD, POST');
                http_response_code(405);
                header('Content-Type: text/plain; charset=utf-8');
            }
            echo 'Methode nicht erlaubt.';
            exit;
        }
        if ($method === 'POST') {
            // @doc-note N-04: DoS-Schutz beim Parsen - zu grosse Request-Bodies werden abgewiesen.
            //           Das Limit ist routenabhaengig (Bug-Report-Route hoeher, siehe app_post_payload_limit_bytes()).
            $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
            if ($contentLength > app_post_payload_limit_bytes()) {
                if (!headers_sent()) {
                    http_response_code(413);
                    header('Content-Type: text/plain; charset=utf-8');
                }
                echo 'Anfrage zu gross.';
                exit;
            }
            // @doc-note N-04: Cross-Site-POSTs abwehren. Nur ein ausdruecklich abweichender Sec-Fetch-Site-Wert
            //           wird blockiert; fehlt der Header, greift weiterhin der CSRF-Token.
            $secFetchSite = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
            if ($secFetchSite !== '' && !in_array($secFetchSite, ['same-origin', 'same-site', 'none'], true)) {
                if (!headers_sent()) {
                    http_response_code(403);
                    header('Content-Type: text/plain; charset=utf-8');
                }
                echo 'Anfrage blockiert.';
                exit;
            }
        }
    }
}

/**
 * @doc-function live_app.includes.security_bootstrap.app_require_post
 * @doc-purpose Erzwingt die HTTP-Methode POST fuer zustandsaendernde Endpunkte.
 * @doc-return void
 * @doc-note Antwortet bei falscher Methode mit 405 und einer JSON-Fehlermeldung.
 *
 * @return void
 */
if (!function_exists('app_require_post')) {
    function app_require_post(): void
    {
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            return;
        }
        if (!headers_sent()) {
            header('Allow: POST');
            http_response_code(405);
            header('Content-Type: application/json');
        }
        echo json_encode(['success' => false, 'error' => 'Methode nicht erlaubt.']);
        exit;
    }
}

// @doc-section csv-safety
// @doc-purpose Neutralisiert CSV-Formeleinschleusung (CSV-Injection) fuer exportierte Zellen.

/**
 * @doc-function live_app.includes.security_bootstrap.app_csv_safe
 * @doc-purpose Entschaerft CSV-Zellwerte, die als Formel interpretiert werden koennten.
 * @doc-param string $value Rohwert der CSV-Zelle.
 * @doc-return string Abgesicherter Wert ohne Formelinjektion.
 * @doc-note Kritische Startzeichen sind =, +, -, @ sowie Tab, CR und LF; auch nach fuehrenden Leerzeichen wird geprueft.
 *
 * @param string $value Rohwert der CSV-Zelle.
 * @return string Abgesicherter Wert ohne Formelinjektion.
 */
if (!function_exists('app_csv_safe')) {
    function app_csv_safe(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        $risky = ['=', '+', '-', '@', "\t", "\r", "\n"];
        if (in_array($value[0], $risky, true)) {
            return "'" . $value;
        }

        $trimmed = ltrim($value, " \t");
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
            return "'" . $value;
        }

        return $value;
    }
}

// @doc-section json-response
// @doc-purpose Vereinheitlicht JSON-Antworten von AJAX-Endpunkten mit konsistenten HTTP-Statuscodes.

/**
 * @doc-function live_app.includes.security_bootstrap.app_json_response
 * @doc-purpose Sendet eine JSON-Antwort mit explizitem HTTP-Status und beendet die Anfrage.
 * @doc-param array<string,mixed> $payload Antwortdaten, die JSON-kodiert werden.
 * @doc-param int $status HTTP-Statuscode (Default 200).
 * @return never Die Funktion beendet den Request ueber exit.
 * @doc-note ARCH-10: Zentrale Antwortfunktion fuer AJAX-Endpunkte. Uebliche Codes: 200 Erfolg,
 *           400 Validierung, 403 Auth/CSRF, 404 Nicht gefunden, 405 falsche Methode, 500 Serverfehler.
 *
 * @param array<string,mixed> $payload Antwortdaten, die JSON-kodiert werden.
 * @param int $status HTTP-Statuscode (Default 200).
 * @return never
 */
if (!function_exists('app_json_response')) {
    function app_json_response(array $payload, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
