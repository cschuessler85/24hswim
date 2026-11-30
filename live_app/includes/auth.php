<?php
/**
 * @doc-file
 * @doc-id live_app.includes.auth
 * @doc-kind shared-library
 * @doc-purpose Buendelt Authentifizierung, Rollen-/Rechtemodell, Login-Drosselung sowie CSRF- und Passwort-Helfer.
 * @doc-entry Wird von includes/functions.php per require_once eingebunden.
 * @doc-input PDO, Session, Umgebungsvariablen und Zugangsdaten der Anfrage.
 * @doc-output Funktionen fuer Anmeldung, Sitzungen, Rechtepruefung und Passwortrichtlinie.
 * @doc-side-effects Liest und veraendert Session, Cookies und Drosselungsdateien.
 * @doc-note ARCH-01: Aus der frueheren Monolithdatei includes/functions.php ausgelagertes Themenmodul;
 *           functions.php bindet es per require_once ein (abwaertskompatibel).
 */
declare(strict_types=1);

/**
 * @doc-function live_app.includes.auth.csrf_token_get
 * @doc-purpose Liefert das CSRF-Token der aktuellen Session und erzeugt es bei Bedarf neu.
 * @doc-return string Aktuelles CSRF-Token der Session.
 * @doc-note Das Token wird bei fehlendem oder ungueltigem Sessionwert neu erzeugt.
 *
 * @return string Aktuelles CSRF-Token der Session.
 */
function csrf_token_get(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * @doc-function live_app.includes.auth.csrf_token_verify
 * @doc-purpose Prueft ein uebermitteltes CSRF-Token zeitkonstant gegen das Session-Token.
 * @doc-param string|null $token Zu pruefendes Token aus der Anfrage.
 * @doc-return bool True, wenn das Token gueltig ist.
 *
 * @param string|null $token Zu pruefendes Token aus der Anfrage.
 * @return bool True, wenn das Token gueltig ist.
 */
function csrf_token_verify(?string $token): bool
{
    if (!is_string($token) || $token === '') {
        return false;
    }
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * @doc-function live_app.includes.auth.admin_is_logged_in
 * @doc-purpose Prueft, ob die Session als Admin angemeldet ist.
 * @doc-return bool True, wenn eine aktive Admin-Anmeldung existiert.
 *
 * @return bool True, wenn eine aktive Admin-Anmeldung existiert.
 */
function admin_is_logged_in(): bool
{
    return !empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
}

/**
 * @doc-function live_app.includes.auth.admin_login
 * @doc-purpose Markiert die aktuelle Session als Admin-Anmeldung und erneuert deren ID.
 * @doc-return void
 * @doc-note Die Session-ID wird bei aktiver Session regeneriert; ein etwaiges HTTP-Logout wird zurueckgesetzt.
 *
 * @return void
 */
function admin_login(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['admin_logged_in'] = true;
    auth_clear_http_logout();
}

/**
 * @doc-function live_app.includes.auth.admin_logout
 * @doc-purpose Beendet die Session vollstaendig und entfernt das Session-Cookie.
 * @doc-return void
 *
 * @return void
 */
function admin_logout(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE && ini_get('session.use_cookies') && !headers_sent()) {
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
        session_destroy();
    }
}

/**
 * @doc-function live_app.includes.auth.auth_password_hash
 * @doc-purpose Erzeugt den Passwort-Hash fuer Benutzerkonten mit dem staerksten verfuegbaren Verfahren.
 * @doc-param string $password Klartextpasswort.
 * @doc-return string Passwort-Hash im Format des gewaehlten Verfahrens.
 * @doc-note SEC-13: Bevorzugt PASSWORD_ARGON2ID; ist Argon2 in der PHP-Installation nicht verfuegbar,
 *           wird auf PASSWORD_DEFAULT (derzeit bcrypt) zurueckgefallen, damit die Anwendung bootfaehig bleibt.
 *
 * @param string $password Klartextpasswort.
 * @return string Passwort-Hash.
 */
function auth_password_hash(string $password): string
{
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    $hash = password_hash($password, $algo);
    if ($hash === false || $hash === null) {
        // @doc-note Fallback, falls die Argon2-Ressourcenlimits greifen (z. B. zu wenig Speicher auf Shared Hosting).
        $hash = password_hash($password, PASSWORD_DEFAULT);
    }
    return (string)$hash;
}

/**
 * @doc-function live_app.includes.auth.admin_password_hash_default
 * @doc-purpose Erzeugt aus dem Umgebungspasswort einen Passwort-Hash fuer den Setup-Admin.
 * @doc-return string Passwort-Hash oder leerer String, wenn kein Passwort konfiguriert ist.
 *
 * @return string Passwort-Hash oder leerer String, wenn kein Passwort konfiguriert ist.
 */
function admin_password_hash_default(): string
{
    $pw = getenv('ADMIN_SETUP_PASSWORD');
    if ($pw === false) {
        $pw = '';
    }
    $pw = trim((string)$pw);
    if ($pw === '') {
        return '';
    }
    return auth_password_hash($pw);
}

/**
 * @doc-function live_app.includes.auth.auth_setup_password_enabled
 * @doc-purpose Prueft, ob das Setup-Passwort per Umgebungsflag freigeschaltet ist.
 * @doc-return bool True, wenn ALLOW_SETUP_PASSWORD gesetzt auf '1' ist.
 *
 * @return bool True, wenn ALLOW_SETUP_PASSWORD gesetzt auf '1' ist.
 */
function auth_setup_password_enabled(): bool
{
    $flag = getenv('ALLOW_SETUP_PASSWORD');
    if ($flag === false) {
        $flag = $_ENV['ALLOW_SETUP_PASSWORD'] ?? '';
    }
    return trim((string)$flag) === '1';
}

/**
 * @doc-function live_app.includes.auth.auth_http_user
 * @doc-purpose Liest den per HTTP-Authentifizierung uebermittelten Benutzernamen aus.
 * @doc-return string|null Benutzername oder null, wenn keiner uebermittelt wurde.
 *
 * @return string|null Benutzername oder null, wenn keiner uebermittelt wurde.
 */
function auth_http_user(): ?string
{
    $user = null;
    if (isset($_SERVER['REMOTE_USER']) && is_string($_SERVER['REMOTE_USER']) && $_SERVER['REMOTE_USER'] !== '') {
        $user = $_SERVER['REMOTE_USER'];
    } elseif (isset($_SERVER['PHP_AUTH_USER']) && is_string($_SERVER['PHP_AUTH_USER']) && $_SERVER['PHP_AUTH_USER'] !== '') {
        $user = $_SERVER['PHP_AUTH_USER'];
    }
    if ($user === null) {
        return null;
    }
    $user = trim($user);
    return $user !== '' ? $user : null;
}

// @doc-section role-and-permission-model
// @doc-purpose Ordnet Rollen ihren Rechten zu und stellt die Berechtigungspruefung fuer Controller bereit.
/**
 * @doc-function live_app.includes.auth.auth_role_permissions
 * @doc-purpose Definiert die Berechtigungsmatrix je Rolle als zentrale Quelle.
 * @doc-return array Zuordnung von Rolle zu Liste erlaubter Berechtigungen ('*' fuer Vollzugriff).
 *
 * @return array Zuordnung von Rolle zu Liste erlaubter Berechtigungen ('*' fuer Vollzugriff).
 */
function auth_role_permissions(): array
{
    return [
        'admin' => ['*'],
        'cashier' => ['participants.read', 'payments.mark', 'numbers.assign', 'numbers.read'],
        'orga' => ['participants.read', 'participants.read_full', 'participants.create', 'participants.edit', 'exports.participants', 'numbers.read', 'numbers.reserve', 'numbers.assign', 'numbers.unassign', 'teams.manage'],
        'numbers' => ['participants.read', 'participants.read_full', 'participants.create', 'participants.edit', 'exports.participants', 'numbers.read', 'numbers.reserve', 'numbers.assign', 'numbers.unassign'],
        'viewer' => ['participants.read', 'numbers.read'],
    ];
}

/**
 * @doc-function live_app.includes.auth.auth_users_enabled
 * @doc-purpose Prueft, ob die Benutzertabelle in der Datenbank vorhanden ist.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-return bool True, wenn die Tabelle users erreichbar ist.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @return bool True, wenn die Tabelle users erreichbar ist.
 */
function auth_users_enabled(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM users LIMIT 1');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * @doc-function live_app.includes.auth.auth_is_setup_mode
 * @doc-purpose Prueft, ob sich das System im Ersteinrichtungsmodus ohne Benutzer befindet.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-return bool True, wenn die Benutzertabelle existiert und leer ist.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @return bool True, wenn die Benutzertabelle existiert und leer ist.
 */
function auth_is_setup_mode(PDO $pdo): bool
{
    try {
        if (!auth_users_enabled($pdo)) {
            return false;
        }
        $stmt = $pdo->query('SELECT COUNT(*) FROM users');
        return (int)$stmt->fetchColumn() === 0;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * @doc-function live_app.includes.auth.auth_admin_count
 * @doc-purpose Ermittelt die Anzahl vorhandener Admin-Benutzer.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-return int|null Anzahl der Admins oder null, wenn die Tabelle nicht verfuegbar ist.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @return int|null Anzahl der Admins oder null, wenn die Tabelle nicht verfuegbar ist.
 */
function auth_admin_count(PDO $pdo): ?int
{
    try {
        if (!auth_users_enabled($pdo)) {
            return null;
        }
        return (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * @doc-function live_app.includes.auth.auth_allow_setup_password
 * @doc-purpose Entscheidet, ob eine Anmeldung mit dem Setup-Passwort erlaubt ist.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-return bool True, wenn das Setup-Passwort genutzt werden darf.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @return bool True, wenn das Setup-Passwort genutzt werden darf.
 */
function auth_allow_setup_password(PDO $pdo): bool
{
    if (!auth_setup_password_enabled()) {
        return false;
    }
    if (!auth_users_enabled($pdo) || auth_is_setup_mode($pdo)) {
        return true;
    }
    $adminCount = auth_admin_count($pdo);
    return $adminCount === 0;
}

/**
 * @doc-function live_app.includes.auth.auth_role_normalize
 * @doc-purpose Vereinheitlicht veraltete Rollennamen auf die aktuelle Rollenbezeichnung.
 * @doc-param string $role Roh-Rollenname.
 * @doc-return string Normalisierter Rollenname ('numbers' wird zu 'orga').
 *
 * @param string $role Roh-Rollenname.
 * @return string Normalisierter Rollenname ('numbers' wird zu 'orga').
 */
function auth_role_normalize(string $role): string
{
    $r = trim($role);
    if ($r === 'numbers') {
        return 'orga';
    }
    return $r;
}

/**
 * @doc-function live_app.includes.auth.auth_set_session
 * @doc-purpose Schreibt die Benutzeridentitaet in die Session und setzt ein HTTP-Logout zurueck.
 * @doc-param int $user_id Benutzer-ID.
 * @doc-param string $username Benutzername.
 * @doc-param string $role Rollenname.
 * @doc-return void
 *
 * @param int $user_id Benutzer-ID.
 * @param string $username Benutzername.
 * @param string $role Rollenname.
 * @return void
 */
function auth_set_session(int $user_id, string $username, string $role): void
{
    $_SESSION['user_id'] = $user_id;
    $_SESSION['username'] = $username;
    $_SESSION['role'] = auth_role_normalize($role);
    auth_clear_http_logout();
    // @doc-note SEC-18: Cache des aktuellen Benutzers verwerfen, damit die neue Sitzung sofort greift.
    auth_current_user_cache_state(['loaded' => false, 'value' => null]);
}

/**
 * @doc-function live_app.includes.auth.auth_clear_session
 * @doc-purpose Loescht die Anmeldesitzung des Benutzers.
 * @doc-return void
 * @doc-note Delegiert an admin_logout() und beendet damit die gesamte Session.
 *
 * @return void
 */
function auth_clear_session(): void
{
    // @doc-note SEC-18: Cache des aktuellen Benutzers verwerfen, damit ein Logout sofort wirkt.
    auth_current_user_cache_state(['loaded' => false, 'value' => null]);
    admin_logout();
}

/**
 * @doc-function live_app.includes.auth.auth_current_user_cache_state
 * @doc-purpose Hält den request-weiten Cache des aktuell angemeldeten Benutzers und erlaubt dessen Reset.
 * @doc-param array|null $state Neuer Cache-Zustand (['loaded' => bool, 'value' => array|null]) oder null zum Auslesen.
 * @doc-return array Aktueller Cache-Zustand.
 * @doc-note SEC-18: Der Zustand liegt in einer statischen Variable. auth_set_session()/auth_clear_session()
 *           setzen ihn auf 'nicht geladen' zurueck, damit Login/Logout innerhalb des Requests sofort greifen.
 *
 * @param array|null $state Neuer Cache-Zustand oder null zum Auslesen.
 * @return array Aktueller Cache-Zustand.
 */
function auth_current_user_cache_state(?array $state = null): array
{
    static $cache = ['loaded' => false, 'value' => null];
    if ($state !== null) {
        $cache = $state;
    }
    return $cache;
}

/**
 * @doc-function live_app.includes.auth.auth_current_user
 * @doc-purpose Ermittelt den aktuell angemeldeten Benutzer aus Session, Admin-Flag oder HTTP-Auth.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-param bool $refresh True, wenn der request-weite Cache bewusst umgangen werden soll.
 * @doc-return array|null Benutzerdaten (id, username, role) oder null, wenn nicht angemeldet.
 * @doc-note SEC-18: Das Ergebnis wird request-weit zwischengespeichert. Mit $refresh = true wird der Cache
 *           verworfen und neu ermittelt; auth_set_session()/auth_clear_session() setzen ihn ebenfalls zurueck.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @param bool $refresh Cache umgehen und neu ermitteln.
 * @return array|null Benutzerdaten (id, username, role) oder null, wenn nicht angemeldet.
 */
function auth_current_user(PDO $pdo, bool $refresh = false): ?array
{
    $state = auth_current_user_cache_state();
    if (!$refresh && $state['loaded']) {
        return $state['value'];
    }

    $result = null;

    $user_id = $_SESSION['user_id'] ?? null;
    if (!is_int($user_id) && !(is_string($user_id) && ctype_digit($user_id))) {
        $user_id = null;
    }

    if ($user_id !== null) {
        try {
            $stmt = $pdo->prepare('SELECT id, username, role FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([(int)$user_id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['role'] = auth_role_normalize((string)($row['role'] ?? ''));
                $_SESSION['username'] = (string)$row['username'];
                $_SESSION['role'] = (string)$row['role'];
                $result = $row;
            }
        } catch (Throwable $e) {
        }
    } else {
        if (admin_is_logged_in()) {
            $result = ['id' => -1, 'username' => 'Admin', 'role' => 'admin'];
        } elseif (!auth_http_logout_requested()) {
            $httpUser = auth_http_user();
            if ($httpUser !== null) {
                $httpUser = safe_substr($httpUser, 0, 60);
                if (auth_users_enabled($pdo)) {
                    try {
                        $stmt = $pdo->prepare('SELECT id, username, role FROM users WHERE username = ? LIMIT 1');
                        $stmt->execute([$httpUser]);
                        $row = $stmt->fetch(PDO::FETCH_ASSOC);
                        if ($row) {
                            $row['role'] = auth_role_normalize((string)($row['role'] ?? ''));
                            $_SESSION['username'] = (string)$row['username'];
                            $_SESSION['role'] = (string)$row['role'];
                            $result = $row;
                        }
                    } catch (Throwable $e) {
                        $result = null;
                    }
                }
            }
        }
    }

    auth_current_user_cache_state(['loaded' => true, 'value' => $result]);
    return $result;
}

/**
 * @doc-function live_app.includes.auth.auth_is_logged_in
 * @doc-purpose Prueft, ob aktuell ein Benutzer angemeldet ist.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-return bool True, wenn auth_current_user() einen Benutzer liefert.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @return bool True, wenn ein Benutzer angemeldet ist.
 */
function auth_is_logged_in(PDO $pdo): bool
{
    return auth_current_user($pdo) !== null;
}

// @doc-section login-throttling
// @doc-purpose Schuetzt den Login vor Brute-Force durch Begrenzung von Fehlversuchen pro IP-Benutzer-Paar
//             und pro Client-IP. Schluessel werden gehasht gespeichert; Zugriffe erfolgen unter Dateisperre.
/**
 * @doc-function live_app.includes.auth.auth_login_attempts_file
 * @doc-purpose Liefert den Pfad zur Datei mit den Login-Fehlversuchen und legt das Verzeichnis an.
 * @doc-return string Absoluter Pfad zur login_attempts.json.
 *
 * @return string Absoluter Pfad zur login_attempts.json.
 */
function auth_login_attempts_file(): string
{
    $appRoot = dirname(__DIR__);
    $dir = $appRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir . DIRECTORY_SEPARATOR . 'login_attempts.json';
}

/**
 * @doc-function live_app.includes.auth.auth_login_client_ip
 * @doc-purpose Ermittelt die Client-IP fuer die Fehlversuchszaehlung.
 * @doc-return string Client-IP oder '0.0.0.0' als Rueckfallwert.
 *
 * @return string Client-IP oder '0.0.0.0' als Rueckfallwert.
 */
function auth_login_client_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    if ($ip === '') {
        $ip = '0.0.0.0';
    }
    return $ip;
}

/**
 * @doc-function live_app.includes.auth.auth_login_pair_key
 * @doc-purpose Bildet den gehashten Schluessel fuer das IP-Benutzer-Paar.
 * @doc-param string $ip Client-IP.
 * @doc-param string $username Benutzername.
 * @doc-return string Gehashter Schluessel.
 * @doc-note SEC-10: Es werden nur Hashes gespeichert, damit die Datei keine Klartext-IPs oder
 *           Benutzernamen mehr enthaelt.
 *
 * @param string $ip Client-IP.
 * @param string $username Benutzername.
 * @return string Gehashter Schluessel.
 */
function auth_login_pair_key(string $ip, string $username): string
{
    return 'pair:' . hash('sha256', $ip . '|' . strtolower($username));
}

/**
 * @doc-function live_app.includes.auth.auth_login_ip_key
 * @doc-purpose Bildet den gehashten Schluessel fuer die Client-IP.
 * @doc-param string $ip Client-IP.
 * @doc-return string Gehashter Schluessel.
 *
 * @param string $ip Client-IP.
 * @return string Gehashter Schluessel.
 */
function auth_login_ip_key(string $ip): string
{
    return 'ip:' . hash('sha256', $ip);
}

/**
 * @doc-function live_app.includes.auth.auth_login_mutate
 * @doc-purpose Liest, aendert und schreibt die Fehlversuchsdatei in einem exklusiv gesperrten Abschnitt.
 * @doc-param callable $mutator Funktion(array $data): array, die die neue Datenstruktur liefert.
 * @doc-return array Die geschriebene Datenstruktur.
 * @doc-note SEC-10: Laden und Speichern erfolgen unter flock(LOCK_EX), damit parallele Loginversuche
 *           sich nicht gegenseitig ueberschreiben. Faellt die Sperre aus, arbeitet der Aufruf auf einer
 *           lokalen Kopie weiter, ohne die Datei zu beschaedigen.
 *
 * @param callable $mutator Funktion(array $data): array, die die neue Datenstruktur liefert.
 * @return array Die geschriebene Datenstruktur.
 */
function auth_login_mutate(callable $mutator): array
{
    $file = auth_login_attempts_file();
    $handle = @fopen($file, 'c+');
    if (!is_resource($handle)) {
        return $mutator([]);
    }
    if (!@flock($handle, LOCK_EX)) {
        @fclose($handle);
        return $mutator([]);
    }

    $raw = stream_get_contents($handle);
    $data = [];
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }

    $data = $mutator($data);

    @ftruncate($handle, 0);
    @rewind($handle);
    @fwrite($handle, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    @fflush($handle);
    @flock($handle, LOCK_UN);
    @fclose($handle);

    return $data;
}

/**
 * @doc-function live_app.includes.auth.auth_login_prune_attempts
 * @doc-purpose Entfernt Fehlversuchseintraege ausserhalb des Zeitfensters.
 * @doc-param array $data Fehlversuchsstruktur.
 * @doc-param int $windowSec Gueltiges Zeitfenster in Sekunden.
 * @doc-return array Bereinigte Fehlversuchsstruktur.
 *
 * @param array $data Fehlversuchsstruktur.
 * @param int $windowSec Gueltiges Zeitfenster in Sekunden.
 * @return array Bereinigte Fehlversuchsstruktur.
 */
function auth_login_prune_attempts(array $data, int $windowSec): array
{
    $cutoff = time() - $windowSec;
    foreach ($data as $key => $entries) {
        if (!is_array($entries)) {
            unset($data[$key]);
            continue;
        }
        $filtered = array_values(array_filter($entries, static function ($ts) use ($cutoff): bool {
            return is_int($ts) && $ts >= $cutoff;
        }));
        if ($filtered === []) {
            unset($data[$key]);
        } else {
            $data[$key] = $filtered;
        }
    }
    return $data;
}

/**
 * @doc-function live_app.includes.auth.auth_login_is_locked
 * @doc-purpose Prueft, ob das IP-Benutzer-Paar oder die Client-IP wegen zu vieler Fehlversuche gesperrt ist.
 * @doc-param string $ip Client-IP.
 * @doc-param string $username Benutzername.
 * @doc-param int $pairMax Maximale Fehlversuche pro IP-Benutzer-Paar.
 * @doc-param int $ipMax Maximale Fehlversuche pro Client-IP.
 * @doc-param int $lockSec Sperrfenster in Sekunden.
 * @doc-return array Status mit 'locked', 'ip_count', 'pair_count', 'max_attempts' und 'lock_seconds'.
 * @doc-note SEC-10: Bewusst kein globaler Lockout pro Benutzername, damit ein Angreifer keinen
 *           bekannten Admin-Account durch gezielte Fehlversuche aussperren kann.
 *
 * @param string $ip Client-IP.
 * @param string $username Benutzername.
 * @param int $pairMax Maximale Fehlversuche pro IP-Benutzer-Paar.
 * @param int $ipMax Maximale Fehlversuche pro Client-IP.
 * @param int $lockSec Sperrfenster in Sekunden.
 * @return array Status mit Sperrinformationen.
 */
function auth_login_is_locked(string $ip, string $username, int $pairMax = 5, int $ipMax = 25, int $lockSec = 900): array
{
    $data = auth_login_mutate(static function (array $data) use ($lockSec): array {
        return auth_login_prune_attempts($data, $lockSec);
    });

    $pairCount = count($data[auth_login_pair_key($ip, $username)] ?? []);
    $ipCount = count($data[auth_login_ip_key($ip)] ?? []);
    $locked = ($pairCount >= $pairMax) || ($ipCount >= $ipMax);

    return [
        'locked' => $locked,
        'ip_count' => $ipCount,
        'pair_count' => $pairCount,
        'max_attempts' => $pairMax,
        'lock_seconds' => $lockSec,
    ];
}

/**
 * @doc-function live_app.includes.auth.auth_login_record_failure
 * @doc-purpose Erfasst einen Login-Fehlversuch fuer das IP-Benutzer-Paar und die Client-IP.
 * @doc-param string $ip Client-IP.
 * @doc-param string $username Benutzername.
 * @doc-param int $lockSec Sperrfenster in Sekunden, in dem Fehlversuche zaehlen.
 * @doc-return void
 *
 * @param string $ip Client-IP.
 * @param string $username Benutzername.
 * @param int $lockSec Sperrfenster in Sekunden, in dem Fehlversuche zaehlen.
 * @return void
 */
function auth_login_record_failure(string $ip, string $username, int $lockSec = 900): void
{
    auth_login_mutate(static function (array $data) use ($ip, $username, $lockSec): array {
        $data = auth_login_prune_attempts($data, $lockSec);
        $now = time();
        $data[auth_login_pair_key($ip, $username)][] = $now;
        $data[auth_login_ip_key($ip)][] = $now;
        return $data;
    });
}

/**
 * @doc-function live_app.includes.auth.auth_login_clear_attempts
 * @doc-purpose Loescht die Fehlversuche fuer das IP-Benutzer-Paar nach erfolgreicher Anmeldung.
 * @doc-param string $ip Client-IP.
 * @doc-param string $username Benutzername.
 * @doc-return void
 * @doc-note Der zeitgebundene IP-Zaehler bleibt erhalten, damit die Schutzfunktion nicht umgangen wird.
 *
 * @param string $ip Client-IP.
 * @param string $username Benutzername.
 * @return void
 */
function auth_login_clear_attempts(string $ip, string $username): void
{
    auth_login_mutate(static function (array $data) use ($ip, $username): array {
        unset($data[auth_login_pair_key($ip, $username)]);
        return $data;
    });
}

/**
 * @doc-function live_app.includes.auth.auth_login_progressive_delay
 * @doc-purpose Verzoegert weitere Login-Versuche progressiv zur Verlangsamung von Brute-Force.
 * @doc-param int $failureCount Bisherige Fehlversuche.
 * @doc-return void
 * @doc-note Die Verzoegerung ist auf maximal 2 Sekunden begrenzt.
 *
 * @param int $failureCount Bisherige Fehlversuche.
 * @return void
 */
function auth_login_progressive_delay(int $failureCount): void
{
    // Progressives Delay: 0s bei 0 Fehlversuchen, bis max. 2s.
    $delay = min(2, (int)floor($failureCount / 2));
    if ($delay > 0) {
        sleep($delay);
    }
}

// @doc-section password-policy
// @doc-purpose Erzwingt eine Mindestpasswortqualitaet bei Anlage und Aenderung von Benutzerpasswoertern.
/**
 * @doc-function live_app.includes.auth.auth_password_min_length
 * @doc-purpose Liefert die zentral definierte Mindestlaenge fuer Benutzerpasswoerter.
 * @doc-return int Mindestlaenge in Zeichen.
 *
 * @return int Mindestlaenge in Zeichen.
 */
function auth_password_min_length(): int
{
    return 12;
}

/**
 * @doc-function live_app.includes.auth.auth_password_validate
 * @doc-purpose Prueft ein Passwort gegen die Passwortrichtlinie und sammelt Fehlermeldungen.
 * @doc-param string $password Zu pruefendes Passwort.
 * @doc-return array Ergebnis mit 'valid' (bool) und 'errors' (Liste der Fehlermeldungen).
 *
 * @param string $password Zu pruefendes Passwort.
 * @return array Ergebnis mit 'valid' (bool) und 'errors' (Liste der Fehlermeldungen).
 */
function auth_password_validate(string $password): array
{
    $errors = [];
    $minLen = auth_password_min_length();

    if (strlen($password) < $minLen) {
        $errors[] = 'Passwort muss mindestens ' . $minLen . ' Zeichen lang sein.';
    }

    $hasLower = (bool)preg_match('/[a-z]/', $password);
    $hasUpper = (bool)preg_match('/[A-Z]/', $password);
    $hasDigit = (bool)preg_match('/[0-9]/', $password);
    $classes = (int)$hasLower + (int)$hasUpper + (int)$hasDigit;
    if ($classes < 3) {
        $errors[] = 'Passwort muss Kleinbuchstaben, Großbuchstaben und Zahlen enthalten.';
    }

    return [
        'valid' => $errors === [],
        'errors' => $errors,
    ];
}

/**
 * @doc-function live_app.includes.auth.auth_login_with_credentials
 * @doc-purpose Meldet einen Benutzer mit Benutzername und Passwort unter Beruecksichtigung der Sperrlogik an.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-param string $username Benutzername.
 * @doc-param string $password Klartextpasswort.
 * @doc-return bool True bei erfolgreicher Anmeldung.
 * @doc-note Bei Fehlschlag werden Fehlversuche gezaehlt; im Setup-Modus ist die Anmeldung deaktiviert.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @param string $username Benutzername.
 * @param string $password Klartextpasswort.
 * @return bool True bei erfolgreicher Anmeldung.
 */
function auth_login_with_credentials(PDO $pdo, string $username, string $password): bool
{
    $username = trim($username);
    if ($username === '' || $password === '') {
        return false;
    }

    $ip = auth_login_client_ip();
    $lockInfo = auth_login_is_locked($ip, $username);
    if ($lockInfo['locked']) {
        // Zu viele Fehlversuche: Account/IP voruebergehend gesperrt.
        return false;
    }

    try {
        if (auth_is_setup_mode($pdo)) {
            return false;
        }
        $stmt = $pdo->prepare('SELECT id, username, password_hash, role FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            // @doc-note SEC-10: Dummy-Verify gegen einen festen Hash, damit unbekannte Benutzer nicht
            //           schneller antworten als bekannte (Schutz vor Timing-basierter User-Enumeration).
            password_verify($password, '$2y$10$WhQYEqX1d2YOedOCGVHvhufQaJpML8aX9auKDa1q/b5QMWTYXLIoW');
            auth_login_record_failure($ip, $username);
            return false;
        }
        if (!password_verify($password, (string)$row['password_hash'])) {
            auth_login_record_failure($ip, $username);
            auth_login_progressive_delay($lockInfo['ip_count']);
            return false;
        }
        session_regenerate_id(true);
        auth_set_session((int)$row['id'], (string)$row['username'], auth_role_normalize((string)($row['role'] ?? '')));
        auth_login_clear_attempts($ip, $username);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * @doc-function live_app.includes.auth.auth_can
 * @doc-purpose Prueft, ob der aktuelle Benutzer die angeforderte Berechtigung besitzt.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-param string $permission Zu pruefende Berechtigung.
 * @doc-return bool True, wenn die Berechtigung erlaubt ist.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @param string $permission Zu pruefende Berechtigung.
 * @return bool True, wenn die Berechtigung erlaubt ist.
 */
function auth_can(PDO $pdo, string $permission): bool
{
    $user = auth_current_user($pdo);
    if (!$user) {
        return false;
    }
    if (($user['role'] ?? '') === 'admin') {
        return true;
    }
    $map = auth_role_permissions();
    $role = (string)($user['role'] ?? '');
    $perms = $map[$role] ?? [];
    if (in_array('*', $perms, true)) {
        return true;
    }
    return in_array($permission, $perms, true);
}

/**
 * @doc-function live_app.includes.auth.auth_verify_token
 * @doc-purpose Verifiziert ein Access-Token und liefert den zugehoerigen Benutzer.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-param string $raw_token Ungehashtes Access-Token.
 * @doc-return array|null Benutzerdaten (user_id, username, role, token_id) oder null, wenn ungueltig/abgelaufen.
 * @doc-note Aktualisiert last_used_at bei gueltigem Token.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @param string $raw_token Ungehashtes Access-Token.
 * @return array|null Benutzerdaten oder null, wenn ungueltig/abgelaufen.
 */
function auth_verify_token(PDO $pdo, string $raw_token): ?array
{
    if ($raw_token === '') {
        return null;
    }
    $hash = hash('sha256', $raw_token);
    try {
        $stmt = $pdo->prepare('SELECT t.id, t.created_by, t.revoked, t.expires_at, u.id AS user_id, u.username, u.role FROM access_tokens t JOIN users u ON u.id = t.created_by WHERE t.token_hash = ? LIMIT 1');
        $stmt->execute([$hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        if (!empty($row['revoked'])) {
            return null;
        }
        if (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) < time()) {
            return null;
        }
        $upd = $pdo->prepare('UPDATE access_tokens SET last_used_at = NOW() WHERE id = ?');
        $upd->execute([(int)$row['id']]);
        return [
            'user_id' => (int)$row['user_id'],
            'username' => (string)$row['username'],
            'role' => (string)$row['role'],
            'token_id' => (int)$row['id'],
        ];
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * @doc-function live_app.includes.auth.auth_require_role
 * @doc-purpose Erzwingt eine Rollenzugehoerigkeit und leitet sonst auf eine Zielseite um.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-param array $roles Erlaubte Rollen.
 * @doc-param string $redirect_to Umleitungsziel bei fehlender Berechtigung.
 * @doc-return void
 * @doc-note Beendet das Skript bei fehlender Berechtigung per exit.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @param array $roles Erlaubte Rollen.
 * @param string $redirect_to Umleitungsziel bei fehlender Berechtigung.
 * @return void
 */
function auth_require_role(PDO $pdo, array $roles, string $redirect_to = 'admin.php'): void
{
    $user = auth_current_user($pdo);
    $role = $user ? (string)($user['role'] ?? '') : '';
    if (!in_array($role, $roles, true)) {
        header('Location: ' . $redirect_to);
        exit;
    }
}

/**
 * @doc-function live_app.includes.auth.auth_require_permission_or_403_json
 * @doc-purpose Erzwingt eine Berechtigung und antwortet sonst mit HTTP 403 als JSON.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-param string $permission Erforderliche Berechtigung.
 * @doc-return void
 * @doc-note Beendet das Skript bei fehlender Berechtigung per exit.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @param string $permission Erforderliche Berechtigung.
 * @return void
 */
function auth_require_permission_or_403_json(PDO $pdo, string $permission): void
{
    if (!auth_can($pdo, $permission)) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Zugriff verweigert.']);
        exit;
    }
}

// @doc-section auth-http-logout
// @doc-purpose Verhindert nach einem expliziten Logout, dass ein vorhandener HTTP-Auth-Header sofort wieder als Anmeldung gewertet wird.
/**
 * @doc-function live_app.includes.auth.auth_http_logout_cookie_name
 * @doc-purpose Liefert den Namen des Cookies, das ein HTTP-Auth-Logout markiert.
 * @doc-return string Cookie-Name.
 *
 * @return string Cookie-Name.
 */
function auth_http_logout_cookie_name(): string
{
    return 'admin_http_logout';
}

/**
 * @doc-function live_app.includes.auth.auth_cookie_is_secure
 * @doc-purpose Erkennt, ob die aktuelle Verbindung ueber HTTPS laeuft.
 * @doc-return bool True, wenn das Cookie als secure gesetzt werden soll.
 *
 * @return bool True, wenn die Verbindung HTTPS nutzt.
 */
function auth_cookie_is_secure(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
}

/**
 * @doc-function live_app.includes.auth.auth_mark_http_logout
 * @doc-purpose Setzt ein Cookie, das einen expliziten HTTP-Auth-Logout markiert.
 * @doc-return void
 * @doc-note Das Cookie ist HttpOnly, SameSite=Strict und bei HTTPS secure.
 *
 * @return void
 */
function auth_mark_http_logout(): void
{
    setcookie(auth_http_logout_cookie_name(), '1', [
        'expires' => time() + 3600,
        'path' => '/',
        'secure' => auth_cookie_is_secure(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    $_COOKIE[auth_http_logout_cookie_name()] = '1';
}

/**
 * @doc-function live_app.includes.auth.auth_clear_http_logout
 * @doc-purpose Entfernt das HTTP-Auth-Logout-Cookie.
 * @doc-return void
 *
 * @return void
 */
function auth_clear_http_logout(): void
{
    setcookie(auth_http_logout_cookie_name(), '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => auth_cookie_is_secure(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    unset($_COOKIE[auth_http_logout_cookie_name()]);
}

/**
 * @doc-function live_app.includes.auth.auth_http_logout_requested
 * @doc-purpose Prueft, ob ein HTTP-Auth-Logout angefordert wurde.
 * @doc-return bool True, wenn das Logout-Cookie gesetzt ist.
 *
 * @return bool True, wenn das Logout-Cookie gesetzt ist.
 */
function auth_http_logout_requested(): bool
{
    return isset($_COOKIE[auth_http_logout_cookie_name()]) && $_COOKIE[auth_http_logout_cookie_name()] === '1';
}
