<?php
/**
 * @doc-file
 * @doc-id live_app.scripts.create_admin
 * @doc-kind script
 * @doc-purpose Legt einen Admin-Benutzer fuer den Initialbetrieb oder Notfall an.
 * @doc-entry CLI-Aufruf durch Administratoren.
 * @doc-input Benutzername, optionale Rolle (argv), interaktiv eingegebenes Passwort, Datenbank und Konfiguration.
 * @doc-output Angelegter Admin-Benutzer oder Fehlermeldung.
 * @doc-side-effects Schreibt Benutzerdaten in die Datenbank.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    echo 'Not Found';
    exit;
}

require_once dirname(__DIR__) . '/includes/db_connect.php';
require_once dirname(__DIR__) . '/includes/functions.php';

/**
 * @doc-function live_app.scripts.create_admin.create_admin_read_password
 * @doc-purpose Liest ein Passwort interaktiv von der Standardeingabe und verbirgt es nach Moeglichkeit.
 * @doc-return string Eingegebenes Passwort ohne Zeilenumbruch.
 * @doc-note SEC-13: Das Passwort wird nicht mehr als Prozessargument uebergeben (sonst in Prozessliste und
 *           Shell-Historie sichtbar). Auf POSIX-Systemen wird die Terminalanzeige per `stty -echo` unterdrueckt.
 *
 * @return string Eingegebenes Passwort ohne Zeilenumbruch.
 */
function create_admin_read_password(): string
{
    $hidden = false;
    if (DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec')) {
        @shell_exec('stty -echo 2>/dev/null');
        $hidden = true;
    }

    $line = fgets(STDIN);

    if ($hidden) {
        @shell_exec('stty echo 2>/dev/null');
    }

    return $line === false ? '' : rtrim((string)$line, "\r\n");
}

$username = isset($argv[1]) ? trim((string)$argv[1]) : '';
$role = isset($argv[2]) ? trim((string)$argv[2]) : 'admin';
$allowedRoles = ['admin', 'cashier', 'orga', 'viewer'];

if ($username === '') {
    fwrite(STDERR, "Verwendung: php scripts/create_admin.php <benutzername> [rolle]\n");
    fwrite(STDERR, "Das Passwort wird interaktiv abgefragt.\n");
    exit(1);
}

if (!in_array($role, $allowedRoles, true)) {
    fwrite(STDERR, "Ungültige Rolle. Erlaubt: " . implode(', ', $allowedRoles) . "\n");
    exit(1);
}

// @doc-note SEC-13: Passwort interaktiv einlesen statt per argv; verhindert Leak über Prozessliste/History.
fwrite(STDOUT, "Passwort für '{$username}': ");
$password = create_admin_read_password();
fwrite(STDOUT, "\n");

if ($password === '') {
    fwrite(STDERR, "Passwort darf nicht leer sein.\n");
    exit(1);
}

// @doc-note N-04: Dieselbe Passwortrichtlinie wie im Web (auth_password_validate), damit per CLI
//           angelegte Konten nicht schwaecher sind als ueber die Admin-Oberflaeche erstellte.
$pwCheck = auth_password_validate($password);
if (!$pwCheck['valid']) {
    fwrite(STDERR, "Passwort zu schwach: " . implode(' ', $pwCheck['errors']) . "\n");
    exit(1);
}

try {
    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    if ($stmt->fetchColumn()) {
        fwrite(STDERR, "Benutzer existiert bereits: {$username}\n");
        exit(1);
    }

    $insert = $pdo->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)');
    // @doc-note SEC-13: Zentrale Hashing-Funktion (bevorzugt ARGON2ID) verwenden.
    $insert->execute([$username, auth_password_hash($password), $role]);

    fwrite(STDOUT, "Benutzer angelegt: {$username} ({$role})\n");
} catch (Throwable $e) {
    fwrite(STDERR, "Benutzer konnte nicht angelegt werden: " . $e->getMessage() . "\n");
    exit(1);
}
