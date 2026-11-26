<?php
/**
 * @doc-file
 * @doc-id live_app.includes.admin_webauthn_endpoints
 * @doc-kind helper-module
 * @doc-purpose Kapselt die WebAuthn-JSON-Endpunkte der Admin-Oberflaeche (biometrische Anmeldung und
 *             Schluesselregistrierung) ausserhalb des grossen Seitencontrollers.
 * @doc-entry Aufruf aus `admin.php` jeweils vor der weiteren Controller-Logik.
 * @doc-input PDO-Verbindung, aktueller Benutzer (null im ausgeloggten Zustand), POST-Daten und CSRF-Token.
 * @doc-output JSON-Antworten fuer Login-Challenge/-Verifikation sowie Registrierungs-Challenge/-Abschluss.
 * @doc-side-effects Setzt und entnimmt WeBAuthn-Challenges in der Session, schreibt Credentials und
 *                  regeneriert bei erfolgreichem Login die Session.
 * @doc-note ARCH-01: Ausgelagert aus admin.php. Antworten laufen ausschliesslich ueber den zentralen
 *           Helper app_json_response(); es gibt bewusst keinen lokalen json_response-Wrapper.
 * @doc-note Die Login-Endpunkte greifen nur im ausgeloggten, die Registrierungs-Endpunkte nur im
 *           eingeloggten Zustand; entsprechende Kombinationen liefern false an den Aufrufer.
 */
declare(strict_types=1);

/**
 * Ermittelt die angeforderte WebAuthn-Aktion aus dem POST-Body.
 *
 * @doc-function live_app.includes.admin_webauthn_endpoints.admin_webauthn_current_action
 * @doc-purpose Liest den Aktionsnamen aus $_POST['webauthn_action'] (Login- und Registrierungspfade nutzen diesen Parameter).
 * @doc-return string Getrimmter Aktionsname oder Leerstring.
 * @doc-note Der Parameter heisst bewusst webauthn_action und nicht ajax_action, damit die allgemeine
 *           AJAX-Sperre fuer ausgeloggte Nutzer nicht greift.
 *
 * @return string Getrimmter Aktionsname oder Leerstring.
 */
function admin_webauthn_current_action(): string
{
    if (isset($_POST['webauthn_action']) && is_string($_POST['webauthn_action'])) {
        return trim($_POST['webauthn_action']);
    }
    return '';
}

/**
 * Verarbeitet WebAuthn-Aktionen (Login und Registrierung) und beendet die Anfrage bei behandelter Aktion.
 *
 * @doc-function live_app.includes.admin_webauthn_endpoints.admin_handle_webauthn_ajax
 * @doc-purpose Bedient Anmelde-Challenge/-Verifikation sowie Registrierungs-Challenge/-Abschluss inklusive
 *             CSRF-, Lockout- und Challenge-Ablaufpruefung.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param ?array $currentUser Angemeldeter Benutzer mit Rolle oder null, wenn nicht angemeldet.
 * @doc-return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 * @doc-throws Keine, technische Fehler werden protokolliert und als generische JSON-Antwort beantwortet.
 * @doc-note Unbekannte Aktionen sowie Zustands-Kombinationen (Login bei bestehender Anmeldung bzw.
 *           Registrierung ohne Anmeldung) liefern false, damit der Aufrufer normal weiterarbeiten kann.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param ?array $currentUser Angemeldeter Benutzer mit Rolle oder null, wenn nicht angemeldet.
 * @return bool True, wenn die Aktion behandelt wurde (Antwort gesendet), sonst false.
 */
function admin_handle_webauthn_ajax(PDO $pdo, ?array $currentUser): bool
{
    $action = admin_webauthn_current_action();
    $loginActions = ['login_challenge', 'login'];
    $registerActions = ['register_challenge', 'register'];
    if (!in_array($action, array_merge($loginActions, $registerActions), true)) {
        return false;
    }

    $isLoggedIn = $currentUser !== null;
    // @doc-note Login nur im ausgeloggten, Registrierung nur im eingeloggten Zustand verarbeiten.
    if ($isLoggedIn && in_array($action, $loginActions, true)) {
        return false;
    }
    if (!$isLoggedIn && in_array($action, $registerActions, true)) {
        return false;
    }

    // @doc-note N-06: Alle WebAuthn-Aktionen sind POST-basiert; die Methode wird zentral vor den
    //           CSRF-Pruefungen erzwungen. Der fruehere Duplikat-Header entfaellt (app_json_response setzt ihn).
    app_require_post();

    if ($action === 'login_challenge') {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.'], 403);
            return true;
        }
        $username = trim((string)($_POST['username'] ?? ''));
        if ($username === '') {
            app_json_response(['success' => false, 'error' => 'Benutzername erforderlich.'], 400);
            return true;
        }
        // @doc-note Brute-Force-Schutz: derselbe Lockout wie beim Passwort-Login greift auch fuer Biometrie.
        $ip = auth_login_client_ip();
        $lockInfo = auth_login_is_locked($ip, $username);
        if ($lockInfo['locked']) {
            app_json_response(['success' => false, 'error' => 'Zu viele Fehlversuche. Bitte später erneut versuchen.'], 429);
            return true;
        }
        try {
            $stmt = $pdo->prepare('SELECT u.id, u.username, u.role, w.credential_id FROM users u JOIN webauthn_credentials w ON w.user_id = u.id WHERE u.username = ?');
            $stmt->execute([$username]);
            $creds = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($creds) === 0) {
                // @doc-note Fehlversuch zaehlen und neutral antworten, um User-Enumeration zu erschweren.
                auth_login_record_failure($ip, $username);
                app_json_response(['success' => false, 'error' => 'Biometrische Anmeldung ist für diesen Benutzer nicht verfügbar.'], 400);
                return true;
            }
            $challenge = webauthn_generate_challenge();
            // @doc-note SEC-03: Challenge an Benutzer und Ablaufzeit (120 s) binden.
            $_SESSION['webauthn_login_challenge'] = [
                'value' => $challenge,
                'user_id' => (int)$creds[0]['id'],
                'expires' => time() + 120,
            ];
            $allowed = [];
            foreach ($creds as $c) {
                $allowed[] = [
                    'type' => 'public-key',
                    'id' => (string)$c['credential_id'],
                ];
            }
            app_json_response([
                'success' => true,
                'challenge' => $challenge,
                'rpId' => webauthn_rp_id(),
                'allowCredentials' => $allowed,
                'userVerification' => 'preferred',
            ]);
        } catch (Throwable $e) {
            app_log_error('WebAuthn-Login-Challenge fehlgeschlagen: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Fehler beim Laden der Anmeldedaten.'], 500);
        }
        return true;
    }

    if ($action === 'login') {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.'], 403);
            return true;
        }
        // @doc-note SEC-03: Challenge ist an Benutzer und Ablaufzeit gebunden und wird einmalig entnommen.
        $challengeData = $_SESSION['webauthn_login_challenge'] ?? null;
        unset($_SESSION['webauthn_login_challenge']);
        $challenge = is_array($challengeData) ? (string)($challengeData['value'] ?? '') : '';
        $challengeUserId = is_array($challengeData) ? (int)($challengeData['user_id'] ?? 0) : 0;
        $challengeExpires = is_array($challengeData) ? (int)($challengeData['expires'] ?? 0) : 0;
        $credId = (string)($_POST['credential_id'] ?? '');
        $clientDataJSON = webauthn_base64url_decode((string)($_POST['client_data_json'] ?? ''));
        $authenticatorData = webauthn_base64url_decode((string)($_POST['authenticator_data'] ?? ''));
        $signature = webauthn_base64url_decode((string)($_POST['signature'] ?? ''));
        if ($challenge === '' || $challengeExpires < time() || $credId === '' || $clientDataJSON === '' || $authenticatorData === '' || $signature === '') {
            app_json_response(['success' => false, 'error' => 'Unvollständige oder abgelaufene Anmeldedaten.'], 400);
            return true;
        }
        try {
            $stmt = $pdo->prepare('SELECT w.public_key, w.sign_count, w.id AS cred_id, u.id AS user_id, u.username, u.role FROM webauthn_credentials w JOIN users u ON u.id = w.user_id WHERE w.credential_id = ? LIMIT 1');
            $stmt->execute([$credId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || $challengeUserId <= 0 || (int)$row['user_id'] !== $challengeUserId) {
                app_json_response(['success' => false, 'error' => 'Anmeldedaten nicht gefunden.'], 404);
                return true;
            }
            // @doc-note Lockout greift auch hier, damit die Signaturpruefung nicht umgangen werden kann.
            $ip = auth_login_client_ip();
            $username = (string)($row['username'] ?? '');
            $lockInfo = auth_login_is_locked($ip, $username);
            if ($lockInfo['locked']) {
                app_json_response(['success' => false, 'error' => 'Zu viele Fehlversuche. Bitte später erneut versuchen.'], 429);
                return true;
            }
            // @doc-note SEC-03: Signaturzaehler des Credentials wird geprueft und bei Erfolg fortgeschrieben.
            $newSignCount = null;
            $valid = webauthn_verify_authentication($credId, $clientDataJSON, $authenticatorData, $signature, (string)$row['public_key'], $challenge, (int)($row['sign_count'] ?? 0), $newSignCount);
            if (!$valid) {
                // @doc-note Fehlversuche werden wie beim Passwort-Login aufgezeichnet.
                auth_login_record_failure($ip, $username);
                app_json_response(['success' => false, 'error' => 'Biometrische Anmeldung fehlgeschlagen.'], 400);
                return true;
            }
            $upd = $pdo->prepare('UPDATE webauthn_credentials SET last_used_at = NOW(), sign_count = ? WHERE id = ?');
            $upd->execute([(int)($newSignCount ?? 0), (int)$row['cred_id']]);
            // @doc-note Session-Fixation vermeiden: neue Session-ID wie beim Passwort-Login.
            session_regenerate_id(true);
            auth_set_session((int)$row['user_id'], (string)$row['username'], (string)$row['role']);
            auth_login_clear_attempts($ip, $username);
            app_json_response(['success' => true, 'redirect' => 'admin.php']);
        } catch (Throwable $e) {
            app_log_error('WebAuthn-Anmeldung fehlgeschlagen: ' . $e->getMessage());
            app_json_response(['success' => false, 'error' => 'Fehler bei der biometrischen Anmeldung.'], 500);
        }
        return true;
    }

    if ($action === 'register_challenge') {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.'], 403);
            return true;
        }
        $uid = (int)($currentUser['id'] ?? 0);
        if ($uid <= 0) {
            app_json_response(['success' => false, 'error' => 'Nicht verfügbar für diesen Login-Typ.'], 400);
            return true;
        }
        $challenge = webauthn_generate_challenge();
        // @doc-note SEC-03: Registrierungs-Challenge an Benutzer und Ablaufzeit (120 s) binden.
        $_SESSION['webauthn_register_challenge'] = [
            'value' => $challenge,
            'user_id' => $uid,
            'expires' => time() + 120,
        ];
        $rpId = webauthn_rp_id();
        $userId = bin2hex(pack('N', $uid));
        app_json_response([
            'success' => true,
            'challenge' => $challenge,
            'rp' => ['name' => EVENT_NAME, 'id' => $rpId],
            'user' => [
                'id' => $userId,
                'name' => (string)($currentUser['username'] ?? ''),
                'displayName' => (string)($currentUser['username'] ?? ''),
            ],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7]],
            'authenticatorSelection' => ['authenticatorAttachment' => 'platform', 'userVerification' => 'preferred'],
            'timeout' => 60000,
            'attestation' => 'none',
        ]);
        return true;
    }

    // @doc-note Verbleibende Aktion: register (Schluesselregistrierung des angemeldeten Benutzers).
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        app_json_response(['success' => false, 'error' => 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.'], 403);
        return true;
    }
    // @doc-note SEC-03: Challenge ist an Benutzer und Ablaufzeit gebunden und wird einmalig entnommen.
    $challengeData = $_SESSION['webauthn_register_challenge'] ?? null;
    unset($_SESSION['webauthn_register_challenge']);
    $challenge = is_array($challengeData) ? (string)($challengeData['value'] ?? '') : '';
    $challengeUserId = is_array($challengeData) ? (int)($challengeData['user_id'] ?? 0) : 0;
    $challengeExpires = is_array($challengeData) ? (int)($challengeData['expires'] ?? 0) : 0;
    $clientDataJSON = webauthn_base64url_decode((string)($_POST['client_data_json'] ?? ''));
    $attestationObject = webauthn_base64url_decode((string)($_POST['attestation_object'] ?? ''));
    $name = trim((string)($_POST['credential_name'] ?? ''));
    $uid = (int)($currentUser['id'] ?? 0);
    if ($uid <= 0) {
        app_json_response(['success' => false, 'error' => 'Nicht verfügbar für diesen Login-Typ.'], 400);
        return true;
    }
    if ($challenge === '' || $challengeExpires < time() || $challengeUserId !== $uid || $clientDataJSON === '' || $attestationObject === '') {
        app_json_response(['success' => false, 'error' => 'Unvollständige oder abgelaufene Registrierungsdaten.'], 400);
        return true;
    }
    $result = webauthn_verify_registration($clientDataJSON, $attestationObject, $challenge);
    if (!$result) {
        app_json_response(['success' => false, 'error' => 'Registrierung fehlgeschlagen.'], 500);
        return true;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO webauthn_credentials (user_id, credential_id, public_key, name, sign_count) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$uid, $result['credential_id'], $result['public_key'], $name !== '' ? $name : 'Biometrischer Schlüssel', (int)($result['sign_count'] ?? 0)]);
        app_json_response(['success' => true, 'message' => 'Biometrischer Schlüssel wurde registriert.']);
    } catch (Throwable $e) {
        app_log_error('WebAuthn-Registrierung fehlgeschlagen: ' . $e->getMessage());
        app_json_response(['success' => false, 'error' => 'Schlüssel konnte nicht gespeichert werden.'], 500);
    }
    return true;
}
