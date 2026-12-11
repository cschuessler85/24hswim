<?php
/**
 * @doc-file
 * @doc-id live_app.admin
 * @doc-kind page-controller
 * @doc-purpose Steuert die interne Admin-Oberflaeche, Formularaktionen und AJAX-Endpunkte fuer Teilnehmer, Teams und Auditdaten.
 * @doc-entry HTTP-Aufruf durch berechtigte Benutzer oder AJAX-Clients.
 * @doc-input Session, Berechtigungen, Formulareingaben, CSRF-Token und Datenbank.
 * @doc-output HTML der Admin-Seite oder JSON-Antworten fuer Einzelaktionen.
 * @doc-side-effects Liest und schreibt Datenbankeintraege, Sessionstatus und HTTP-Antworten.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/admin_audit_endpoints.php';
require_once __DIR__ . '/includes/admin_cashier_endpoints.php';
require_once __DIR__ . '/includes/admin_participant_endpoints.php';
require_once __DIR__ . '/includes/admin_team_endpoints.php';
require_once __DIR__ . '/includes/admin_webauthn_endpoints.php';
require_once __DIR__ . '/includes/admin_devops_endpoints.php';
require_once __DIR__ . '/includes/admin_settings_endpoints.php';
require_once __DIR__ . '/includes/bug_report_endpoints.php';

// @doc-section logout-and-entry
// @doc-purpose Behandelt fruehe Admin-Einstiege wie Logout, bevor weitere Controller-Logik ausgefuehrt wird.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'logout') {
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        header('Location: admin.php');
        exit;
    }
    auth_mark_http_logout();
    auth_clear_session();
    header('Location: admin.php?logout=1');
    exit;
}

$users_enabled = auth_users_enabled($pdo);
$login_error = '';
$login_notice = '';

$cash_error = '';
$cash_success = '';
$cash_row = null;
$user_error = '';
$user_success = '';
$profile_error = '';
$profile_success = '';
$participant_error = '';
$participant_success = '';
$team_error = '';
$team_success = '';
$setup_mode = auth_is_setup_mode($pdo);
$allow_setup_password = auth_allow_setup_password($pdo);
$current_user = auth_current_user($pdo);
$is_logged_in = $current_user !== null;
$basic_auth_user = auth_http_user();
$basic_auth_detected = $basic_auth_user !== null;
// @doc-note Benutzerbezogenes Oeffnungsverhalten fuer Unterseiten (F1=B, serverseitig gespeichert).
$current_open_mode = $is_logged_in ? admin_get_user_open_mode($pdo, (int)($current_user['id'] ?? 0)) : 'inline';

$login_mode_label = 'Benutzer-Login';
$login_mode_message = 'Login ist nur per Benutzername/Passwort möglich.';
$login_mode_alert_class = 'alert';
if ($users_enabled && !$setup_mode) {
    $login_mode_label = 'DB‑Login';
    $login_mode_message = 'Login ist per Benutzername/Passwort möglich.';
    $login_mode_alert_class = 'alert';
} elseif ($setup_mode) {
    $login_mode_label = 'Setup';
    $login_mode_message = 'Es sind keine Nutzer angelegt. Lege den ersten Admin per CLI an: php scripts/create_admin.php <benutzername> admin (das Passwort wird interaktiv abgefragt)';
    $login_mode_alert_class = 'alert alert-error no-autohide';
} elseif ($users_enabled && $allow_setup_password) {
    $login_mode_label = 'Recovery';
    $login_mode_message = 'Recovery per Setup‑Passwort ist aktiviert. Nach dem Anlegen eines Admins ALLOW_SETUP_PASSWORD wieder auf 0 setzen.';
    $login_mode_alert_class = 'alert alert-error no-autohide';
} elseif (!$users_enabled && $allow_setup_password) {
    $login_mode_label = 'Setup';
    $login_mode_message = 'Nutzerverwaltung ist nicht verfügbar. Prüfe Datenbank und Migrationen.';
    $login_mode_alert_class = 'alert alert-error no-autohide';
}
if (isset($_GET['logout']) && (string)$_GET['logout'] === '1') {
    $login_notice = 'Du wurdest abgemeldet.';
    if ($basic_auth_detected) {
        $login_mode_message = 'Ein erkannter Basic-Auth-Header wird nach dem Logout für diese Browser-Sitzung ignoriert, bis du dich aktiv erneut anmeldest.';
    }
}

// @doc-section login-processing
// @doc-purpose Prueft Login-Versuche fuer reguläre Benutzer und optionale Recovery-Pfade.
if (!$is_logged_in && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !isset($_POST['webauthn_action'])) {
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        $login_error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
    } else {
        $u = (string)($_POST['login_username'] ?? '');
        $p = (string)($_POST['login_password'] ?? '');
        if (auth_login_with_credentials($pdo, $u, $p)) {
            header('Location: admin.php');
            exit;
        }
        if ($setup_mode) {
            $login_error = 'Es existiert noch kein Benutzer. Lege zuerst per CLI einen Admin an.';
        } elseif (!$users_enabled) {
            $login_error = 'Nutzerverwaltung ist aktuell nicht verfügbar.';
        } elseif ($allow_setup_password) {
            $setupPassword = (string)($_POST['password'] ?? '');
            $setupHash = admin_password_hash_default();
            // @doc-note SEC-10: Der Recovery-Pfad unterliegt demselben Brute-Force-Schutz wie der regulaere Login.
            $recoveryIp = auth_login_client_ip();
            $recoveryLock = auth_login_is_locked($recoveryIp, '__setup_recovery__');
            if ($recoveryLock['locked']) {
                $login_error = 'Zu viele Fehlversuche. Bitte später erneut versuchen.';
            } elseif ($setupPassword !== '' && $setupHash !== '' && password_verify($setupPassword, $setupHash)) {
                auth_login_clear_attempts($recoveryIp, '__setup_recovery__');
                admin_login();
                header('Location: admin.php');
                exit;
            } elseif ($setupHash === '') {
                $login_error = 'Recovery ist aktiviert, aber ADMIN_SETUP_PASSWORD fehlt.';
            } else {
                auth_login_record_failure($recoveryIp, '__setup_recovery__');
                $login_error = 'Benutzername/Passwort oder Recovery-Passwort ist falsch.';
            }
        } else {
            $login_error = 'Benutzername oder Passwort ist falsch.';
        }
    }
}

// @doc-section webauthn-endpoints
// @doc-purpose WebAuthn-Anmeldung und Schluesselregistrierung sind in includes/admin_webauthn_endpoints.php
//             gekapselt (ARCH-01). Der Handler deckt beide Zustaende ab: Login nur ausgeloggt, Registrierung nur eingeloggt.
if (admin_handle_webauthn_ajax($pdo, $current_user)) {
    exit;
}

if (!$is_logged_in && (isset($_GET['ajax_action']) || (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['ajax_action'])))) {
    header('Content-Type: application/json');
    app_json_response(['success' => false, 'error' => 'Zugriff verweigert.'], 403);
    exit;
}

// @doc-section ajax-endpoints
// @doc-purpose Bedient alle JSON-Endpunkte fuer Suche, Teilnehmerpflege, Zahlstatus, Teams und Audit-Log.
// @doc-trigger GET ajax_action oder POST ajax_action
// @doc-output JSON-Antworten fuer die Admin-Oberflaeche
$rows = [];
$bahnSums = [];
if ($is_logged_in) {
    // @doc-note WebAuthn-Registrierung wird bereits oberhalb ueber admin_handle_webauthn_ajax() abgedeckt.

    if (admin_handle_audit_ajax($pdo, $current_user ?? [])) {
        exit;
    }

    // @doc-note ARCH-01: Kassen-, Teilnehmer- und Team-Endpunkte sind in eigene include-Module ausgelagert
    //           (admin_cashier_endpoints.php, admin_participant_endpoints.php, admin_team_endpoints.php).
    //           app_json_response() beendet den Request; das exit dient nur der Klarheit im Controller.
    if (admin_handle_cashier_ajax($pdo, $current_user ?? [])) {
        exit;
    }
    if (admin_handle_participant_ajax($pdo, $current_user ?? [])) {
        exit;
    }
    if (admin_handle_team_ajax($pdo, $current_user ?? [])) {
        exit;
    }
    if (admin_handle_devops_ajax($pdo, $current_user ?? [])) {
        exit;
    }
    if (admin_handle_settings_ajax($pdo, $current_user ?? [])) {
        exit;
    }
    if (bug_report_handle_ajax($pdo, $current_user ?? [])) {
        exit;
    }
    if (user_prefs_handle_ajax($pdo, $current_user ?? [])) {
        exit;
    }

    // @doc-section user-management-actions
    // @doc-purpose Verarbeitet Benutzerverwaltung wie Anlegen, Rollenwechsel, Passwortwechsel und Loeschen.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['user_action'])) {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            $user_error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
        } elseif (!$users_enabled) {
            $user_error = 'Nutzerverwaltung ist nicht verfügbar.';
        } elseif (!$setup_mode && !auth_can($pdo, 'users.manage')) {
            $user_error = 'Zugriff verweigert.';
        } else {
            $action = (string)$_POST['user_action'];
            if ($action === 'create_user') {
                $new_username = trim((string)($_POST['new_username'] ?? ''));
                $new_password = (string)($_POST['new_password'] ?? '');
                $new_role = (string)($_POST['new_role'] ?? 'viewer');
                if ($new_username === '' || $new_password === '') {
                    $user_error = 'Bitte Benutzername und Passwort angeben.';
                } elseif (!in_array($new_role, ['admin', 'cashier', 'orga', 'viewer'], true)) {
                    $user_error = 'Ungültige Rolle.';
                } else {
                    $pwCheck = auth_password_validate($new_password);
                    if (!$pwCheck['valid']) {
                        $user_error = implode(' ', $pwCheck['errors']);
                    } else {
                        try {
                            $stmt = $pdo->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)');
                            $stmt->execute([$new_username, auth_password_hash($new_password), $new_role]);
                            $new_id = (int)$pdo->lastInsertId();
                            if ($setup_mode) {
                                auth_set_session($new_id, $new_username, $new_role);
                                header('Location: admin.php');
                                exit;
                            }
                            $user_success = 'Nutzer wurde angelegt.';
                        } catch (Throwable $e) {
                            $user_error = 'Nutzer konnte nicht angelegt werden.';
                        }
                    }
                }
            } elseif ($action === 'update_role') {
                $uid = (int)($_POST['user_id'] ?? 0);
                $role = (string)($_POST['role'] ?? '');
                if ($uid <= 0 || !in_array($role, ['admin', 'cashier', 'orga', 'viewer'], true)) {
                    $user_error = 'Ungültige Eingabe.';
                } else {
                    try {
                        // @doc-note N-03: Rollenwechsel atomar wie update_profile. FOR UPDATE serialisiert
                        //           gleichzeitige Rollenaenderungen, damit der letzte Admin nicht parallel
                        //           von zwei Transaktionen entfernt wird.
                        $pdo->beginTransaction();
                        $currentRoleStmt = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
                        $currentRoleStmt->execute([$uid]);
                        $currentRole = (string)($currentRoleStmt->fetchColumn() ?: '');

                        $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' FOR UPDATE")->fetchColumn();

                        if ($currentRole === 'admin' && $role !== 'admin' && $adminCount <= 1) {
                            $pdo->rollBack();
                            $user_error = 'Der letzte Admin kann nicht entfernt werden. Es muss mindestens ein Admin existieren.';
                        } else {
                        $stmt = $pdo->prepare('UPDATE users SET role = ? WHERE id = ?');
                        $stmt->execute([$role, $uid]);
                        $pdo->commit();
                        $user_success = 'Rolle wurde geändert.';
                        }
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $user_error = 'Rolle konnte nicht geändert werden.';
                    }
                }
            } elseif ($action === 'update_password') {
                $uid = (int)($_POST['user_id'] ?? 0);
                $pw = (string)($_POST['password'] ?? '');
                if ($uid <= 0 || $pw === '') {
                    $user_error = 'Ungültige Eingabe.';
                } else {
                    $pwCheck = auth_password_validate($pw);
                    if (!$pwCheck['valid']) {
                        $user_error = implode(' ', $pwCheck['errors']);
                    } else {
                    try {
                        $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                        $stmt->execute([auth_password_hash($pw), $uid]);
                        $user_success = 'Passwort wurde geändert.';
                    } catch (Throwable $e) {
                        $user_error = 'Passwort konnte nicht geändert werden.';
                    }
                    }
                }
            } elseif ($action === 'delete_user') {
                $uid = (int)($_POST['user_id'] ?? 0);
                if ($uid <= 0) {
                    $user_error = 'Ungültige Eingabe.';
                } else {
                    try {
                        // @doc-note N-03: Loeschen atomar wie update_profile. FOR UPDATE serialisiert
                        //           gleichzeitige Loeschvorgaenge, damit der letzte Admin nicht parallel
                        //           von zwei Transaktionen entfernt wird.
                        $pdo->beginTransaction();
                        $roleStmt = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
                        $roleStmt->execute([$uid]);
                        $roleToDelete = (string)($roleStmt->fetchColumn() ?: '');
                        $adminCount = 0;
                        if ($roleToDelete === 'admin') {
                            $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' FOR UPDATE")->fetchColumn();
                        }
                        if ($roleToDelete === 'admin' && $adminCount <= 1) {
                            $pdo->rollBack();
                            $user_error = 'Der letzte Admin kann nicht gelöscht werden. Es muss mindestens ein Admin existieren.';
                        } else {
                        $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
                        $stmt->execute([$uid]);
                        $pdo->commit();
                        if ((int)($_SESSION['user_id'] ?? 0) === $uid) {
                            auth_clear_session();
                            header('Location: admin.php');
                            exit;
                        }
                        $user_success = 'Nutzer wurde gelöscht.';
                        }
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $user_error = 'Nutzer konnte nicht gelöscht werden.';
                    }
                }
            }
        }
    }

    // @doc-section token-actions
    // @doc-purpose Generiert Zugriffstokens für autorisierte Benutzer (Admin). Das Klartext-Token wird nur einmal angezeigt.
    $generated_token = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['token_action']) && $_POST['token_action'] === 'generate_token') {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            $user_error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
        } elseif (!$users_enabled || !auth_can($pdo, 'users.manage')) {
            $user_error = 'Zugriff verweigert.';
        } else {
            $description = trim((string)($_POST['token_description'] ?? ''));
            if ($description === '') {
                $description = 'Token ' . date('Y-m-d H:i');
            }
            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $uid = (int)($current_user['id'] ?? 0);
            try {
                $stmt = $pdo->prepare('INSERT INTO access_tokens (token_hash, description, created_by) VALUES (?, ?, ?)');
                $stmt->execute([$tokenHash, $description, $uid]);
                $generated_token = $rawToken;
                $user_success = 'Zugriffstoken wurde erstellt. Bitte kopieren Sie das Token sofort – es wird nur einmal angezeigt.';
            } catch (Throwable $e) {
                $user_error = 'Token konnte nicht erstellt werden.';
            }
        }
    }

    // @doc-section token-actions
    // @doc-purpose Widerruft ein bestehendes Zugriffstoken, ohne es zu loeschen.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['token_action']) && $_POST['token_action'] === 'revoke_token') {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            $user_error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
        } elseif (!$users_enabled || !auth_can($pdo, 'users.manage')) {
            $user_error = 'Zugriff verweigert.';
        } else {
            $tokenId = (int)($_POST['token_id'] ?? 0);
            if ($tokenId <= 0) {
                $user_error = 'Ungültiges Token.';
            } else {
                try {
                    // @doc-note SEC-13: Widerruf setzt nur das Statusflag. Das Token bleibt nachvollziehbar
                    //           dokumentiert und kann nach dem Setzen nicht mehr zur Authentifizierung genutzt werden.
                    $stmt = $pdo->prepare('UPDATE access_tokens SET revoked = 1 WHERE id = ? AND revoked = 0');
                    $stmt->execute([$tokenId]);
                    if ($stmt->rowCount() > 0) {
                        $user_success = 'Zugriffstoken wurde widerrufen.';
                    } else {
                        $user_error = 'Token nicht gefunden oder bereits widerrufen.';
                    }
                } catch (Throwable $e) {
                    $user_error = 'Token konnte nicht widerrufen werden.';
                }
            }
        }
    }

    // @doc-section profile-actions
    // @doc-purpose Erlaubt dem aktuell angemeldeten Benutzer die Pflege des eigenen Passworts.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['profile_action']) && $_POST['profile_action'] === 'change_password') {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            $profile_error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
        } elseif (!$users_enabled) {
            $profile_error = 'Passwortänderung ist nicht verfügbar.';
        } else {
            $uid = (int)($current_user['id'] ?? 0);
            if ($uid <= 0) {
                $profile_error = 'Passwortänderung ist für diesen Login-Typ nicht verfügbar.';
            } else {
                $currentPw = (string)($_POST['current_password'] ?? '');
                $newPw = (string)($_POST['new_password'] ?? '');
                $newPw2 = (string)($_POST['new_password_confirm'] ?? '');

                if ($currentPw === '' || $newPw === '' || $newPw2 === '') {
                    $profile_error = 'Bitte alle Passwort-Felder ausfüllen.';
                } elseif ($newPw !== $newPw2) {
                    $profile_error = 'Neue Passwörter stimmen nicht überein.';
                } else {
                    $pwCheck = auth_password_validate($newPw);
                    if (!$pwCheck['valid']) {
                        $profile_error = implode(' ', $pwCheck['errors']);
                    } else {
                    try {
                        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
                        $stmt->execute([$uid]);
                        $hash = (string)($stmt->fetchColumn() ?: '');
                        if ($hash === '' || !password_verify($currentPw, $hash)) {
                            $profile_error = 'Aktuelles Passwort ist falsch.';
                        } else {
                            $upd = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                            $upd->execute([auth_password_hash($newPw), $uid]);
                            $profile_success = 'Passwort wurde geändert.';
                        }
                    } catch (Throwable $e) {
                        $profile_error = 'Passwort konnte nicht geändert werden.';
                    }
                    }
                }
            }
        }
    }

    // @doc-section profile-update
    // @doc-purpose Erlaubt dem Benutzer die Aenderung des eigenen Benutzernamens und (mit Berechtigung) der eigenen Rolle.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['profile_action']) && $_POST['profile_action'] === 'update_profile') {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            $profile_error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
        } elseif (!$users_enabled) {
            $profile_error = 'Profiländerung ist nicht verfügbar.';
        } else {
            $uid = (int)($current_user['id'] ?? 0);
            if ($uid <= 0) {
                $profile_error = 'Profiländerung ist für diesen Login-Typ nicht verfügbar.';
            } else {
                $newUsername = trim((string)($_POST['profile_username'] ?? ''));
                $newRole = (string)($_POST['profile_role'] ?? '');
                $canEditRole = auth_can($pdo, 'users.manage');
                $validRoles = ['admin', 'cashier', 'orga', 'viewer'];

                if ($newUsername === '') {
                    $profile_error = 'Benutzername darf nicht leer sein.';
                } elseif ($canEditRole && !in_array($newRole, $validRoles, true)) {
                    $profile_error = 'Ungültige Rolle.';
                } else {
                    try {
                        $pdo->beginTransaction();
                        $upd = $pdo->prepare('UPDATE users SET username = ? WHERE id = ?');
                        $upd->execute([$newUsername, $uid]);

                        if ($canEditRole && $newRole !== '') {
                            $currentRoleStmt = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
                            $currentRoleStmt->execute([$uid]);
                            $currentRole = (string)($currentRoleStmt->fetchColumn() ?: '');
                            // @doc-note SEC-14: FOR UPDATE serialisiert gleichzeitige Rollenaenderungen, damit
                            //           der letzte Admin nicht parallel von zwei Transaktionen entfernt wird.
                            $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' FOR UPDATE")->fetchColumn();
                            if ($currentRole === 'admin' && $newRole !== 'admin' && $adminCount <= 1) {
                                $pdo->rollBack();
                                $profile_error = 'Der letzte Admin kann nicht entfernt werden. Es muss mindestens ein Admin existieren.';
                            } else {
                                $roleUpd = $pdo->prepare('UPDATE users SET role = ? WHERE id = ?');
                                $roleUpd->execute([$newRole, $uid]);
                                $_SESSION['role'] = $newRole;
                                $role = $newRole;
                                $pdo->commit();
                                $profile_success = 'Profil wurde aktualisiert.';
                            }
                        } else {
                            $pdo->commit();
                            $profile_success = 'Benutzername wurde aktualisiert.';
                        }

                        // @doc-note SEC-14: Session und Zwischenspeicher erst nach erfolgreichem Commit angleichen,
                        //           damit ein zurueckgerollter Vorgang keinen Zustands-Desync hinterlaesst.
                        if ($profile_error === '') {
                            $_SESSION['username'] = $newUsername;

                            // @doc-note Aktualisiert die gecachten Benutzerdaten, damit die UI sofort die neuen Werte anzeigt.
                            if (is_array($current_user)) {
                                $current_user['username'] = $newUsername;
                                if ($canEditRole && $newRole !== '') {
                                    $current_user['role'] = $newRole;
                                }
                            }
                        }
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $profile_error = 'Profil konnte nicht aktualisiert werden. Möglicherweise ist der Benutzername bereits vergeben.';
                    }
                }
            }
        }
    }

    // @doc-section team-actions
    // @doc-purpose Verarbeitet klassische Formularaktionen rund um Teamanlage und Teambearbeitung ausserhalb der AJAX-Modale.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['team_action'])) {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            $team_error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
        } elseif (!auth_can($pdo, 'teams.manage')) {
            $team_error = 'Zugriff verweigert.';
        } else {
            $action = (string)$_POST['team_action'];
            if ($action === 'create_team') {
                $nameRaw = trim((string)($_POST['team_name'] ?? ''));
                $name = $nameRaw !== '' ? registration_name_normalize($nameRaw, 150) : '';
                if ($name === '') {
                    $team_error = 'Bitte einen Teamnamen eingeben.';
                } else {
                    try {
                        $stmt = $pdo->prepare('INSERT INTO teams (name) VALUES (?)');
                        $stmt->execute([$name]);
                        $team_success = 'Team wurde angelegt.';
                    } catch (PDOException $e) {
                        if ($e->getCode() === '23000') {
                            $team_error = 'Team existiert bereits.';
                        } else {
                            $team_error = 'Team konnte nicht angelegt werden.';
                        }
                    } catch (Throwable $e) {
                        $team_error = 'Team konnte nicht angelegt werden.';
                    }
                }
            }
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['participant_action']) && $_POST['participant_action'] === 'create') {
        if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            $participant_error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
        } elseif (!auth_can($pdo, 'participants.create')) {
            $participant_error = 'Zugriff verweigert.';
        } else {
            // @doc-note ARCH-09: Gemeinsame Erstelllogik mit der oeffentlichen Anmeldung
            //           (registration_create_participant()). Die interne Erfassung setzt Teilnahme- und
            //           Datenschutz-Einwilligung implizit voraus. Bleibt das Team-Auswahlfeld leer, wird wie
            //           bisher der Freitext-Teamname genutzt (als Neuanlage uebergeben).
            $teamSelectRaw = isset($_POST['team_select']) ? trim((string)$_POST['team_select']) : '';
            $newTeamRaw = isset($_POST['new_team']) ? trim((string)$_POST['new_team']) : '';
            if ($teamSelectRaw === '') {
                $fallbackTeam = trim((string)($_POST['teamname'] ?? ''));
                if ($fallbackTeam !== '') {
                    $teamSelectRaw = '__NEW__';
                    $newTeamRaw = $fallbackTeam;
                }
            }

            $created = registration_create_participant($pdo, [
                'vorname' => (string)($_POST['vorname'] ?? ''),
                'nachname' => (string)($_POST['nachname'] ?? ''),
                'volljaehrig' => $_POST['volljaehrig'] ?? null,
                'geschlecht' => (string)($_POST['geschlecht'] ?? ''),
                'team_select' => $teamSelectRaw,
                'new_team' => $newTeamRaw,
                'bildton_ok' => true,
                'consent_ok' => true,
            ]);

            if ($created['success']) {
                $participant_success = 'Teilnehmer angelegt. Code: ' . registration_code_format($created['code']);
            } elseif ($created['error'] !== '') {
                $participant_error = $created['error'];
            }
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_paid'])) {
        if (!auth_can($pdo, 'payments.mark') || !auth_can($pdo, 'numbers.assign')) {
            $cash_error = 'Zugriff verweigert.';
        } elseif (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
            $cash_error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
        } else {
            $code_in = registration_code_normalize((string)($_POST['code'] ?? ''));
            if ($code_in === '' || !registration_code_is_valid($code_in)) {
                $cash_error = 'Ungültiger Code (Prüfziffer passt nicht).';
            } else {
                $find = $pdo->prepare('SELECT id, team_id, bezahlt, startnummer FROM teilnehmer WHERE code = :code LIMIT 1');
                $find->execute([':code' => $code_in]);
                $teilnehmer = $find->fetch(PDO::FETCH_ASSOC);

                if (!$teilnehmer) {
                    $cash_error = 'Konnte nicht als bezahlt markieren (Code nicht gefunden).';
                } elseif ((int)$teilnehmer['bezahlt'] === 1) {
                    $cash_error = 'Bereits bezahlt.';
                } else {
                    $t_id = (int)$teilnehmer['id'];
                    $team_id = isset($teilnehmer['team_id']) ? (int)$teilnehmer['team_id'] : null;

                    // @doc-note Nummernvergabe und Zahlungsmarkierung laufen atomar in einer geschuetzten Transaktion.
                    try {
                        $nummer_to_assign = assign_startnummer($pdo, $t_id, $team_id && $team_id > 0 ? $team_id : null, 0, true);
                        $sn_text = $nummer_to_assign ? str_pad((string)$nummer_to_assign, 3, '0', STR_PAD_LEFT) : 'Keine freie Nummer';
                        $cash_success = 'Als bezahlt markiert. Startnummer: ' . $sn_text;
                    } catch (RuntimeException $e) {
                        // @doc-note Fail-Closed (ARCH-10): fachlicher Vergabefehler nur generisch anzeigen, Details nur ins Log.
                        app_log_error('Startnummernvergabe (Kasse) fehlgeschlagen: ' . $e->getMessage());
                        $cash_error = 'Startnummer konnte nicht vergeben werden. Bitte Nummer prüfen.';
                    } catch (Throwable $e) {
                        app_log_error('Buchung (Kasse) fehlgeschlagen: ' . $e->getMessage());
                        $cash_error = 'Buchung fehlgeschlagen.';
                    }
                }
            }
        }
    }

    $code = isset($_GET['code']) ? registration_code_normalize((string)$_GET['code']) : '';
    if ($code !== '') {
        if (!registration_code_is_valid($code)) {
            $cash_error = 'Ungültiger Code (Prüfziffer passt nicht).';
        } else {
            $find = $pdo->prepare('
                SELECT
                    t.id,
                    t.code,
                    t.nachname,
                    t.vorname,
                    t.volljaehrig,
                    t.geschlecht,
                    te.name AS teamname,
                    t.registriert_am,
                    t.bezahlt,
                    t.bezahlt_am,
                    t.startnummer
                FROM teilnehmer t
                LEFT JOIN teams te ON te.id = t.team_id
                WHERE t.code = :code
                LIMIT 1
            ');
            $find->execute([':code' => $code]);
            $cash_row = $find->fetch() ?: null;
            if ($cash_row === null) {
                $cash_error = 'Code nicht gefunden.';
            }
        }
    }

    $stmt = $pdo->query('
        SELECT
            t.id,
            t.code,
            t.nachname,
            t.vorname,
            t.volljaehrig,
            t.geschlecht,
            t.team_id,
            te.name AS teamname,
            t.registriert_am,
            t.bezahlt,
            t.bezahlt_am,
            t.startnummer
        FROM teilnehmer t
        LEFT JOIN teams te ON te.id = t.team_id
        ORDER BY t.registriert_am DESC
    ');
    $rows = $stmt->fetchAll();

    // @doc-note Gespiegelte Bahnen je Teilnehmer fuer die Listen-Spalte. Fehlt die Tabelle (Migration noch
    //           nicht gelaufen), bleibt die Summe leer und die Spalte zeigt 0.
    $bahnSums = [];
    try {
        foreach ($pdo->query('SELECT teilnehmer_id, COALESCE(SUM(bahnen), 0) AS summe FROM bahn_ereignisse GROUP BY teilnehmer_id') as $bahnRow) {
            $bahnSums[(int)$bahnRow['teilnehmer_id']] = (int)$bahnRow['summe'];
        }
    } catch (Throwable $e) {
        $bahnSums = [];
    }
}
?>
<?php
// @doc-section page-data-loading
// @doc-purpose Laedt nach Abschluss aller Schreiboperationen die Datenbasis fuer die HTML-Ansicht.
$assetBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$assetBase = $assetBase === '' ? '' : $assetBase;
$role = $current_user ? (string)($current_user['role'] ?? '') : '';
$can_change_own_password = $users_enabled && $is_logged_in && (int)($current_user['id'] ?? 0) > 0;
$can_pay = $is_logged_in && auth_can($pdo, 'payments.mark') && auth_can($pdo, 'numbers.assign');
$can_change_num = $is_logged_in && auth_can($pdo, 'numbers.assign');
$can_create_participant = $is_logged_in && auth_can($pdo, 'participants.create');
$can_edit_participants = $is_logged_in && auth_can($pdo, 'participants.edit');
$can_delete_participants = $is_logged_in && $role === 'admin';
$can_manage_users = $users_enabled && $is_logged_in && auth_can($pdo, 'users.manage');
$can_numbers_page = $is_logged_in && auth_can($pdo, 'numbers.read');
$can_dashboard_page = $is_logged_in && auth_can($pdo, 'participants.read');
$can_export_participants = $is_logged_in && auth_can($pdo, 'exports.participants');
$can_manage_timeframes = $is_logged_in && auth_can($pdo, 'timeframes.manage');
$can_admin_pages = $is_logged_in && $role === 'admin';
$can_devops = $is_logged_in && $role === 'admin' && devops_is_enabled();
$can_manage_teams = $is_logged_in && auth_can($pdo, 'teams.manage');
// @doc-note Verwaltung app-weiter Schalter (z. B. globaler Bugreport-Schalter) ist Administratoren vorbehalten.
$can_manage_settings = $is_logged_in && auth_can($pdo, 'settings.manage');
$bug_report_enabled = bug_report_is_enabled($pdo);
$teams = [];
if ($can_create_participant || $can_edit_participants) {
    try {
        $teams = get_existing_teams($pdo);
    } catch (Throwable $e) {
        $teams = [];
    }
}
$teams_overview = [];
if ($can_manage_teams) {
    try {
        $stmt = $pdo->query("
            SELECT te.id, te.name, COUNT(t.id) AS members
            FROM teams te
            LEFT JOIN teilnehmer t ON t.team_id = te.id
            GROUP BY te.id, te.name
            ORDER BY te.name ASC
        ");
        $teams_overview = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $teams_overview = [];
    }
}
$users = [];
$admin_count = 0;
if ($can_manage_users) {
    try {
        $pdo->exec("UPDATE users SET role = 'orga' WHERE role = 'numbers'");
        $users = $pdo->query('SELECT id, username, role, created_at FROM users ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $admin_count = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
    } catch (Throwable $e) {
        $users = [];
        $admin_count = 0;
    }
}
?>
<?php
// @doc-section admin-page-rendering
// @doc-purpose Rendert die komplette Admin-Oberflaeche inklusive Teilnehmerliste, Teams, Benutzerverwaltung und Audit-Log.
?>
<!doctype html>
<html lang="de" data-theme="light">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Admin – <?php echo escape(EVENT_NAME); ?> (<?php echo escape(ORG_NAME); ?>)</title>
    <link rel="stylesheet" href="<?php echo escape($assetBase . '/assets/style.css'); ?>?v=<?php echo escape(app_asset_version('assets/style.css')); ?>" />
    <?php echo user_prefs_island_html($pdo, $current_user ?? null); ?>
    <script src="<?php echo escape($assetBase . '/assets/theme-init.js'); ?>?v=<?php echo escape(app_asset_version('assets/theme-init.js')); ?>"></script>
    <?php if ($is_logged_in && $can_pay): ?>
    <script charset="utf-8" src="<?php echo escape($assetBase . '/static/html5-qrcode.min.js'); ?>?v=<?php echo escape(app_asset_version('static/html5-qrcode.min.js')); ?>"></script>
    <?php endif; ?>
    <meta name="csrf-token" content="<?php echo escape(csrf_token_get()); ?>" />
    <link rel="stylesheet" href="<?php echo escape($assetBase . '/assets/admin.css'); ?>?v=<?php echo escape(app_asset_version('assets/admin.css')); ?>" />
  </head>
  <body class="admin-page" data-admin-open-mode="<?php echo escape($current_open_mode); ?>" data-can-pay="<?php echo $can_pay ? '1' : '0'; ?>" data-can-change-num="<?php echo $can_change_num ? '1' : '0'; ?>">
    <script src="<?php echo escape($assetBase . '/assets/admin-sidebar-init.js'); ?>?v=<?php echo escape(app_asset_version('assets/admin-sidebar-init.js')); ?>"></script>
    <div class="page">
      <div class="container u-w-full" >
        <header class="reg-header">
          <!-- @doc-note Kopfbereich mit Ueberschrift im normalen Seitenfluss; das Logo wird nur noch in der Fusszeile gefuehrt. -->
          <h1 class="reg-title">
            <span>24‑Stunden‑Schwimmen</span>
            <span>Admin-Panel</span>
          </h1>
        </header>

        <?php if (!$is_logged_in): ?>
          <div class="panel">
            <div class="u-flex-between">
              <h2 class="u-m-0">Login</h2>
              <button type="button" class="btn btn-secondary" data-theme-toggle="1" aria-pressed="false" title="Wechselt zwischen hellem und dunklem Design">
                <span class="admin-session-action-icon" aria-hidden="true">&#9790;</span>
                <span class="admin-session-action-label">Dunkelmodus</span>
              </button>
            </div>
            <p class="muted u-mt-0" >
              Zugriff nur für berechtigte Personen.
            </p>

            <div class="<?php echo escape($login_mode_alert_class); ?>">
              <div class="u-flex-wrap-center">
                <div><strong>Modus:</strong> <?php echo escape($login_mode_label); ?></div>
                <div><strong>Basic‑Auth:</strong> <?php echo $basic_auth_detected ? 'erkannt' : 'nicht erkannt'; ?></div>
              </div>
              <?php if ($login_mode_message !== ''): ?>
                <div class="u-mt-6"><?php echo escape($login_mode_message); ?></div>
              <?php endif; ?>
            </div>

            <?php if ($login_error !== ''): ?>
              <div class="alert alert-error no-autohide">
                <strong>Fehler:</strong> <?php echo escape($login_error); ?>
              </div>
            <?php endif; ?>
            <?php if ($login_notice !== ''): ?>
              <div class="alert alert-success">
                <strong>Info:</strong> <?php echo escape($login_notice); ?>
              </div>
            <?php endif; ?>

            <form class="reg-form" method="post" action="admin.php">
              <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
              <div class="field">
                <label for="login_username">Benutzername</label>
                <input id="login_username" name="login_username" type="text" <?php echo $allow_setup_password ? '' : 'required'; ?> autofocus />
              </div>
              <div class="field">
                <label for="login_password">Passwort</label>
                <input id="login_password" name="login_password" type="password" <?php echo $allow_setup_password ? '' : 'required'; ?> />
              </div>
              <?php if ($allow_setup_password): ?>
                <div class="field">
                  <label for="password">Recovery‑Passwort (optional)</label>
                  <input id="password" name="password" type="password" />
                </div>
              <?php endif; ?>
              <div class="actions">
                <button class="btn btn-wide" type="submit" title="Meldet Sie mit Benutzername und Passwort an">Einloggen</button>
              </div>
            </form>

            <div class="u-divider-top">
              <p class="muted u-m-block-10" >Alternativ mit Biometrie anmelden (Fingerabdruck, Gesichtserkennung):</p>
              <div class="actions">
                <button type="button" class="btn btn-secondary" id="webauthn_login_btn" title="Melden Sie sich mit Fingerabdruck oder Gesichtserkennung an">
                  <span class="admin-session-action-icon" aria-hidden="true">&#128274;</span>
                  <span class="admin-session-action-label">Biometrisch anmelden</span>
                </button>
              </div>
              <div id="webauthn_login_status" class="muted u-mt-10" ></div>
            </div>
          </div>
        <?php else: ?>
          <?php
          // @doc-section admin-shell
          // @doc-purpose Rendert den oberen Admin-Rahmen mit Session-Info, Schnellzugriffen, Suche und Bereichsnavigation.
          // @doc-ui-flow admin-shell
          // @doc-ui-step 1 Nach dem Login sieht der Nutzer zuerst den kompakten Steuerbereich oberhalb der Admin-Panels.
          // @doc-ui-step 2 Suche, Kasse, externe Schnellzugriffe und interne Bereichswechsel sind in getrennten Zonen gruppiert.
          // @doc-ui-step 3 In Mobilansicht klappt ein kompaktes Menue die komplette linke Sidebar bis einschliesslich Sitzung bei Bedarf ein.
          // @doc-ui-result Die Admin-Oberflaeche bleibt trotz vieler Aktionen visuell konsistent und schneller bedienbar.
          ?>
          <div class="page-shell admin-page-shell" id="admin_page_shell" data-admin-shell-breakpoint="1280">
            <button
              type="button"
              class="btn btn-secondary admin-mobile-menu-toggle"
              id="admin_mobile_menu_toggle"
              aria-controls="admin_page_sidebar"
              aria-expanded="false"
              aria-label="Admin-Men&uuml; &ouml;ffnen"
            >
              <span class="admin-mobile-menu-toggle-copy">
                <span class="admin-mobile-menu-toggle-kicker">Schnellzugriff</span>
                <span class="admin-mobile-menu-toggle-label">Admin-Men&uuml; &ouml;ffnen</span>
              </span>
              <span class="admin-mobile-menu-toggle-icon" aria-hidden="true">&#8942;</span>
            </button>
            <button
              type="button"
              class="btn btn-secondary admin-sidebar-reopen"
              id="admin_sidebar_reopen"
              aria-controls="admin_page_sidebar"
              aria-expanded="false"
              title="Navigation einblenden"
              aria-label="Navigation einblenden"
            >&#8250;</button>
            <aside class="page-sidebar admin-page-sidebar" id="admin_page_sidebar">
              <div class="panel admin-shell admin-shell-panel u-mb-15" >
                <div class="admin-page-sidebar-mobile-head">
                  <div class="admin-page-sidebar-mobile-copy">
                    <p class="sidebar-label">Mobil-Menü</p>
                    <h2 class="admin-page-sidebar-mobile-title">Navigation und Sitzung</h2>
                  </div>
                  <button type="button" class="btn btn-secondary admin-page-sidebar-mobile-close" id="admin_mobile_menu_close" title="Schließt das mobile Navigationsmenü">Schließen</button>
                </div>
                <div class="admin-shell-intro">
                  <p class="sidebar-label">Navigation</p>
                  <button
                    type="button"
                    class="btn btn-secondary admin-sidebar-collapse-btn"
                    id="admin_sidebar_collapse"
                    aria-controls="admin_page_sidebar"
                    aria-expanded="true"
                    title="Navigation einklappen, um den Inhalt &uuml;ber die volle Breite zu nutzen"
                    aria-label="Navigation einklappen"
                  >&#8249;</button>
                </div>

                <div class="admin-side-list">
                  <section class="admin-side-group">
 
                    <div class="admin-side-subgroup">
                      <p class="sidebar-label">Teilnehmeraktionen</p>
                      <nav class="admin-nav" aria-label="Teilnehmeraktionen">
                        <button type="button" class="btn btn-secondary admin-nav-btn" data-admin-target="participants_list" aria-controls="participants_list" title="Zeigt die Liste aller angemeldeten Teilnehmer">Teilnehmerliste</button>
                        <?php if ($can_create_participant): ?>
                          <button type="button" class="btn btn-secondary admin-nav-btn" data-admin-target="participants_create" aria-controls="participants_create" title="Legt einen neuen Teilnehmer an">Teilnehmer anlegen</button>
                        <?php endif; ?>
                        <?php if ($can_numbers_page): ?>
                          <a class="btn btn-secondary admin-link-btn" href="numbers.php?standalone=1" target="_blank" rel="noopener noreferrer" data-admin-frame-url="numbers.php" data-admin-frame-title="Startnummern">Startnummern</a>
                        <?php endif; ?>
                        <?php if ($can_dashboard_page): ?>
                          <a class="btn btn-secondary admin-link-btn" href="dashboard/dashboard.php" target="_blank" rel="noopener noreferrer" data-admin-frame-url="dashboard/dashboard.php" data-admin-frame-title="Dashboard" data-admin-open-target="tab">Dashboard</a>
                          <a class="btn btn-secondary admin-link-btn" href="dashboard/eventlifkiosk.php?standalone=1" target="_blank" rel="noopener noreferrer" data-admin-frame-url="dashboard/eventlifkiosk.php" data-admin-frame-title="Event Live Kiosk" data-admin-open-target="tab">Event Kiosk</a>
                        <?php endif; ?>
                        <?php if ($can_manage_teams): ?>
                          <button type="button" class="btn btn-secondary admin-nav-btn" data-admin-target="teams_manage" aria-controls="teams_manage" title="Verwaltet Teams und Teamzuordnungen">Teams</button>
                        <?php endif; ?>
                      </nav>
                    </div>

                    <div class="admin-side-subgroup">
                      <p class="sidebar-label">Verwaltung</p>
                      <nav class="admin-nav" aria-label="Verwaltung">
                        <button type="button" class="btn btn-secondary admin-nav-btn" data-admin-target="settings" aria-controls="settings" title="Öffnet die Systemeinstellungen (Profil, Design, Sprache, Öffnungsverhalten, Reset)">Einstellungen</button>
                        <?php if ($can_manage_users): ?>
                          <button type="button" class="btn btn-secondary admin-nav-btn" data-admin-target="users" aria-controls="users" title="Verwaltet Benutzerkonten und Zugriffstokens">Nutzerverwaltung</button>
                        <?php endif; ?>
                        <?php if ($can_admin_pages): ?>
                          <button type="button" class="btn btn-secondary admin-nav-btn" data-admin-target="audit" aria-controls="audit" title="Zeigt das Ereignisprotokoll aller Aktionen">Ereignisprotokoll</button>
                        <?php endif; ?>
                        <?php if ($can_export_participants): ?>
                          <a class="btn btn-secondary admin-link-btn" href="export.php?standalone=1" target="_blank" rel="noopener noreferrer" data-admin-frame-url="export.php" data-admin-frame-title="Datenexport">Datenexport</a>
                        <?php endif; ?>
                        <?php if ($can_edit_participants): ?>
                          <a class="btn btn-secondary admin-link-btn" href="bridge.php?standalone=1" target="_blank" rel="noopener noreferrer" data-admin-frame-url="bridge.php" data-admin-frame-title="Teilnehmer-Sync">Teilnehmer-Sync</a>
                        <?php endif; ?>
                        <?php if ($can_manage_timeframes): ?>
                          <a class="btn btn-secondary admin-link-btn" href="timeframes.php?standalone=1" target="_blank" rel="noopener noreferrer" data-admin-frame-url="timeframes.php" data-admin-frame-title="Zeitfenster">Zeitfenster</a>
                        <?php endif; ?>
                        <?php if ($can_devops): ?>
                          <a class="btn btn-secondary admin-link-btn" href="devops.php?standalone=1" target="_blank" rel="noopener noreferrer" data-admin-frame-url="devops.php" data-admin-frame-title="Dev-Ops &amp; Kill-Switch" title="Dev-Ops-Konsole: Datenbank sichern/leeren, Übungsdaten, 24h-Simulation und Auswertung (nur Entwicklungsmodus)">Dev-Ops</a>
                        <?php endif; ?>
                      </nav>
                    </div>

                    <div class="admin-side-subgroup">
                      <p class="sidebar-label">Hilfe</p>
                      <nav class="admin-nav" aria-label="Hilfe">
                        <a class="btn btn-secondary admin-link-btn" href="dokumentation.php" target="_blank" rel="noopener noreferrer" data-admin-frame-url="dokumentation.php" data-admin-frame-title="Dokumentation" data-admin-open-target="tab" title="Öffnet die Projekt-Dokumentation (Handbuch, Technik-Referenz, Testberichte) in einem neuen Tab">Dokumentation</a>
                      </nav>
                    </div>
                  </section>

                  <section class="admin-side-group" id="admin_table_controls">
                    <div class="admin-side-group-head">
                      <p class="sidebar-label">Tabelle filtern:</p>
                    </div>
                    <div class="admin-controls-grid">
                      <div class="field">
                        <input id="table_search" type="text" placeholder="Alle Listen filtern (name:, team:, token: …)" autocomplete="off" />
                      </div>
                      <div class="field">
                        <p class="sidebar-label">Token eingeben:</p>
                        <form id="cash_form" class="admin-search-form" method="get" action="admin.php">
                          <input id="cash_code" name="code" type="text" placeholder="z.B. ABCD‑EFGH‑JK" autocomplete="off" />
                          <div class="admin-search-actions">
                            <button class="btn btn-secondary" type="submit" title="Sucht einen Teilnehmer anhand des eingegebenen Tokens">Suchen</button>
                            <?php if ($can_pay): ?>
                              <button id="btn_scan_qr" class="btn btn-primary" type="button" title="Startet den QR-Code-Scanner zur Erfassung eines Teilnehmertokens">QR Scannen</button>
                            <?php endif; ?>
                          </div>
                        </form>
                      </div>
                    </div>
                  </section>

                  <section class="admin-side-group">
                    <div class="admin-side-group-head">
                    </div>
                    <div class="admin-session-actions">
                      <form method="post" action="admin.php">
                        <input type="hidden" name="action" value="logout">
                        <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>">
                        <button type="submit" class="btn btn-secondary" title="Von der Verwaltungsoberfläche abmelden">
                          <span class="admin-session-action-icon" aria-hidden="true">&#8618;</span>
                          <span class="admin-session-action-label">Abmelden</span>
                        </button>
                      </form>
                    </div>
                  </section>
                </div>
              </div>
            </aside>

            <button
              type="button"
              class="admin-page-shell-resizer"
              id="admin_page_shell_resizer"
              aria-label="Breite der linken Navigation anpassen"
              title="Breite der linken Navigation anpassen"
            ></button>

            <div class="page-main admin-page-main">
              <section class="panel admin-shell-panel admin-content-frame" id="admin_content_frame">
                <div class="admin-content-frame-body">
                  <div class="admin-content-scroll" id="admin_content_scroll">
                    <div id="admin_internal_frame">
          <?php if ($setup_mode): ?>
            <div class="alert alert-error no-autohide u-mb-12" >
              <strong>Setup-Modus:</strong> Es sind keine Nutzer angelegt. Vollzugriff ist aktiv, bis der erste Nutzer erstellt wurde.
            </div>
          <?php endif; ?>

          <?php if ($users_enabled && !$setup_mode && $allow_setup_password): ?>
            <div class="alert alert-error no-autohide u-mb-12" >
              <strong>Recovery‑Modus:</strong> Es ist kein Admin vorhanden. Bitte einen Admin anlegen, damit der reguläre Login wieder aktiv ist.
            </div>
          <?php endif; ?>

          <div id="profile" class="panel admin-section admin-anchor-target u-mb-12" data-admin-section-title="Profil"  hidden>
            <h2 class="u-m-block-10">Profil</h2>

            <?php if ($profile_error !== ''): ?>
              <div class="alert alert-error"><strong>Fehler:</strong> <?php echo escape($profile_error); ?></div>
            <?php endif; ?>
            <?php if ($profile_success !== ''): ?>
              <div class="alert alert-success"><strong>Erfolg:</strong> <?php echo escape($profile_success); ?></div>
            <?php endif; ?>

            <div class="grid u-align-end" >
              <div class="field">
                <label for="profile_view_username">Benutzer</label>
                <input id="profile_view_username" type="text" value="<?php echo escape((string)($_SESSION['username'] ?? ($current_user['username'] ?? ''))); ?>" disabled />
              </div>
              <div class="field">
                <label for="profile_view_role">Rolle</label>
                <input id="profile_view_role" type="text" value="<?php echo escape($role); ?>" disabled />
              </div>
            </div>

            <div class="panel admin-anchor-target u-mt-12" id="profile_edit" data-admin-anchor-label="Profil bearbeiten" >
              <h3 class="u-m-block-10">Name und Rolle</h3>
              <form class="reg-form u-mt-12" method="post" action="admin.php#profile" >
                <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                <input type="hidden" name="profile_action" value="update_profile" />
                <div class="grid">
                  <div class="field">
                    <label for="profile_username">Benutzername</label>
                    <input id="profile_username" name="profile_username" type="text" value="<?php echo escape((string)($_SESSION['username'] ?? ($current_user['username'] ?? ''))); ?>" required />
                  </div>
                  <div class="field">
                    <label for="profile_role">Rolle</label>
                    <?php if ($can_manage_users): ?>
                      <select id="profile_role" name="profile_role">
                        <option value="admin" <?php echo $role === 'admin' ? 'selected' : ''; ?>>Admin</option>
                        <option value="cashier" <?php echo $role === 'cashier' ? 'selected' : ''; ?>>Kasse</option>
                        <option value="orga" <?php echo $role === 'orga' ? 'selected' : ''; ?>>Orga/Bahn</option>
                        <option value="viewer" <?php echo $role === 'viewer' ? 'selected' : ''; ?>>Nur Lesen</option>
                      </select>
                    <?php else: ?>
                      <input type="text" value="<?php echo escape($role); ?>" disabled />
                      <input type="hidden" name="profile_role" value="<?php echo escape($role); ?>" />
                    <?php endif; ?>
                  </div>
                </div>
                <div class="actions">
                  <button class="btn btn-primary" type="submit" title="Speichert die Änderungen an Benutzername und Rolle">Profil speichern</button>
                </div>
              </form>
            </div>

            <div class="panel admin-anchor-target u-mt-12" id="profile_password" data-admin-anchor-label="Passwort ändern" >
              <h3 class="u-m-block-10">Passwort ändern</h3>
              <?php if (!$can_change_own_password): ?>
                <div class="hint">Passwortänderung ist nur für DB‑Benutzer verfügbar (Login per Benutzername/Passwort).</div>
              <?php else: ?>
                <form class="reg-form u-mt-12" method="post" action="admin.php#profile" >
                  <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                  <input type="hidden" name="profile_action" value="change_password" />
                  <div class="grid">
                    <div class="field">
                      <label for="profile_current_password">Aktuelles Passwort</label>
                      <input id="profile_current_password" name="current_password" type="password" required />
                    </div>
                    <div class="field">
                      <label for="profile_new_password">Neues Passwort</label>
                      <input id="profile_new_password" name="new_password" type="password" required minlength="12" />
                    </div>
                    <div class="field">
                      <label for="profile_new_password_confirm">Neues Passwort (Wiederholung)</label>
                      <input id="profile_new_password_confirm" name="new_password_confirm" type="password" required minlength="12" />
                    </div>
                  </div>
                  <div class="actions">
                    <button class="btn btn-primary" type="submit" title="Ändert das aktuelle Passwort nach Eingabe des alten und neuen Passworts">Passwort ändern</button>
                  </div>
                </form>
              <?php endif; ?>
            </div>

            <div class="panel admin-anchor-target u-mt-12" id="profile_webauthn" data-admin-anchor-label="Biometrische Anmeldung" >
              <h3 class="u-m-block-10">Biometrische Anmeldung</h3>
              <p class="muted u-m-block-10" >Registrieren Sie einen biometrischen Schlüssel (Fingerabdruck, Gesichtserkennung), um sich ohne Passwort anmelden zu können.</p>
              <div class="grid">
                <div class="field">
                  <label for="webauthn_credential_name">Name des Schlüssels</label>
                  <input id="webauthn_credential_name" type="text" placeholder="z.B. Mein Laptop" />
                </div>
              </div>
              <div class="actions">
                <button type="button" class="btn btn-primary" id="webauthn_register_btn" title="Registriert einen neuen biometrischen Schlüssel für die Anmeldung">Schlüssel registrieren</button>
              </div>
              <div id="webauthn_register_status" class="muted u-mt-10" ></div>
              <?php
              $uid = (int)($current_user['id'] ?? 0);
              if ($uid > 0) {
                  try {
                      $waStmt = $pdo->prepare('SELECT id, name, created_at, last_used_at FROM webauthn_credentials WHERE user_id = ? ORDER BY created_at DESC');
                      $waStmt->execute([$uid]);
                      $waCreds = $waStmt->fetchAll(PDO::FETCH_ASSOC);
                  } catch (Throwable $e) {
                      $waCreds = [];
                  }
              } else {
                  $waCreds = [];
              }
              ?>
              <?php if (count($waCreds) > 0): ?>
                <div class="table-wrap u-mt-12" >
                  <table class="data-table">
                    <thead>
                      <tr><th>Name</th><th>Erstellt am</th><th>Zuletzt genutzt</th></tr>
                    </thead>
                    <tbody>
                      <?php foreach ($waCreds as $wc): ?>
                        <tr>
                          <td><?php echo escape((string)$wc['name']); ?></td>
                          <td><?php echo escape((string)$wc['created_at']); ?></td>
                          <td><?php echo escape((string)($wc['last_used_at'] ?? '–')); ?></td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <div id="settings" class="panel admin-section admin-anchor-target u-mb-12" data-admin-section-title="Einstellungen"  hidden>
            <h2 class="u-m-block-10">Einstellungen</h2>

            <div class="panel admin-anchor-target u-mt-12" id="settings_profile" data-admin-anchor-label="Mein Profil" >
              <h3 class="u-m-block-10">Mein Profil</h3>
              <?php if ($profile_error !== ''): ?>
                <div class="alert alert-error"><strong>Fehler:</strong> <?php echo escape($profile_error); ?></div>
              <?php endif; ?>
              <?php if ($profile_success !== ''): ?>
                <div class="alert alert-success"><strong>Erfolg:</strong> <?php echo escape($profile_success); ?></div>
              <?php endif; ?>
              <p class="muted u-m-block-10" >Benutzername, Rolle, Passwort und biometrische Anmeldung werden im Bereich „Profil“ verwaltet.</p>
              <div class="actions">
                <button type="button" class="btn btn-secondary admin-nav-btn" data-admin-target="profile" aria-controls="profile" title="Öffnet den Bereich Profil (Name, Rolle, Passwort)">Zum Profil</button>
              </div>
            </div>

            <div class="panel admin-anchor-target u-mt-12" id="settings_design" data-admin-anchor-label="Design" >
              <h3 class="u-m-block-10">Design</h3>
              <div class="grid">
                <div class="field">
                  <label for="settings_theme">Darstellungsmodus</label>
                  <select id="settings_theme" name="settings_theme">
                    <option value="light">Hell</option>
                    <option value="dark">Dunkel</option>
                  </select>
                  <p class="muted u-m-0" >Wechselt zwischen hellem und dunklem Design. Die Auswahl wird lokal gespeichert.</p>
                </div>
                <div class="field">
                  <label for="settings_accent">Akzentfarbe</label>
                  <select id="settings_accent" name="settings_accent">
                    <option value="rot">DLRG Rot</option>
                    <option value="blau">DLRG Blau</option>
                    <option value="gelb">DLRG Gelb</option>
                  </select>
                  <p class="muted u-m-0" >Legt die primäre Akzentfarbe für Buttons und Hervorhebungen fest.</p>
                </div>
              </div>
            </div>

            <div class="panel admin-anchor-target u-mt-12" id="settings_open_mode" data-admin-anchor-label="Öffnungsverhalten" >
              <h3 class="u-m-block-10">Öffnungsverhalten</h3>
              <p class="muted u-m-block-10" >Legt fest, wie Unterseiten wie Datenexport, Zeitfenster oder Dev-Ops geöffnet werden. Die Einstellung wird für dein Benutzerkonto gespeichert und gilt für alle Unterseiten. Dashboard und Event-Kiosk öffnen immer in einem neuen Tab.</p>
              <div class="field u-maxw-320" >
                <label for="settings_open_mode_select">Unterseiten öffnen …</label>
                <select id="settings_open_mode_select" name="settings_open_mode_select">
                  <option value="inline" <?php echo $current_open_mode === 'inline' ? 'selected' : ''; ?>>Im aktuellen Fenster (im Admin-Bereich)</option>
                  <option value="tab" <?php echo $current_open_mode === 'tab' ? 'selected' : ''; ?>>In einem neuen Tab</option>
                  <option value="window" <?php echo $current_open_mode === 'window' ? 'selected' : ''; ?>>In einem neuen Fenster (feste Größe)</option>
                </select>
              </div>
              <ul class="muted u-m-block-10" >
                <li><strong>Im aktuellen Fenster:</strong> Die Unterseite wird direkt im Admin-Bereich geladen; beim Scrollen scrollt die ganze Seite.</li>
                <li><strong>Neuer Tab:</strong> Die Unterseite öffnet sich in einem neuen Browser-Tab.</li>
                <li><strong>Neues Fenster:</strong> Die Unterseite öffnet sich in einem eigenen, zentrierten Fenster mit fester Größe.</li>
              </ul>
              <p class="muted u-m-0" id="settings_open_mode_status" role="status" aria-live="polite" hidden></p>
            </div>

            <?php if ($can_manage_settings): ?>
            <div class="panel admin-anchor-target u-mt-12" id="settings_bug_report" data-admin-anchor-label="Fehlermeldungen" >
              <h3 class="u-m-block-10">Fehlermeldungen an den Entwickler</h3>
              <p class="muted u-m-block-10" >Steuert app-weit, ob angemeldete Benutzer über den schwebenden Melde-Button einen Fehlerbericht mit Screenshot an den Entwickler senden können. Diese Einstellung gilt global für alle Benutzerkonten und Geräte.</p>
              <div class="field u-maxw-320" >
                <label for="settings_bug_report_toggle">Melde-Button anzeigen</label>
                <select id="settings_bug_report_toggle" name="settings_bug_report_toggle">
                  <option value="1" <?php echo $bug_report_enabled ? 'selected' : ''; ?>>Aktiviert</option>
                  <option value="0" <?php echo !$bug_report_enabled ? 'selected' : ''; ?>>Deaktiviert</option>
                </select>
              </div>
              <p class="muted u-m-0" id="settings_bug_report_status" role="status" aria-live="polite" hidden></p>
            </div>
            <?php endif; ?>

            <div class="panel admin-anchor-target u-mt-12" id="settings_language_panel" data-admin-anchor-label="Sprache" >
              <h3 class="u-m-block-10">Sprache</h3>
              <div class="field u-maxw-320" >
                <label for="settings_language">Oberflächensprache</label>
                <select id="settings_language" name="settings_language">
                  <option value="de">Deutsch</option>
                  <option value="en">English</option>
                </select>
                <p class="muted u-m-0" >Die Sprachauswahl wird für zukünftige Erweiterungen vorbereitet.</p>
              </div>
            </div>

            <div class="panel admin-anchor-target u-mt-12" id="settings_event_types" data-admin-anchor-label="Veranstaltungsarten" >
              <h3 class="u-m-block-10">Veranstaltungsarten</h3>
              <p class="muted u-m-block-10" >Kategorie zur späteren Erweiterung. Hier können zukünftig verschiedene Veranstaltungsarten (z.B. 24h-Schwimmen, 12h-Schwimmen, Meisterschaften) konfiguriert werden.</p>
              <div class="field u-maxw-320" >
                <label for="settings_event_type">Aktive Veranstaltungsart</label>
                <select id="settings_event_type" name="settings_event_type">
                  <option value="24h">24h-Schwimmen</option>
                  <option value="12h">12h-Schwimmen</option>
                  <option value="custom">Benutzerdefiniert</option>
                </select>
              </div>
            </div>

            <div class="panel admin-anchor-target u-mt-12" id="settings_reset" data-admin-anchor-label="App zurücksetzen" >
              <h3 class="u-m-block-10">App zurücksetzen</h3>
              <p class="muted u-m-block-10" >Löscht die lokal im Browser gespeicherten Daten (Design-Einstellungen, Sprache, Filter, Sitzungszustand). Die Anmeldung bleibt bestehen – zum Abmelden die Funktion „Abmelden" verwenden. Danach wird die Seite neu geladen.</p>
              <div class="actions">
                <button id="settings_reset_btn" class="btn btn-secondary" type="button" title="Löscht die lokal im Browser gespeicherten Daten und lädt die Seite neu">Alle lokalen Daten löschen</button>
              </div>
            </div>
          </div>

          <?php if ($can_manage_users): ?>
            <div id="users" class="panel admin-section admin-anchor-target u-mb-12" data-admin-section-title="Nutzerverwaltung"  hidden>
              <h2 class="u-m-block-10">Nutzerverwaltung</h2>

              <?php if ($user_error !== ''): ?>
                <div class="alert alert-error"><strong>Fehler:</strong> <?php echo escape($user_error); ?></div>
              <?php endif; ?>
              <?php if ($user_success !== ''): ?>
                <div class="alert alert-success"><strong>Erfolg:</strong> <?php echo escape($user_success); ?></div>
              <?php endif; ?>

              <form class="reg-form admin-anchor-target u-mt-12" id="users_create" data-admin-anchor-label="Benutzer anlegen" method="post" action="admin.php#users" >
                <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                <input type="hidden" name="user_action" value="create_user" />
                <div class="grid users-grid">
                  <div class="field">
                    <label for="new_username">Benutzername</label>
                    <input id="new_username" type="text" name="new_username" required />
                  </div>
                  <div class="field">
                    <label for="new_password">Passwort</label>
                    <input id="new_password" type="password" name="new_password" required />
                  </div>
                  <div class="field">
                    <label for="new_role">Rolle</label>
                    <select id="new_role" name="new_role">
                      <option value="admin" <?php echo ($setup_mode && $admin_count === 0) ? 'selected' : ''; ?>>Admin</option>
                      <option value="cashier">Kasse</option>
                      <option value="orga">Orga/Bahn</option>
                      <option value="viewer">Nur Lesen</option>
                    </select>
                  </div>
                </div>
                <div class="actions">
                  <button class="btn btn-primary users-action-btn users-create-action" type="submit" title="Erstellt ein neues Benutzerkonto mit Benutzername, Passwort und Rolle">
                    <span class="participant-action-icon" aria-hidden="true">&#10133;</span>
                    <span>Nutzer anlegen</span>
                  </button>
                </div>
              </form>

              <div class="panel admin-anchor-target u-mt-12" id="users_tokens" data-admin-anchor-label="Zugriffstokens" >
                <h3 class="u-m-block-10">Zugriffstokens</h3>
                <p class="muted u-m-block-10" >Erzeugen Sie API-Zugriffstokens für externe Systeme. Das Klartext-Token wird nur einmal angezeigt und kann nicht wieder abgerufen werden.</p>
                <form class="reg-form u-mt-12" method="post" action="admin.php#users" >
                  <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                  <input type="hidden" name="token_action" value="generate_token" />
                  <div class="grid">
                    <div class="field">
                      <label for="token_description">Beschreibung</label>
                      <input id="token_description" name="token_description" type="text" placeholder="z.B. Dashboard-Integration" />
                    </div>
                  </div>
                  <div class="actions">
                    <button class="btn btn-primary" type="submit" title="Erzeugt ein neues Zugriffstoken und zeigt es einmalig an">Token erzeugen</button>
                  </div>
                </form>
                <?php if ($generated_token !== ''): ?>
                  <div class="alert alert-success u-mt-12" >
                    <strong>Neues Token (bitte sofort kopieren):</strong>
                    <div class="token-display"><?php echo escape($generated_token); ?></div>
                  </div>
                <?php endif; ?>
                <?php
                try {
                  $tokenStmt = $pdo->query('SELECT t.id, t.description, t.created_at, t.expires_at, t.last_used_at, t.revoked, u.username FROM access_tokens t LEFT JOIN users u ON u.id = t.created_by ORDER BY t.created_at DESC');
                  $tokens = $tokenStmt->fetchAll(PDO::FETCH_ASSOC);
                } catch (Throwable $e) {
                  $tokens = [];
                }
                ?>
                <?php if (count($tokens) > 0): ?>
                  <div class="table-wrap u-mt-12" >
                    <table class="data-table">
                      <thead>
                        <tr>
                          <th>ID</th>
                          <th>Beschreibung</th>
                          <th>Erstellt von</th>
                          <th>Erstellt am</th>
                          <th>Zuletzt genutzt</th>
                          <th>Status</th>
                          <th>Aktion</th>
                        </tr>
                      </thead>
                      <tbody>
                        <?php foreach ($tokens as $t): ?>
                          <tr>
                            <td><?php echo (int)$t['id']; ?></td>
                            <td><?php echo escape((string)$t['description']); ?></td>
                            <td><?php echo escape((string)($t['username'] ?? '–')); ?></td>
                            <td><?php echo escape((string)$t['created_at']); ?></td>
                            <td><?php echo escape((string)($t['last_used_at'] ?? '–')); ?></td>
                            <td><?php echo !empty($t['revoked']) ? 'Widerrufen' : 'Aktiv'; ?></td>
                            <td>
                              <?php if (empty($t['revoked'])): ?>
                                <form method="post" action="admin.php#users" class="u-inline">
                                  <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                                  <input type="hidden" name="token_action" value="revoke_token" />
                                  <input type="hidden" name="token_id" value="<?php echo (int)$t['id']; ?>" />
                                  <button class="btn btn-yellow" type="submit" title="Widerruft dieses Token dauerhaft">Widerrufen</button>
                                </form>
                              <?php else: ?>
                                <span class="muted">–</span>
                              <?php endif; ?>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                <?php endif; ?>
              </div>

              <?php if (count($users) > 0): ?>
                <div class="table-wrap admin-anchor-target u-mt-12" id="users_table_anchor" data-admin-anchor-label="Benutzerliste" >
                  <table class="data-table users-table" id="users_table">
                    <colgroup>
                      <col class="users-col-id">
                      <col class="users-col-name">
                      <col class="users-col-role">
                      <col class="users-col-password">
                      <col class="users-col-delete">
                    </colgroup>
                    <thead>
                      <tr>
                        <th data-col-key="user_id">ID</th>
                        <th data-col-key="user_username">Benutzername</th>
                        <th data-col-key="user_role" data-no-resize="true">Rolle</th>
                        <th data-col-key="user_password_reset" data-no-resize="true">Passwort neu setzen</th>
                        <th data-col-key="user_delete" data-no-resize="true">Löschen</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($users as $u): ?>
                        <tr>
                          <td><?php echo escape((string)$u['id']); ?></td>
                          <td><?php echo escape((string)$u['username']); ?></td>
                          <td>
                            <form method="post" action="admin.php#users" class="users-inline-form">
                              <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                              <input type="hidden" name="user_action" value="update_role" />
                              <input type="hidden" name="user_id" value="<?php echo escape((string)$u['id']); ?>" />
                              <select name="role">
                                <option value="admin" <?php echo $u['role'] === 'admin' ? 'selected' : ''; ?>>Admin</option>
                                <option value="cashier" <?php echo $u['role'] === 'cashier' ? 'selected' : ''; ?>>Kasse</option>
                                <option value="orga" <?php echo $u['role'] === 'orga' ? 'selected' : ''; ?>>Orga/Bahn</option>
                                <option value="viewer" <?php echo $u['role'] === 'viewer' ? 'selected' : ''; ?>>Nur Lesen</option>
                              </select>
                              <button class="btn btn-secondary users-action-btn" type="submit" title="Speichert die ausgewählte Rolle für diesen Benutzer">
                                <span class="participant-action-icon" aria-hidden="true">&#128190;</span>
                              </button>
                            </form>
                          </td>
                          <td>
                            <form method="post" action="admin.php#users" class="users-inline-form">
                              <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                              <input type="hidden" name="user_action" value="update_password" />
                              <input type="hidden" name="user_id" value="<?php echo escape((string)$u['id']); ?>" />
                              <input type="password" name="password" placeholder="Neues Passwort" autocomplete="new-password" required />
                              <button class="btn btn-primary users-action-btn" type="submit" title="Setzt das Passwort dieses Benutzers auf das eingegebene neue Passwort">
                                <span class="participant-action-icon" aria-hidden="true">&#128273;</span>
                              </button>
                            </form>
                          </td>
                          <td>
                            <form method="post" action="admin.php#users" class="users-delete-form">
                              <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                              <input type="hidden" name="user_action" value="delete_user" />
                              <input type="hidden" name="user_id" value="<?php echo escape((string)$u['id']); ?>" />
                              <button class="btn btn-yellow users-action-btn" type="submit" data-confirm="Nutzer wirklich löschen?" title="Löscht diesen Benutzer dauerhaft (mit Bestätigung)">
                                <span class="participant-action-icon" aria-hidden="true">&#128465;</span>
                              </button>
                            </form>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <?php if ($can_manage_teams): ?>
            <div id="teams_manage" class="panel admin-section admin-anchor-target u-mb-12" data-admin-section-title="Teams"  hidden>
              <h2 class="u-m-block-10">Teams</h2>

              <?php if ($team_error !== ''): ?>
                <div class="alert alert-error"><strong>Fehler:</strong> <?php echo escape($team_error); ?></div>
              <?php endif; ?>
              <?php if ($team_success !== ''): ?>
                <div class="alert alert-success"><strong>Erfolg:</strong> <?php echo escape($team_success); ?></div>
              <?php endif; ?>

              <form class="reg-form admin-anchor-target u-mt-12" id="teams_create" data-admin-anchor-label="Team anlegen" method="post" action="admin.php#teams_manage" >
                <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                <input type="hidden" name="team_action" value="create_team" />
                <div class="grid">
                  <div class="field grid-full" >
                    <label for="team_create_name">Neues Team anlegen</label>
                    <div class="u-flex-center-full">
                      <input id="team_create_name" name="team_name" type="text" placeholder="Teamname" class="u-flex-1" />
                      <button class="btn btn-primary u-nowrap" type="submit"  title="Erstellt ein neues Team mit dem eingegebenen Namen">Team anlegen</button>
                    </div>
                  </div>
                </div>
              </form>

              <?php if (count($teams_overview) > 0): ?>
                <div class="table-wrap admin-anchor-target u-mt-12" id="teams_table_anchor" data-admin-anchor-label="Teamübersicht" >
                  <table class="data-table" id="teams_table">
                    <thead>
                      <tr>
                        <th data-col-key="team_name">Team</th>
                        <th data-col-key="team_members">Mitglieder</th>
                        <th data-col-key="team_actions" data-no-resize="true">Aktion</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($teams_overview as $t): ?>
                        <tr>
                          <td><?php echo escape((string)$t['name']); ?></td>
                          <td><?php echo escape((string)$t['members']); ?></td>
                          <td>
                            <div class="participant-actions-wrap">
                              <button
                                type="button"
                                class="btn btn-small btn-secondary btn-team-manage"
                                data-team="<?php echo escape((string)$t['name']); ?>"
                                aria-label="Mitglieder verwalten"
                                title="Mitglieder verwalten"
                              ><span class="participant-action-icon" aria-hidden="true">&#128101;</span></button>
                            </div>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php else: ?>
                <div class="hint u-mt-12" >Noch keine Teams vorhanden.</div>
              <?php endif; ?>
            </div>

            <div id="modal_team_manage" class="modal-overlay" aria-hidden="true">
              <div class="modal-panel modal-panel--720" role="dialog" aria-modal="true" aria-labelledby="team_manage_title" tabindex="-1" >
                <div class="modal-header">
                  <h2 class="modal-title" id="team_manage_title">Team: <span id="team_manage_name"></span></h2>
                  <button class="modal-close" type="button" data-modal-close title="Schließt dieses Dialogfenster">Schließen</button>
                </div>

                <div class="u-flex-wrap-mt-12">
                  <button id="team_manage_rename" type="button" class="btn btn-secondary" title="Benennt das aktuelle Team um">Umbenennen</button>
                  <button id="team_manage_delete" type="button" class="btn btn-secondary" title="Löscht das aktuelle Team (Mitglieder bleiben erhalten)">Löschen</button>
                </div>

                <div id="team_manage_msg" class="u-mt-12"></div>

                <div class="grid u-mt-12" >
                  <div class="field grid-full" >
                    <label for="team_unassigned_select">Teilnehmer ohne Team</label>
                    <div class="u-flex-gap-full">
                      <select id="team_unassigned_select" class="u-flex-1">
                        <option value="" selected>— Laden… —</option>
                      </select>
                      <button id="team_unassigned_add" type="button" class="btn btn-primary u-nowrap"  title="Fügt den ausgewählten Teilnehmer ohne Team diesem Team hinzu">Hinzufügen</button>
                    </div>
                  </div>
                  <div class="field grid-full" >
                    <label for="team_member_search">Teilnehmer suchen</label>
                    <input id="team_member_search" type="text" placeholder="Name oder Code…" autocomplete="off" />
                  </div>
                </div>

                <div class="grid u-mt-12" >
                  <div class="field">
                    <span class="field-label" id="team_members_label">Mitglieder im Team</span>
                    <div id="team_members_list" class="scrollbox u-maxh-240" aria-labelledby="team_members_label" ></div>
                  </div>
                  <div class="field">
                    <span class="field-label" id="team_search_label">Suchergebnisse</span>
                    <div id="team_search_list" class="scrollbox u-maxh-240" aria-labelledby="team_search_label" ></div>
                  </div>
                </div>
              </div>
            </div>
          <?php endif; ?>

          <?php if ($can_create_participant): ?>
            <div id="participants_create" class="panel admin-section admin-anchor-target u-mb-12" data-admin-section-title="Teilnehmer anlegen"  hidden>
              <h2 class="u-m-block-10">Teilnehmer anlegen</h2>

              <?php if ($participant_error !== ''): ?>
                <div class="alert alert-error"><strong>Fehler:</strong> <?php echo escape($participant_error); ?></div>
              <?php endif; ?>
              <?php if ($participant_success !== ''): ?>
                <div class="alert alert-success"><strong>Erfolg:</strong> <?php echo escape($participant_success); ?></div>
              <?php endif; ?>

              <form class="reg-form" method="post" action="admin.php">
                <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                <input type="hidden" name="participant_action" value="create" />
                <div class="grid admin-anchor-target" id="participants_create_masterdata" data-admin-anchor-label="Stammdaten">
                  <div class="field">
                    <label for="p_vorname">Vorname *</label>
                    <input id="p_vorname" name="vorname" type="text" required />
                  </div>
                  <div class="field">
                    <label for="p_nachname">Nachname *</label>
                    <input id="p_nachname" name="nachname" type="text" required />
                  </div>
                  <div class="field" role="radiogroup" aria-labelledby="volljaehrig_group_label">
                    <span class="field-label" id="volljaehrig_group_label">Volljährig *</span>
                    <div class="radio-row">
                      <input id="p_voll_1" type="radio" name="volljaehrig" value="1" required />
                      <label for="p_voll_1">Ja</label>
                    </div>
                    <div class="radio-row">
                      <input id="p_voll_0" type="radio" name="volljaehrig" value="0" required />
                      <label for="p_voll_0">Nein</label>
                    </div>
                  </div>
                  <div class="field">
                    <label for="p_geschlecht">Geschlecht</label>
                    <select id="p_geschlecht" name="geschlecht" required>
                      <option value="" selected disabled hidden>Bitte auswählen</option>
                      <option value="Männlich">Männlich</option>
                      <option value="Weiblich">Weiblich</option>
                      <option value="Divers">Divers</option>
                    </select>
                  </div>
                  <div class="field grid-full" >
                    <label for="team_select">Team</label>
                    <select id="team_select" name="team_select">
                      <option value="" selected>— Kein Team (Einzelkämpfer) —</option>
                      <?php foreach ($teams as $t): ?>
                        <option value="<?php echo escape((string)$t['id']); ?>"><?php echo escape((string)$t['name']); ?></option>
                      <?php endforeach; ?>
                      <option value="__NEW__">[ + Neues Team erstellen ]</option>
                    </select>

                    <div id="new_team_wrapper" class="field">
                      <label for="new_team_input">Neuer Teamname *</label>
                      <input id="new_team_input" name="new_team" type="text" />
                    </div>
                  </div>
                </div>

                <div class="actions">
                  <button class="btn btn-primary" type="submit" title="Erstellt einen neuen Teilnehmer mit den eingegebenen Daten">Teilnehmer anlegen</button>
                </div>
              </form>
            </div>
          <?php endif; ?>

          <?php if ($can_pay): ?>
            <div id="qr_scanner_container" class="modal-overlay" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="qr_scanner_title">
              <div class="modal-panel modal-panel--560" >
                <div class="modal-header">
                  <h2 id="qr_scanner_title" class="modal-title">QR Code scannen</h2>
                  <button id="btn_close_scan" type="button" class="modal-close" aria-label="Schließen" title="Schließt den QR-Scanner">&times;</button>
                </div>
                <div class="u-mt-16">
                  <p class="hint u-m-block-12" >Auf Mobilgeräten öffnet der Scanner jetzt direkt als Overlay und nutzt bevorzugt die Rückkamera.</p>
                  <div id="qr_reader" class="qr-reader"></div>
                  <div class="u-text-center-mt-12">
                    <button id="btn_stop_scan" type="button" class="btn btn-secondary" title="Bricht den QR-Scan-Vorgang ab">Abbrechen</button>
                  </div>
                </div>
              </div>
            </div>

            <div id="modalAssignNum" class="modal-overlay" role="dialog" aria-modal="true" aria-hidden="true">
              <div class="modal-panel modal-panel--500" >
                <div class="modal-header">
                  <h2 class="modal-title">Startnummer zuweisen</h2>
                  <button type="button" class="modal-close" data-modal-close aria-label="Schließen">&times;</button>
                </div>
                <div class="u-mt-16">
                  <p>Teilnehmer: <strong id="assign_name"></strong></p>
                  <div class="field u-mt-15" >
                    <label for="assign_num_input">Vorgeschlagene Nummer (oder Wunschnummer eingeben):</label>
                    <div class="num-step-row">
                      <button type="button" class="btn btn-secondary btn-num-step" data-num-target="assign_num_input" data-num-step="-1" title="Nummer um eins verringern">-</button>
                      <input type="number" id="assign_num_input" min="1" max="999" class="num-step-input" />
                      <button type="button" class="btn btn-secondary btn-num-step" data-num-target="assign_num_input" data-num-step="1" title="Nummer um eins erhöhen">+</button>
                    </div>
                  </div>
                  <input type="hidden" id="assign_code_input" />
                  <input type="hidden" id="assign_is_auto_scan" />
                  <div class="actions u-mt-24" >
                    <button class="btn btn-primary" id="btn_confirm_assign" title="Markiert den Teilnehmer als bezahlt und weist die Startnummer zu">Bezahlen &amp; Zuweisen</button>
                    <button class="btn btn-secondary" data-modal-close title="Bricht die Zuweisung ab und schließt den Dialog">Abbrechen</button>
                  </div>
                </div>
              </div>
            </div>
          <?php endif; ?>

          <!-- Dynamischer AJAX Container für Kasse -->
          <div id="ajax_kasse_result"></div>

          <?php if ($cash_error !== ''): ?>
            <div class="alert alert-error">
              <strong>Kasse:</strong> <?php echo escape($cash_error); ?>
            </div>
          <?php endif; ?>

          <?php if ($cash_success !== ''): ?>
            <div class="alert alert-success">
              <strong>Kasse:</strong> <?php echo escape($cash_success); ?>
            </div>
          <?php endif; ?>

          <?php if ($cash_row !== null): ?>
            <div class="panel u-mb-12" >
              <h2 class="u-m-block-10">Gefunden</h2>
              <div class="grid">
                <div><strong>Code:</strong> <?php echo escape(registration_code_format((string)$cash_row['code'])); ?></div>
                <div><strong>Status:</strong> <?php echo ((int)$cash_row['bezahlt'] === 1) ? 'Bezahlt' : 'Offen'; ?></div>
                <div><strong>Vorname:</strong> <?php echo escape((string)$cash_row['vorname']); ?></div>
                <div><strong>Nachname:</strong> <?php echo escape((string)$cash_row['nachname']); ?></div>
                <div><strong>Team:</strong> <?php echo ((string)($cash_row['teamname'] ?? '') !== '') ? escape((string)$cash_row['teamname']) : '—'; ?></div>
                <div><strong>Startnummer:</strong> <?php echo $cash_row['startnummer'] ? escape(str_pad((string)$cash_row['startnummer'], 3, '0', STR_PAD_LEFT)) : 'Keine'; ?></div>
                <div><strong>Anmeldung:</strong> <?php echo escape(date('d.m.Y H:i', strtotime((string)$cash_row['registriert_am']))); ?></div>
                <div class="grid-full hint" >
                  <!-- @doc-note Hier kann spaeter nicht personenbezogene Zusatzinfo fuer die Kasse erscheinen. -->
                  Tipp: Wenn jemand zweimal kassiert werden könnte, verhindert die "Bezahlt"-Markierung die zweite Buchung.
                </div>
              </div>

              <?php if ((int)$cash_row['bezahlt'] !== 1): ?>
                <?php if ($can_pay): ?>
                  <form method="post" action="admin.php?cash=1&amp;code=<?php echo urlencode((string)$cash_row['code']); ?>" class="u-mt-12">
                    <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                    <input type="hidden" name="code" value="<?php echo escape((string)$cash_row['code']); ?>" />
                    <button class="btn btn-wide" type="submit" name="mark_paid" value="1" title="Markiert den angezeigten Teilnehmer als bezahlt">Als bezahlt markieren</button>
                  </form>
                <?php else: ?>
                  <div class="hint u-mt-12" >Keine Berechtigung zum Kassieren.</div>
                <?php endif; ?>
              <?php else: ?>
                <div class="hint u-mt-12" >
                  Bezahlt am: <?php echo $cash_row['bezahlt_am'] ? escape(date('d.m.Y H:i', strtotime((string)$cash_row['bezahlt_am']))) : '—'; ?>
                </div>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <!-- @doc-section participant-list -->
          <!-- @doc-purpose Zeigt alle Teilnehmer mit Such-, Zahlungs- und Bearbeitungsaktionen in einer kompakten Tabelle. -->
          <!-- @doc-ui-flow participant-list-actions -->
          <!-- @doc-ui-step 1 Nutzer oeffnet den Bereich Teilnehmerliste. -->
          <!-- @doc-ui-step 2 In der letzten Spalte stehen kontextsensitive Aktionen wie Bearbeiten oder Loeschen bereit. -->
          <!-- @doc-ui-result Alle Kernaktionen fuer Teilnehmer bleiben direkt an der Tabellenzeile verfuegbar. -->
          <!-- @doc-note Standard ist die schlanke Listenansicht; admin.js kann sie anhand der
               gespeicherten Auswahl auf die Kachelansicht umschalten. -->
          <div id="participants_list" class="panel admin-section admin-anchor-target u-mt-12" data-admin-section-title="Teilnehmerliste" data-participant-view="list">
            <div class="u-flex-between u-mb-12">
              <h2 class="u-m-0">Teilnehmerliste</h2>
              <div class="participant-view-toggle" role="group" aria-label="Ansicht der Teilnehmerliste">
                <button type="button" class="participant-view-btn" data-participant-view-btn="cards" aria-pressed="false" title="Kachelansicht" aria-label="Kachelansicht"><span aria-hidden="true">&#9638;</span></button>
                <button type="button" class="participant-view-btn" data-participant-view-btn="list" aria-pressed="true" title="Listenansicht" aria-label="Listenansicht"><span aria-hidden="true">&#9776;</span></button>
              </div>
            </div>
            <div class="table-wrap admin-anchor-target" id="participants_list_table" data-admin-anchor-label="Tabelle">
              <table class="data-table" id="participants_table" data-table-version="participants-v2">
                <thead>
                  <tr>
                    <th data-col-key="participant_id">#</th>
                    <th data-col-key="participant_code">Token</th>
                    <th data-col-key="participant_lastname">Nachname</th>
                    <th data-col-key="participant_firstname">Vorname</th>
                    <th data-col-key="participant_adult">Volljährig?</th>
                    <th data-col-key="participant_gender">Geschlecht</th>
                    <th data-col-key="participant_team">Team</th>
                    <th data-col-key="participant_number">Nummer</th>
                    <th data-col-key="participant_laps" data-label="Bahnen">Bahnen</th>
                    <th data-col-key="participant_registered_at">Anmeldung</th>
                    <th class="participant-paid-head" data-col-key="participant_paid" data-no-resize="true" data-default-width="108">Bezahlt?</th>
                    <?php if ($can_edit_participants || $can_delete_participants): ?>
                      <th class="participant-actions-head" data-col-key="participant_actions" data-no-resize="true" data-default-width="132">Aktion</th>
                    <?php endif; ?>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($rows as $r): ?>
                    <tr data-participant-id="<?php echo escape((string)$r['id']); ?>">
                      <td data-col-key="participant_id" data-label="ID"><?php echo escape((string)$r['id']); ?></td>
                      <td data-col-key="participant_code" data-label="Token"><?php echo escape(registration_code_format((string)$r['code'])); ?></td>
                      <td data-col-key="participant_lastname"><?php echo escape((string)$r['nachname']); ?></td>
                      <td data-col-key="participant_firstname"><?php echo escape((string)$r['vorname']); ?></td>
                      <td data-col-key="participant_adult" data-label="Volljährig"><?php echo ((int)$r['volljaehrig'] === 1) ? 'Ja' : 'Nein'; ?></td>
                      <td data-col-key="participant_gender" data-label="Geschlecht"><?php echo escape((string)$r['geschlecht']); ?></td>
                      <td data-col-key="participant_team" data-label="Team"><?php echo ($r['teamname'] ?? '') !== '' ? escape((string)$r['teamname']) : ''; ?></td>
                      <td data-col-key="participant_number"><?php echo $r['startnummer'] ? escape(str_pad((string)$r['startnummer'], 3, '0', STR_PAD_LEFT)) : '—'; ?></td>
                      <td data-col-key="participant_laps" data-label="Bahnen"><button type="button" class="link-btn btn-participant-lanes" data-id="<?php echo escape((string)$r['id']); ?>" data-name="<?php echo escape(trim((string)($r['vorname'] ?? '') . ' ' . (string)($r['nachname'] ?? ''))); ?>" title="Bahnen je Zeitfenster anzeigen"><?php echo (int)($bahnSums[(int)$r['id']] ?? 0); ?></button></td>
                      <td data-col-key="participant_registered_at" data-label="Anmeldung"><?php echo escape(date('d.m.Y H:i', strtotime((string)$r['registriert_am']))); ?></td>
                      <td class="participant-paid-cell" data-col-key="participant_paid" data-label="Bezahlt">
                        <?php if ((int)$r['bezahlt'] === 1): ?>
                          <span class="participant-paid-status is-paid" aria-label="Bezahlt" title="Bezahlt">
                            <span class="participant-paid-icon is-paid" aria-hidden="true">&#10003;</span>
                          </span>
                        <?php else: ?>
                          <?php if ($can_pay): ?>
                            <button class="btn btn-small btn-secondary participant-paid-action btn-ajax-mark-paid" data-code="<?php echo escape($r['code']); ?>" data-name="<?php echo escape($r['vorname'] . ' ' . $r['nachname']); ?>" aria-label="Offen, als bezahlt markieren" title="Offen, als bezahlt markieren">
                              <span class="participant-paid-icon is-unpaid" aria-hidden="true">&#10005;</span>
                            </button>
                          <?php else: ?>
                            <span class="participant-paid-status is-unpaid" aria-label="Offen" title="Offen">
                              <span class="participant-paid-icon is-unpaid" aria-hidden="true">&#10005;</span>
                            </span>
                          <?php endif; ?>
                        <?php endif; ?>
                      </td>
                      <?php if ($can_edit_participants || $can_delete_participants): ?>
                        <td class="participant-actions-cell" data-col-key="participant_actions">
                          <div class="participant-actions-wrap">
                            <?php if ($can_edit_participants): ?>
                              <button
                                type="button"
                                class="btn btn-small btn-secondary btn-participant-edit"
                                data-id="<?php echo escape((string)$r['id']); ?>"
                                data-vorname="<?php echo escape((string)$r['vorname']); ?>"
                                data-nachname="<?php echo escape((string)$r['nachname']); ?>"
                                data-volljaehrig="<?php echo escape((string)((int)$r['volljaehrig'])); ?>"
                                data-geschlecht="<?php echo escape((string)$r['geschlecht']); ?>"
                                data-team-id="<?php echo escape((string)((int)($r['team_id'] ?? 0))); ?>"
                                data-teamname="<?php echo escape((string)($r['teamname'] ?? '')); ?>"
                                aria-label="Teilnehmer bearbeiten"
                                title="Bearbeiten"
                              ><span class="participant-action-icon" aria-hidden="true">&#9998;</span></button>
                            <?php endif; ?>
                            <?php if ($can_delete_participants): ?>
                              <button
                                type="button"
                                class="btn btn-small btn-yellow btn-participant-delete"
                                data-id="<?php echo escape((string)$r['id']); ?>"
                                data-name="<?php echo escape(trim((string)$r['vorname'] . ' ' . (string)$r['nachname'])); ?>"
                                aria-label="Teilnehmer löschen"
                                title="Löschen"
                              ><span class="participant-action-icon" aria-hidden="true">&#128465;</span></button>
                            <?php endif; ?>
                          </div>
                        </td>
                      <?php endif; ?>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>

          <?php if ($can_edit_participants): ?>
            <div class="modal-overlay" id="modal_participant_edit" aria-hidden="true">
              <div class="modal-panel modal-panel--560" role="dialog" aria-modal="true" aria-labelledby="participant_edit_title" tabindex="-1" >
                <div class="modal-header">
                  <h2 class="modal-title" id="participant_edit_title">Teilnehmer bearbeiten</h2>
                  <button class="modal-close" type="button" data-modal-close title="Schließt dieses Dialogfenster">Schließen</button>
                </div>

                <div id="participant_edit_msg" class="u-mt-12"></div>

                <form id="participant_edit_form" class="reg-form u-mt-12" >
                  <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />
                  <input type="hidden" name="ajax_action" value="update_participant" />
                  <input type="hidden" name="id" id="participant_edit_id" value="" />

                  <div class="grid u-align-end-grid" >
                    <div class="field">
                      <label for="participant_edit_vorname">Vorname</label>
                      <input id="participant_edit_vorname" name="vorname" type="text" required />
                    </div>
                    <div class="field">
                      <label for="participant_edit_nachname">Nachname</label>
                      <input id="participant_edit_nachname" name="nachname" type="text" required />
                    </div>
                    <div class="field">
                      <label for="participant_edit_volljaehrig">Volljährig?</label>
                      <select id="participant_edit_volljaehrig" name="volljaehrig" required>
                        <option value="">Bitte wählen</option>
                        <option value="1">Ja</option>
                        <option value="0">Nein</option>
                      </select>
                    </div>
                    <div class="field">
                      <label for="participant_edit_geschlecht">Geschlecht</label>
                      <select id="participant_edit_geschlecht" name="geschlecht" required>
                        <option value="">Bitte wählen</option>
                        <option value="Männlich">Männlich</option>
                        <option value="Weiblich">Weiblich</option>
                        <option value="Divers">Divers</option>
                      </select>
                    </div>
                    <div class="field grid-full" >
                      <label for="participant_edit_team_select">Team</label>
                      <select id="participant_edit_team_select" name="team_select">
                        <option value="" selected>— Kein Team (Einzelkämpfer) —</option>
                        <?php foreach ($teams as $t): ?>
                          <option value="<?php echo escape((string)$t['id']); ?>"><?php echo escape((string)$t['name']); ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                  </div>

                  <div class="actions">
                    <button class="btn btn-primary" type="submit" title="Speichert die Änderungen im Dialog">Speichern</button>
                    <button class="btn btn-secondary" type="button" data-modal-close title="Verwirft die Änderungen und schließt den Dialog">Abbrechen</button>
                  </div>
                </form>

                <!-- @doc-section participant-lane-windows -->
                <!-- @doc-purpose Zeigt die gespiegelten Bahnen des Teilnehmers aufgeteilt nach Zeitfenstern (Urkundengrundlage). -->
                <div id="participant_edit_lane_windows" class="u-mt-16"></div>
              </div>
            </div>
          <?php endif; ?>

          <!-- @doc-section participant-lanes-modal -->
          <!-- @doc-purpose Zeigt allen angemeldeten Rollen die gespiegelten Bahnen je Zeitfenster als schreibgeschuetzte Detailansicht (Urkundengrundlage). -->
          <div class="modal-overlay" id="modal_participant_lanes" aria-hidden="true">
            <div class="modal-panel modal-panel--640" role="dialog" aria-modal="true" aria-labelledby="participant_lanes_title" tabindex="-1" >
              <div class="modal-header">
                <h2 class="modal-title" id="participant_lanes_title">Bahnen je Zeitfenster</h2>
                <button class="modal-close" type="button" data-modal-close title="Schließt dieses Dialogfenster">Schließen</button>
              </div>
              <div class="hint u-mt-8" id="participant_lanes_subtitle" ></div>
              <div id="participant_lanes_body" class="u-mt-12"></div>
            </div>
          </div>

          <?php if ($can_admin_pages): ?>
            <div id="audit" class="panel admin-section admin-anchor-target u-mt-12" data-admin-section-title="Audit Log"  hidden>
              <h2 class="u-m-block-10">Audit Log</h2>
              <p class="muted u-m-block-12" >
                Letzte Änderungen (INSERT/UPDATE/DELETE) an Teilnehmern, Startnummern und Nutzern.
              </p>

              <div class="grid grid-4 admin-anchor-target" id="audit_filters" data-admin-anchor-label="Filter">
                <div class="field">
                  <label for="audit_table">Tabelle</label>
                  <select id="audit_table">
                    <option value="all">Alle</option>
                    <option value="teilnehmer">teilnehmer</option>
                    <option value="startnummern">startnummern</option>
                    <option value="users">users</option>
                  </select>
                </div>
                <div class="field">
                  <label for="audit_action">Aktion</label>
                  <select id="audit_action">
                    <option value="all">Alle</option>
                    <option value="INSERT">INSERT</option>
                    <option value="UPDATE">UPDATE</option>
                    <option value="DELETE">DELETE</option>
                  </select>
                </div>
                <div class="field">
                  <label for="audit_user">User</label>
                  <input id="audit_user" type="text" placeholder="z.B. Admin, cashier …" />
                </div>
                <div class="field">
                  <label for="audit_q">Suchtext</label>
                  <input id="audit_q" type="text" placeholder="ID, Name, JSON …" />
                </div>
                <div class="field">
                  <label for="audit_from">Von</label>
                  <input id="audit_from" type="datetime-local" />
                </div>
                <div class="field">
                  <label for="audit_to">Bis</label>
                  <input id="audit_to" type="datetime-local" />
                </div>
              </div>

              <div class="u-flex-wrap-center u-mt-12">
                <button class="btn btn-primary" type="button" id="audit_reload" title="Lädt das Ereignisprotokoll neu">Neu laden</button>
                <button class="btn btn-secondary" type="button" id="audit_more" title="Lädt weitere ältere Protokolleinträge">Mehr laden</button>
                <button class="btn btn-secondary" type="button" id="audit_clear_table" title="Leert nur die aktuell angezeigte Tabelle (nicht die Datenbank)">Tabelle leeren</button>
                <button class="btn btn-secondary" type="button" id="audit_clear_all" title="Löscht alle Protokolleinträge dauerhaft aus der Datenbank">Alle Logs leeren</button>
                <label class="u-option-row">
                  <input type="checkbox" id="audit_auto" />
                  Auto‑Refresh
                </label>
                <div id="audit_status" class="muted u-ml-auto" ></div>
              </div>

              <div class="table-wrap admin-anchor-target u-mt-12" id="audit_entries" data-admin-anchor-label="Einträge" >
                <table class="data-table audit-table" id="audit_table_view">
                  <thead>
                    <tr>
                      <th data-col-key="audit_time">Zeit</th>
                      <th data-col-key="audit_table">Tabelle</th>
                      <th data-col-key="audit_action">Aktion</th>
                      <th data-col-key="audit_pk">PK</th>
                      <th data-col-key="audit_user">User</th>
                      <th data-col-key="audit_changes">Änderungen</th>
                      <th data-col-key="audit_details" data-no-resize="true">Details</th>
                      <th data-col-key="audit_delete" data-no-resize="true">Löschen</th>
                    </tr>
                  </thead>
                  <tbody id="audit_tbody">
                    <tr>
                      <td colspan="8" class="muted">Lade …</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <button id="audit_modal_open" type="button" data-modal-open="modal_audit_detail" class="u-hidden"></button>
            </div>

            <div class="modal-overlay" id="modal_audit_detail" aria-hidden="true">
              <div class="modal-panel" role="dialog" aria-modal="true" aria-labelledby="modal_audit_title" tabindex="-1">
                <div class="modal-header">
                  <h2 class="modal-title" id="modal_audit_title">Audit‑Eintrag</h2>
                  <button class="modal-close" type="button" data-modal-close title="Schließt dieses Dialogfenster">Schließen</button>
                </div>

                <div id="audit_meta" class="grid u-mt-12 u-grid-2" ></div>

                <div class="modal-section-title">Änderungen</div>
                <div id="audit_changed" class="check-text"></div>

                <div class="modal-section-title">Alt</div>
                <pre id="audit_old" class="audit-json">—</pre>

                <div class="modal-section-title">Neu</div>
                <pre id="audit_new" class="audit-json">—</pre>
              </div>
            </div>
        <?php endif; ?>
                    </div>
                    <iframe id="admin_content_iframe" class="admin-content-iframe" title="Admin-Unterseite" loading="lazy" hidden></iframe>
                  </div>
                </div>
              </section>
            </div>
          </div>
        <?php endif; ?>

        <footer class="site-footer">
          <picture>
            <source type="image/webp" srcset="<?php echo escape($assetBase . '/assets/check_deck_logo.webp'); ?> 1600w" sizes="200px" />
            <img src="<?php echo escape($assetBase . '/assets/check_deck_logo.jpg'); ?>" alt="Check Deck – Dein Eventmanager" class="site-footer-logo" width="1600" height="893" decoding="async" />
          </picture>
          <p><?php echo escape(EVENT_NAME); ?> – <?php echo escape(ORG_NAME); ?></p>
          <p><a class="link-btn" href="impressum.php">Impressum</a></p>
        </footer>
      </div>
    </div>
    <script charset="utf-8" src="<?php echo escape($assetBase . '/assets/app.js'); ?>?v=<?php echo escape(app_asset_version('assets/app.js')); ?>"></script>
    <script src="<?php echo escape($assetBase . '/assets/admin.js'); ?>?v=<?php echo escape(app_asset_version('assets/admin.js')); ?>"></script>
    <?php echo bug_report_fab($pdo); ?>
  </body>
</html>
