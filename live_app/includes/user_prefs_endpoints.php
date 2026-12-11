<?php
/**
 * @doc-file
 * @doc-id live_app.includes.user_prefs_endpoints
 * @doc-kind helper-module
 * @doc-purpose Buendelt die servergespeicherten Profil- und Anzeigeeinstellungen eines Benutzers
 *             (Theme, Akzentfarbe, Sprache, Bugreport-Mail-Schalter) in einer validierten JSON-Struktur
 *             und stellt Laden, Speichern mit Versionspruefung (Konflikt-Schutz) sowie die Ausgabe als
 *             Dateninsel fuer HTML-Seiten bereit.
 * @doc-entry Wird ueber functions.php eingebunden; der AJAX-Handler laeuft in admin.php.
 * @doc-input PDO-Verbindung, angemeldeter Benutzer, POST-Parameter und CSRF-Token.
 * @doc-output Validierte Einstellungen (Array), HTML-Dateninsel oder JSON-Antwort des AJAX-Handlers.
 * @doc-side-effects Liest und schreibt user_preferences (prefs_json, prefs_version).
 */
declare(strict_types=1);

/**
 * Liefert das Whitelist-Schema aller servergespeicherten Profil-Einstellungen.
 *
 * @doc-function live_app.includes.user_prefs_endpoints.user_prefs_schema
 * @doc-purpose Definiert als Single Source of Truth, welche Einstellungen servergespeichert werden duerfen
 *           und welche Werte jeweils gueltig sind. Nur hier gelistete Schluessel werden akzeptiert.
 * @doc-return array<string,array<string,mixed>> Schema mit Typ, erlaubten Werten und Standardwert.
 *
 * @return array<string,array<string,mixed>>
 */
function user_prefs_schema(): array
{
    return [
        'theme' => ['type' => 'enum', 'values' => ['light', 'dark'], 'default' => 'light'],
        'accent' => ['type' => 'enum', 'values' => ['rot', 'blau', 'gelb'], 'default' => 'rot'],
        'language' => ['type' => 'enum', 'values' => ['de', 'en'], 'default' => 'de'],
        'bug_report_email' => ['type' => 'bool', 'default' => true],
    ];
}

/**
 * Erzeugt die Standardbelegung aller Profil-Einstellungen.
 *
 * @doc-function live_app.includes.user_prefs_endpoints.user_prefs_defaults
 * @doc-purpose Liefert die sicheren Standardwerte, wenn fuer einen Benutzer noch nichts gespeichert ist.
 * @doc-return array<string,mixed> Standardwerte je Schluessel.
 *
 * @return array<string,mixed>
 */
function user_prefs_defaults(): array
{
    $defaults = [];
    foreach (user_prefs_schema() as $key => $definition) {
        $defaults[$key] = $definition['default'];
    }
    return $defaults;
}

/**
 * Filtert und validiert beliebige Eingabewerte gegen das Whitelist-Schema.
 *
 * @doc-function live_app.includes.user_prefs_endpoints.user_prefs_normalize
 * @doc-purpose Stellt sicher, dass nur erlaubte Schluessel und gueltige Werte gespeichert werden
 *           (Defense-in-Depth gegen manipulierte oder veraltete Clients).
 * @doc-param array<string,mixed> $raw Rohe Eingabewerte.
 * @doc-return array<string,mixed> Bereinigte Einstellungen (nur erlaubte Schluessel).
 *
 * @param array<string,mixed> $raw Rohe Eingabewerte.
 * @return array<string,mixed> Bereinigte Einstellungen.
 */
function user_prefs_normalize(array $raw): array
{
    $clean = [];
    foreach (user_prefs_schema() as $key => $definition) {
        if (!array_key_exists($key, $raw)) {
            continue;
        }
        $value = $raw[$key];
        if ($definition['type'] === 'enum') {
            if (is_string($value) && in_array($value, $definition['values'], true)) {
                $clean[$key] = $value;
            }
            continue;
        }
        if ($definition['type'] === 'bool') {
            if (is_bool($value)) {
                $clean[$key] = $value;
            } elseif (is_string($value) || is_int($value)) {
                $clean[$key] = in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
            }
        }
    }
    return $clean;
}

/**
 * Dekodiert eine gespeicherte JSON-Struktur tolerant.
 *
 * @doc-function live_app.includes.user_prefs_endpoints.user_prefs_decode
 * @doc-purpose Wandelt gespeichertes prefs_json in ein bereinigtes Array um; ungueltige Daten ergeben [].
 * @doc-param string|null $json Roh-JSON aus der Datenbank.
 * @doc-return array<string,mixed> Bereinigte Einstellungen.
 *
 * @param string|null $json Roh-JSON aus der Datenbank.
 * @return array<string,mixed> Bereinigte Einstellungen.
 */
function user_prefs_decode(?string $json): array
{
    if ($json === null || $json === '') {
        return [];
    }
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        return [];
    }
    return user_prefs_normalize($decoded);
}

/**
 * Laedt die Profil-Einstellungen samt Versionsstand eines Benutzers.
 *
 * @doc-function live_app.includes.user_prefs_endpoints.user_prefs_load
 * @doc-purpose Liefert die Einstellungen und die aktuelle Sync-Version. Mit $withDefaults werden fehlende
 *           Schluessel mit den Standardwerten aufgefuellt; ohne werden nur explizit gespeicherte Werte
 *           zurueckgegeben. Die Dateninsel nutzt bewusst nur explizite Werte, damit ungesetzte
 *           Einstellungen im Frontend auf System-/LocalStorage-Werte zurueckfallen koennen.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param int $userId Benutzer-ID.
 * @doc-param bool $withDefaults Fehlende Schluessel mit den Standardwerten auffuellen.
 * @doc-return array{prefs:array<string,mixed>,version:int} Einstellungen und Version.
 * @doc-side-effects Liest user_preferences; Fehler werden nur protokolliert.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param int $userId Benutzer-ID.
 * @param bool $withDefaults Fehlende Schluessel mit Standardwerten auffuellen.
 * @return array{prefs:array<string,mixed>,version:int}
 */
function user_prefs_load(PDO $pdo, int $userId, bool $withDefaults = true): array
{
    $result = ['prefs' => $withDefaults ? user_prefs_defaults() : [], 'version' => 0];
    if ($userId <= 0) {
        return $result;
    }
    try {
        $stmt = $pdo->prepare('SELECT prefs_json, prefs_version FROM user_preferences WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $result['prefs'] = array_merge($result['prefs'], user_prefs_decode(isset($row['prefs_json']) ? (string)$row['prefs_json'] : null));
            $result['version'] = (int)($row['prefs_version'] ?? 0);
        }
    } catch (Throwable $e) {
        app_log_error('Benutzer-Einstellungen konnten nicht geladen werden: ' . $e->getMessage());
    }
    return $result;
}

/**
 * Erzeugt die CSP-konforme JSON-Dateninsel mit den Einstellungen des Benutzers.
 *
 * @doc-function live_app.includes.user_prefs_endpoints.user_prefs_island_html
 * @doc-purpose Rendert die servergespeicherten Einstellungen als nicht-ausfuehrbares JSON in die Seite,
 *           damit das Frontend sie ohne zusaetzlichen HTTP-Request und ohne Flackern anwenden kann.
 *           Es werden nur explizit gespeicherte Werte ausgegeben (keine Standardwerte), damit Theme,
 *           Akzent und Sprache bei nie gespeicherten Profilen auf System-/LocalStorage-Werte zurueckfallen.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array<string,mixed>|null $currentUser Angemeldeter Benutzer oder null.
 * @doc-return string Fertiges <script type="application/json">-Element oder Leerstring (nicht angemeldet).
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array<string,mixed>|null $currentUser Angemeldeter Benutzer oder null.
 * @return string Dateninsel oder Leerstring.
 */
function user_prefs_island_html(PDO $pdo, ?array $currentUser): string
{
    if ($currentUser === null) {
        return '';
    }
    $state = user_prefs_load($pdo, (int)($currentUser['id'] ?? 0), false);
    $payload = [
        'userId' => (int)($currentUser['id'] ?? 0),
        'version' => $state['version'],
        'prefs' => $state['prefs'],
    ];
    $json = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    if ($json === false) {
        return '';
    }
    // @doc-note JSON_HEX_TAG verhindert ein vorzeitiges </script>; die Insle ist reine Daten, kein Code.
    return '<script type="application/json" id="user_prefs">' . $json . '</script>';
}

/**
 * Ermittelt die angeforderte Einstellungs-Aktion so, dass bei POST der Body Vorrang hat.
 *
 * @doc-function live_app.includes.user_prefs_endpoints.user_prefs_current_ajax_action
 * @doc-purpose Bestimmt den Aktionsnamen fuer den AJAX-Handler unabhaengig vom Transportweg.
 * @doc-return string Getrimmter Aktionsname oder Leerstring.
 *
 * @return string Getrimmter Aktionsname oder Leerstring.
 */
function user_prefs_current_ajax_action(): string
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['ajax_action']) && is_string($_POST['ajax_action'])) {
        return trim($_POST['ajax_action']);
    }
    if (isset($_GET['ajax_action']) && is_string($_GET['ajax_action'])) {
        return trim($_GET['ajax_action']);
    }
    return '';
}

/**
 * Verarbeitet das Speichern der Profil-Einstellungen inklusive Konfliktpruefung.
 *
 * @doc-function live_app.includes.user_prefs_endpoints.user_prefs_handle_ajax
 * @doc-purpose Speichert die uebergebenen Einstellungen nur, wenn die uebermittelte Basisversion dem
 *           Serverstand entspricht. Bei Abweichung (anderes Geraet) antwortet der Endpunkt mit HTTP 409
 *           und dem aktuellen Serverstand, damit kein stiller Datenverlust entsteht.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array<string,mixed> $currentUser Angemeldeter Benutzer (id, username, role).
 * @doc-return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 * @doc-throws PDOException Wird intern abgefangen und als JSON-Fehler ausgegeben.
 * @doc-note Deny-by-Default: Im Setup-Modus (id = -1) wird nichts persistiert, die Oberflaeche bleibt bedienbar.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array<string,mixed> $currentUser Angemeldeter Benutzer.
 * @return bool True, wenn behandelt.
 */
function user_prefs_handle_ajax(PDO $pdo, array $currentUser): bool
{
    if (user_prefs_current_ajax_action() !== 'prefs_save') {
        return false;
    }

    app_require_post();

    $userId = (int)($currentUser['id'] ?? 0);
    if ($userId <= 0) {
        app_json_response(['success' => true, 'prefs' => user_prefs_defaults(), 'version' => 0]);
    }

    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
    }

    $rawJson = (string)($_POST['prefs'] ?? '');
    if (strlen($rawJson) > 4096) {
        app_json_response(['success' => false, 'error' => 'Einstellungen zu groß.'], 413);
    }
    $decoded = json_decode($rawJson, true);
    if (!is_array($decoded)) {
        app_json_response(['success' => false, 'error' => 'Ungültige Einstellungsdaten.'], 400);
    }
    $prefs = user_prefs_normalize($decoded);
    $baseVersion = (int)($_POST['base_version'] ?? -1);

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT prefs_version FROM user_preferences WHERE user_id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $stored = $stmt->fetchColumn();
        $currentVersion = ($stored === false) ? 0 : (int)$stored;

        if ($baseVersion >= 0 && $baseVersion !== $currentVersion) {
            $pdo->rollBack();
            $server = user_prefs_load($pdo, $userId, false);
            app_json_response([
                'success' => false,
                'conflict' => true,
                'error' => 'Diese Einstellungen wurden auf einem anderen Gerät geändert.',
                'prefs' => $server['prefs'],
                'version' => $server['version'],
            ], 409);
        }

        $newVersion = $currentVersion + 1;
        $upsert = $pdo->prepare(
            'INSERT INTO user_preferences (user_id, prefs_json, prefs_version) VALUES (:uid, :json, :ver)
             ON DUPLICATE KEY UPDATE prefs_json = VALUES(prefs_json), prefs_version = VALUES(prefs_version)'
        );
        $upsert->execute([
            ':uid' => $userId,
            ':json' => (string)json_encode($prefs, JSON_UNESCAPED_UNICODE),
            ':ver' => $newVersion,
        ]);
        $pdo->commit();
        app_json_response(['success' => true, 'prefs' => $prefs, 'version' => $newVersion]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log_error('Benutzer-Einstellungen konnten nicht gespeichert werden: ' . $e->getMessage());
        app_json_response(['success' => false, 'error' => 'Einstellungen konnten nicht gespeichert werden.'], 500);
    }
}

/**
 * Aktualisiert einen einzelnen Profil-Schluessel, ohne die uebrigen Werte zu veraendern.
 *
 * @doc-function live_app.includes.user_prefs_endpoints.user_prefs_update_key
 * @doc-purpose Erlaubt es Modulen (z. B. dem Bugreport), genau eine persoenliche Einstellung zu persistieren,
 *           ohne die vollstaendige Prefs-Struktur des Clients zu kennen. Der Versionszaehler wird dabei
 *           erhoeht, damit andere Geraete den neuen Stand uebernehmen.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param int $userId Benutzer-ID.
 * @doc-param string $key Schluessel aus dem Whitelist-Schema.
 * @doc-param mixed $value Neuer Wert.
 * @doc-return bool True bei erfolgreichem Schreiben.
 * @doc-side-effects Schreibt user_preferences (prefs_json, prefs_version) atomar per Upsert.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param int $userId Benutzer-ID.
 * @param string $key Schluessel aus dem Schema.
 * @param mixed $value Neuer Wert.
 * @return bool True bei Erfolg.
 */
function user_prefs_update_key(PDO $pdo, int $userId, string $key, mixed $value): bool
{
    if ($userId <= 0) {
        return false;
    }
    $schema = user_prefs_schema();
    if (!isset($schema[$key])) {
        return false;
    }
    $normalized = user_prefs_normalize([$key => $value]);
    if (!array_key_exists($key, $normalized)) {
        return false;
    }

    try {
        // @doc-note Nur explizit gespeicherte Werte uebernehmen (plus den geaenderten Schluessel),
        //           damit Standardwerte die Tabelle nicht fuellen und die Dateninsel schlank bleibt.
        $state = user_prefs_load($pdo, $userId, false);
        $prefs = array_merge($state['prefs'], [$key => $normalized[$key]]);
        $stmt = $pdo->prepare(
            'INSERT INTO user_preferences (user_id, prefs_json, prefs_version) VALUES (:uid, :json, :ver)
             ON DUPLICATE KEY UPDATE prefs_json = VALUES(prefs_json), prefs_version = VALUES(prefs_version)'
        );
        $stmt->execute([
            ':uid' => $userId,
            ':json' => (string)json_encode($prefs, JSON_UNESCAPED_UNICODE),
            ':ver' => $state['version'] + 1,
        ]);
        return true;
    } catch (Throwable $e) {
        app_log_error('Benutzer-Einstellung konnte nicht aktualisiert werden: ' . $e->getMessage());
        return false;
    }
}
