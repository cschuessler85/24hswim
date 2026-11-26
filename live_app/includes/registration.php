<?php
/**
 * @doc-file
 * @doc-id live_app.includes.registration
 * @doc-kind shared-library
 * @doc-purpose Buendelt Teilnehmererstellung, Registrierungscodes, Team-Verwaltung, Startnummernvergabe und Anmelde-Benachrichtigungen.
 * @doc-entry Wird von includes/functions.php per require_once eingebunden.
 * @doc-input PDO, roh eingegebene Teilnehmer-/Teamdaten und Umgebungsvariablen.
 * @doc-output Funktionen zur Teilnehmer- und Teamverwaltung inklusive Startnummernvergabe.
 * @doc-side-effects Schreibt in die Datenbank (Teilnehmer, Teams, Startnummern) und kann Benachrichtigungen senden.
 * @doc-note ARCH-01: Aus der frueheren Monolithdatei includes/functions.php ausgelagertes Themenmodul;
 *           functions.php bindet es per require_once ein (abwaertskompatibel).
 */
declare(strict_types=1);

// @doc-section notifications
// @doc-purpose Sendet optionale Benachrichtigungen an externe Kanäle, wenn neue Anmeldungen eingehen.
/**
 * @doc-function live_app.includes.registration.push_notify_new_registration
 * @doc-purpose Meldet eine neue Anmeldung datensparsam an einen explizit konfigurierten ntfy-Kanal.
 * @doc-return void
 * @doc-note SEC-11: Der Versand erfolgt ausschliesslich, wenn NTFY_TOPIC und NTFY_URL bewusst gesetzt sind.
 *           Der frueher hartcodierte Default https://ntfy.sh entfaellt, damit ohne explizite Konfiguration
 *           keine Uebermittlung an Dritte (Drittland) stattfindet.
 * @doc-note Es werden keine personenbezogenen Daten (Vor-/Nachname, Team) uebertragen; die Meldung ist rein
 *           ereignisbezogen. Versandfehler werden bewusst ignoriert.
 *
 * @return void
 */
function push_notify_new_registration(): void
{
    $topic = trim((string)(getenv('NTFY_TOPIC') ?: ($_ENV['NTFY_TOPIC'] ?? '')));
    $baseUrl = trim((string)(getenv('NTFY_URL') ?: ($_ENV['NTFY_URL'] ?? '')));
    if ($topic === '' || $baseUrl === '') {
        return;
    }

    $title = 'Neue Anmeldung';
    $message = 'Neue Anmeldung eingegangen.';

    $token = trim((string)(getenv('NTFY_TOKEN') ?: ($_ENV['NTFY_TOKEN'] ?? '')));
    $url = rtrim($baseUrl, '/') . '/' . rawurlencode($topic);

    $headerTitle = preg_replace("/[\r\n]+/", ' ', $title);
    $headers = [
        'Content-Type: text/plain; charset=utf-8',
        'Title: ' . $headerTitle,
    ];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . preg_replace("/[\r\n]+/", '', $token);
    }

    try {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $message);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 3);
            curl_exec($ch);
            curl_close($ch);
            return;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $message,
                'timeout' => 3,
            ],
        ]);
        @file_get_contents($url, false, $context);
    } catch (Throwable $e) {
        return;
    }
}

// @doc-section registration-codes
// @doc-purpose Erzeugt, normalisiert und prueft abtippfreundliche Registrierungscodes inklusive Prüfziffer.
/**
 * @doc-function live_app.includes.registration.registration_code_alphabet
 * @doc-purpose Liefert das abtippfreundliche Zeichenalphabet fuer Registrierungscodes.
 * @doc-return string Alphabet ohne verwechselbare Zeichen (kein 0/O/1/I).
 *
 * @return string Alphabet ohne verwechselbare Zeichen (kein 0/O/1/I).
 */
function registration_code_alphabet(): string
{
    return '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
}

/**
 * @doc-function live_app.includes.registration.registration_code_normalize
 * @doc-purpose Vereinheitlicht einen Registrierungscode auf Grossbuchstaben ohne Trennzeichen.
 * @doc-param string $code Roh-Code.
 * @doc-return string Normalisierter Code.
 *
 * @param string $code Roh-Code.
 * @return string Normalisierter Code.
 */
function registration_code_normalize(string $code): string
{
    $c = strtoupper($code);
    $c = preg_replace('/[^A-Z0-9]/', '', $c);
    return is_string($c) ? $c : '';
}

/**
 * @doc-function live_app.includes.registration.registration_name_normalize
 * @doc-purpose Bereinigt einen Namensstring und begrenzt dessen Laenge.
 * @doc-param string $name Roh-Name.
 * @doc-param int $maxLen Maximale Laenge; 0 bedeutet keine Begrenzung.
 * @doc-return string Bereinigter Name.
 *
 * @param string $name Roh-Name.
 * @param int $maxLen Maximale Laenge; 0 bedeutet keine Begrenzung.
 * @return string Bereinigter Name.
 */
function registration_name_normalize(string $name, int $maxLen = 100): string
{
    $name = trim($name);
    $name = preg_replace('/\s+/u', ' ', $name);
    $name = is_string($name) ? $name : '';
    if ($maxLen > 0) {
        $name = safe_substr($name, 0, $maxLen);
    }
    return $name;
}

/**
 * @doc-function live_app.includes.registration.registration_code_format
 * @doc-purpose Formatiert einen Registrierungscode in Vierergruppen fuer die Anzeige.
 * @doc-param string $code Roh-Code.
 * @doc-return string Formatierter Code mit Bindestrichen oder leerer String.
 *
 * @param string $code Roh-Code.
 * @return string Formatierter Code mit Bindestrichen oder leerer String.
 */
function registration_code_format(string $code): string
{
    $c = registration_code_normalize($code);
    if ($c === '') {
        return '';
    }
    $parts = str_split($c, 4);
    return implode('-', $parts);
}

/**
 * @doc-function live_app.includes.registration.luhn_mod_n_check_char
 * @doc-purpose Berechnet die Luhn-Mod-N-Pruefziffer fuer einen Code-Rumpf.
 * @doc-param string $body Code-Rumpf ohne Pruefziffer.
 * @doc-param string $alphabet Verwendetes Zeichenalphabet.
 * @doc-return string Berechnete Pruefziffer.
 * @doc-throws RuntimeException Wenn das Alphabet zu kurz ist oder ein Zeichen nicht im Alphabet vorkommt.
 *
 * @param string $body Code-Rumpf ohne Pruefziffer.
 * @param string $alphabet Verwendetes Zeichenalphabet.
 * @return string Berechnete Pruefziffer.
 * @throws RuntimeException Wenn das Alphabet zu kurz ist oder ein Zeichen ungueltig ist.
 */
function luhn_mod_n_check_char(string $body, string $alphabet): string
{
    $n = strlen($alphabet);
    if ($n < 2) {
        throw new RuntimeException('Alphabet zu kurz.');
    }

    $factor = 2;
    $sum = 0;

    for ($i = strlen($body) - 1; $i >= 0; $i--) {
        $ch = $body[$i];
        $codePoint = strpos($alphabet, $ch);
        if ($codePoint === false) {
            throw new RuntimeException('Ungültiges Zeichen im Code.');
        }

        $addend = $factor * $codePoint;
        $factor = ($factor === 2) ? 1 : 2;
        $addend = intdiv($addend, $n) + ($addend % $n);
        $sum += $addend;
    }

    $remainder = $sum % $n;
    $checkCodePoint = ($n - $remainder) % $n;
    return $alphabet[$checkCodePoint];
}

/**
 * @doc-function live_app.includes.registration.registration_code_generate
 * @doc-purpose Erzeugt einen neuen Registrierungscode mit angehaengter Pruefziffer.
 * @doc-param int $random_len Anzahl der Zufallszeichen im Rumpf.
 * @doc-return string Vollstaendiger Code inklusive Pruefziffer.
 *
 * @param int $random_len Anzahl der Zufallszeichen im Rumpf.
 * @return string Vollstaendiger Code inklusive Pruefziffer.
 */
function registration_code_generate(int $random_len = 9): string
{
    // @doc-note Der Code bleibt bewusst abtippfreundlich.
    // @doc-note Verwechslungszeichen wie 0/O oder 1/I werden vermieden.
    // @doc-note Eine abschliessende Pruefziffer erkennt typische Tipp- und Uebertragungsfehler.
    $alphabet = registration_code_alphabet();
    $body = '';
    for ($i = 0; $i < $random_len; $i++) {
        $body .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    $check = luhn_mod_n_check_char($body, $alphabet);
    return $body . $check;
}

/**
 * @doc-function live_app.includes.registration.registration_code_is_valid
 * @doc-purpose Prueft die Gueltigkeit eines Registrierungscodes anhand seiner Pruefziffer.
 * @doc-param string $code Zu pruefender Code.
 * @doc-return bool True, wenn der Code formal gueltig ist.
 *
 * @param string $code Zu pruefender Code.
 * @return bool True, wenn der Code formal gueltig ist.
 */
function registration_code_is_valid(string $code): bool
{
    $alphabet = registration_code_alphabet();
    $c = registration_code_normalize($code);
    if (strlen($c) < 2) {
        return false;
    }
    $body = substr($c, 0, -1);
    $check = substr($c, -1);

    try {
        return $check === luhn_mod_n_check_char($body, $alphabet);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * @doc-function live_app.includes.registration.registration_create_participant
 * @doc-purpose Legt einen neuen Teilnehmer nach einheitlicher Validierung, Dublettenpruefung und Team-Anlage an.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param array $input Rohwerte der Anmeldung (vorname, nachname, volljaehrig, geschlecht, team_select,
 *                    new_team, bildton_ok, consent_ok).
 * @doc-return array Ergebnis mit 'success' (bool), 'error' (string), 'code' (string) sowie den Normalwerten
 *               'vorname', 'nachname', 'volljaehrig', 'geschlecht' und 'teamname'.
 * @doc-throws PDOException Wenn ein Fehler ausserhalb der Code-Kollision (SQLSTATE 23000) auftritt.
 * @doc-note ARCH-09: Gemeinsame Erstelllogik fuer die oeffentliche Anmeldung (index.php) und die interne
 *           Admin-Erfassung (admin.php). Ein neues Team wird erst nach vollstaendiger Validierung und
 *           Dublettenpruefung angelegt (ARCH-15). Der Bezahl-Code wird mit begrenztem Kollisions-Retry erzeugt.
 * @doc-note Die (optionale) Foto-/Ton-Einwilligung ist freiwillig (Art. 7 Abs. 4 DSGVO) und blockiert nur
 *           ueber 'consent_ok' (Teilnahmebedingungen und Datenschutz).
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param array $input Rohwerte der Anmeldung.
 * @return array Ergebnis der Anlage.
 */
function registration_create_participant(PDO $pdo, array $input): array
{
    $vorname = registration_name_normalize((string)($input['vorname'] ?? ''), 100);
    $nachname = registration_name_normalize((string)($input['nachname'] ?? ''), 100);
    $volljaehrigRaw = $input['volljaehrig'] ?? null;
    $geschlecht = (string)($input['geschlecht'] ?? '');
    $teamSelectRaw = $input['team_select'] ?? '';
    $newTeam = $input['new_team'] ?? null;
    $bildtonOk = !empty($input['bildton_ok']);
    $consentOk = !empty($input['consent_ok']);

    $volljaehrig = null;
    if ($volljaehrigRaw === '1' || $volljaehrigRaw === '0') {
        $volljaehrig = (int)$volljaehrigRaw;
    }

    $result = [
        'success' => false,
        'error' => '',
        'code' => '',
        'vorname' => $vorname,
        'nachname' => $nachname,
        'volljaehrig' => $volljaehrig,
        'geschlecht' => $geschlecht,
        'teamname' => '',
    ];

    $teamSelect = $teamSelectRaw === null ? '' : (string)$teamSelectRaw;
    $teamId = null;
    $teamname = null;
    $teamNeedsCreate = false;
    if ($teamSelect === '__NEW__') {
        // @doc-note ARCH-15: Teamnamen nur normalisieren; das Team wird erst nach erfolgreicher Validierung angelegt.
        $teamname = team_name_normalize($newTeam);
        $teamNeedsCreate = $teamname !== null;
    } elseif ($teamSelect !== '' && ctype_digit($teamSelect)) {
        $teamId = (int)$teamSelect;
        $teamname = team_get_name_by_id($pdo, $teamId);
        if ($teamname === null) {
            $teamId = null;
        }
    }

    if ($vorname === '' || $nachname === '') {
        $result['error'] = 'Bitte Vorname und Nachname ausfüllen.';
        return $result;
    }
    if ($volljaehrig === null) {
        $result['error'] = 'Bitte den Altersstatus auswählen.';
        return $result;
    }
    if (!in_array($geschlecht, ['Männlich', 'Weiblich', 'Divers'], true)) {
        $result['error'] = 'Bitte ein Geschlecht auswählen.';
        return $result;
    }
    if ($teamSelect === '__NEW__' && $teamname === null) {
        $result['error'] = 'Bitte einen Teamnamen eingeben oder ein bestehendes Team wählen.';
        return $result;
    }
    if ($teamSelect !== '' && $teamSelect !== '__NEW__' && !ctype_digit($teamSelect)) {
        $result['error'] = 'Bitte ein gültiges Team wählen.';
        return $result;
    }
    if ($teamSelect !== '' && $teamSelect !== '__NEW__' && $teamId === null) {
        $result['error'] = 'Bitte ein gültiges Team wählen.';
        return $result;
    }
    if (!$consentOk) {
        $result['error'] = 'Bitte Teilnahmebedingungen und Datenschutzerklärung akzeptieren.';
        return $result;
    }

    $dup = $pdo->prepare('SELECT 1 FROM teilnehmer WHERE vorname = :vorname AND nachname = :nachname LIMIT 1');
    $dup->execute([':vorname' => $vorname, ':nachname' => $nachname]);
    if ((int)$dup->fetchColumn() === 1) {
        $result['error'] = 'Mit diesem Vor- und Nachnamen existiert bereits eine Anmeldung. Bitte nutze deinen bestehenden Screenshot/Code oder melde dich an der Kasse.';
        return $result;
    }

    // @doc-note ARCH-15: Neues Team erst nach vollstaendiger Validierung und Dublettenpruefung anlegen.
    if ($teamNeedsCreate && $teamname !== null) {
        $teamId = team_get_or_create_id($pdo, $teamname);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO teilnehmer (code, vorname, nachname, volljaehrig, geschlecht, team_id, teamname, teilnahmebedingungen_akzeptiert, dsgvo_akzeptiert, bild_ton_akzeptiert)
         VALUES (:code, :vorname, :nachname, :volljaehrig, :geschlecht, :team_id, :teamname, :teilnahme, :dsgvo, :bildton)'
    );

    $code = '';
    for ($tries = 0; $tries < 6; $tries++) {
        $code = registration_code_generate(9);
        try {
            $stmt->execute([
                ':code' => $code,
                ':vorname' => $vorname,
                ':nachname' => $nachname,
                ':volljaehrig' => $volljaehrig,
                ':geschlecht' => $geschlecht,
                ':team_id' => $teamId,
                ':teamname' => $teamname,
                ':teilnahme' => 1,
                ':dsgvo' => 1,
                ':bildton' => $bildtonOk ? 1 : 0,
            ]);
            $result['success'] = true;
            $result['code'] = $code;
            $result['teamname'] = (string)($teamname ?? '');
            return $result;
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                continue;
            }
            throw $e;
        }
    }

    $result['error'] = 'Anmeldung konnte nicht abgeschlossen werden. Bitte erneut versuchen.';
    return $result;
}

// @doc-section team-helpers
// @doc-purpose Vereinheitlicht Teamnamen und kapselt Team-Lookups beziehungsweise automatische Team-Anlage.
/**
 * @doc-function live_app.includes.registration.get_existing_teams
 * @doc-purpose Laedt alle benannten Teams als ID-Name-Paare.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-return array Liste von Teams mit 'id' und 'name'.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @return array Liste von Teams mit 'id' und 'name'.
 */
function get_existing_teams(PDO $pdo): array
{
    $stmt = $pdo->query("
        SELECT id, name
        FROM teams
        WHERE name IS NOT NULL AND name <> ''
        ORDER BY name ASC
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $id = isset($r['id']) ? (int)$r['id'] : 0;
        $name = isset($r['name']) ? (string)$r['name'] : '';
        if ($id > 0 && $name !== '') {
            $out[] = ['id' => $id, 'name' => $name];
        }
    }
    return $out;
}

/**
 * @doc-function live_app.includes.registration.team_name_normalize
 * @doc-purpose Bereinigt einen Teamnamen und begrenzt dessen Laenge.
 * @doc-param string|null $name Roh-Teamname.
 * @doc-return string|null Bereinigter Teamname oder null, wenn leer.
 *
 * @param string|null $name Roh-Teamname.
 * @return string|null Bereinigter Teamname oder null, wenn leer.
 */
function team_name_normalize(?string $name): ?string
{
    $in = trim((string)($name ?? ''));
    if ($in === '') {
        return null;
    }
    $n = registration_name_normalize($in, 150);
    return $n !== '' ? $n : null;
}

/**
 * @doc-function live_app.includes.registration.team_get_or_create_id
 * @doc-purpose Liefert die ID eines Teams und legt es bei Bedarf atomar neu an.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-param string|null $teamname Teamname.
 * @doc-return int|null Team-ID oder null bei leerem Namen oder Fehler.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @param string|null $teamname Teamname.
 * @return int|null Team-ID oder null bei leerem Namen oder Fehler.
 */
function team_get_or_create_id(PDO $pdo, ?string $teamname): ?int
{
    $name = team_name_normalize($teamname);
    if ($name === null) {
        return null;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO teams (name) VALUES (?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
        $stmt->execute([$name]);
        $id = (int)$pdo->lastInsertId();
        return $id > 0 ? $id : null;
    } catch (Throwable $e) {
        try {
            $stmt = $pdo->prepare('SELECT id FROM teams WHERE name = ? LIMIT 1');
            $stmt->execute([$name]);
            $id = (int)$stmt->fetchColumn();
            return $id > 0 ? $id : null;
        } catch (Throwable $e2) {
            return null;
        }
    }
}

/**
 * @doc-function live_app.includes.registration.team_get_name_by_id
 * @doc-purpose Ermittelt den Namen eines Teams anhand seiner ID.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-param int|null $team_id Team-ID.
 * @doc-return string|null Teamname oder null, wenn nicht vorhanden.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @param int|null $team_id Team-ID.
 * @return string|null Teamname oder null, wenn nicht vorhanden.
 */
function team_get_name_by_id(PDO $pdo, ?int $team_id): ?string
{
    $id = $team_id ?? null;
    if (!is_int($id) || $id <= 0) {
        return null;
    }
    try {
        $stmt = $pdo->prepare('SELECT name FROM teams WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $name = $stmt->fetchColumn();
        $name = is_string($name) ? $name : null;
        return $name !== null && $name !== '' ? $name : null;
    } catch (Throwable $e) {
        return null;
    }
}

// @doc-section startnummern
// @doc-purpose Liefert Vorschlaege und Zuweisungslogik fuer freie oder teamreservierte Startnummern.
/**
 * @doc-function live_app.includes.registration.get_next_startnummer_suggestion
 * @doc-purpose Schlaegt eine naechste Startnummer unter Bevorzugung teamreservierter Nummern vor.
 * @doc-param PDO $pdo MySQL-Verbindung.
 * @doc-param int|null $team_id Optionale Team-ID.
 * @doc-return int|null Vorgeschlagene Startnummer oder null, wenn keine frei ist.
 *
 * @param PDO $pdo MySQL-Verbindung.
 * @param int|null $team_id Optionale Team-ID.
 * @return int|null Vorgeschlagene Startnummer oder null, wenn keine frei ist.
 */
function get_next_startnummer_suggestion(PDO $pdo, ?int $team_id): ?int
{
    $nummer = null;

    // @doc-note Priorisiert zuerst eine bereits fuer das Team reservierte Nummer.
    if (is_int($team_id) && $team_id > 0) {
        $stmt = $pdo->prepare("SELECT nummer FROM startnummern WHERE status = 'reserviert' AND team_id = ? ORDER BY nummer ASC LIMIT 1");
        $stmt->execute([$team_id]);
        $nummer = $stmt->fetchColumn();
    }

    // @doc-note Faellt bei fehlender Teamreservierung auf die naechste freie Nummer zurueck.
    if (!$nummer) {
        $stmt = $pdo->query("SELECT nummer FROM startnummern WHERE status = 'frei' ORDER BY nummer ASC LIMIT 1");
        $nummer = $stmt->fetchColumn();
    }

    return $nummer ? (int)$nummer : null;
}

/**
 * Weist einem Teilnehmer transaktionssicher eine Startnummer zu.
 *
 * @doc-function assign_startnummer
 * @doc-purpose Kapselt Startnummernvergabe, Wunschnummernpruefung und optionale Zahlungsmarkierung in einer
 *             einzigen geschuetzten Transaktion und verhindert so TOCTOU-Race-Conditions.
 * @doc-param PDO $pdo MySQL-Verbindung (Verwaltungs-Datenbank).
 * @doc-param int $teilnehmer_id ID des Ziel-Teilnehmers.
 * @doc-param int|null $team_id Optionale Team-ID zur Bevorzugung reservierter Nummern; ohne Angabe wird die
 *                              Teamzuordnung des Teilnehmers verwendet.
 * @doc-param int $wunschnummer Wunschnummer > 0; 0 bedeutet automatische Vergabe.
 * @doc-param bool $markPaid Markiert den Teilnehmer in derselben Transaktion als bezahlt.
 * @doc-return int|null Vergebene Startnummer oder null, wenn keine Nummer verfuegbar ist.
 * @doc-throws RuntimeException Wenn der Teilnehmer fehlt, die Wunschnummer bereits vergeben ist oder das
 *                             UPDATE durch eine Statusaenderung nicht angewendet werden konnte.
 * @doc-note Eigene Transaktion wird nur gestartet, wenn der Aufrufer noch keine aktiv hat; eine bestehende
 *           Aufrufer-Transaktion wird nahtlos mitgenutzt.
 */
function assign_startnummer(PDO $pdo, int $teilnehmer_id, ?int $team_id, int $wunschnummer = 0, bool $markPaid = false): ?int
{
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }

    try {
        // @doc-note Teilnehmer zuerst sperren, damit gleichzeitige Aufrufe serialisiert werden.
        $lock = $pdo->prepare('SELECT id, team_id, bezahlt, startnummer FROM teilnehmer WHERE id = ? LIMIT 1 FOR UPDATE');
        $lock->execute([$teilnehmer_id]);
        $teilnehmer = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$teilnehmer) {
            throw new RuntimeException('Teilnehmer nicht gefunden.');
        }

        if (!is_int($team_id) || $team_id <= 0) {
            $team_id = ((int)($teilnehmer['team_id'] ?? 0)) > 0 ? (int)$teilnehmer['team_id'] : null;
        }
        $existing = (int)($teilnehmer['startnummer'] ?? 0);

        $nummer = 0;
        $target = null;

        if ($wunschnummer > 0) {
            // @doc-note Wunsch-Startnummer sperren und Konflikt mit einem anderen Teilnehmer sauber abweisen.
            $nLock = $pdo->prepare('SELECT nummer, status, teilnehmer_id FROM startnummern WHERE nummer = ? LIMIT 1 FOR UPDATE');
            $nLock->execute([$wunschnummer]);
            $target = $nLock->fetch(PDO::FETCH_ASSOC) ?: null;
            if (is_array($target)) {
                $status = (string)($target['status'] ?? '');
                $owner = (int)($target['teilnehmer_id'] ?? 0);
                if ($status === 'vergeben' && $owner !== $teilnehmer_id) {
                    throw new RuntimeException('Startnummer ' . $wunschnummer . ' ist bereits vergeben.');
                }
            }
            $nummer = $wunschnummer;
        } elseif ($existing > 0) {
            // @doc-note Eine bereits zugewiesene Nummer bleibt bestehen; Zeile wird zur Konsistenzpruefung gesperrt.
            $nummer = $existing;
            $nLock = $pdo->prepare('SELECT nummer, status, teilnehmer_id FROM startnummern WHERE nummer = ? LIMIT 1 FOR UPDATE');
            $nLock->execute([$existing]);
            $target = $nLock->fetch(PDO::FETCH_ASSOC) ?: null;
        } else {
            // @doc-note Automatische Vergabe: bevorzugt teamreservierte, sonst die naechste freie Nummer.
            if ($team_id !== null) {
                $r = $pdo->prepare("SELECT nummer FROM startnummern WHERE status = 'reserviert' AND team_id = ? ORDER BY nummer ASC LIMIT 1 FOR UPDATE");
                $r->execute([$team_id]);
                $nummer = (int)($r->fetchColumn() ?: 0);
            }
            if ($nummer <= 0) {
                $r = $pdo->query("SELECT nummer FROM startnummern WHERE status = 'frei' ORDER BY nummer ASC LIMIT 1 FOR UPDATE");
                $nummer = (int)($r->fetchColumn() ?: 0);
            }
        }

        // @doc-note Beim Wechsel wird die alte Nummer des Teilnehmers zuerst freigegeben.
        if ($nummer > 0 && $existing > 0 && $existing !== $nummer) {
            $free = $pdo->prepare("UPDATE startnummern SET status = 'frei', reserviert_fuer = NULL, team_id = NULL, teilnehmer_id = NULL WHERE nummer = ? AND teilnehmer_id = ?");
            $free->execute([$existing, $teilnehmer_id]);
        }

        // @doc-note Zielnummer nur schreiben, wenn sie nicht bereits konsistent diesem Teilnehmer zugeordnet ist.
        $alreadyAssigned = is_array($target)
            && (string)($target['status'] ?? '') === 'vergeben'
            && (int)($target['teilnehmer_id'] ?? 0) === $teilnehmer_id
            && $existing === $nummer;

        if ($nummer > 0 && !$alreadyAssigned) {
            $pdo->prepare("INSERT IGNORE INTO startnummern (nummer, status) VALUES (?, 'frei')")->execute([$nummer]);
            $updS = $pdo->prepare("UPDATE startnummern SET status = 'vergeben', teilnehmer_id = ?, reserviert_fuer = NULL, team_id = NULL WHERE nummer = ? AND (status IN ('frei', 'reserviert') OR teilnehmer_id = ?)");
            $updS->execute([$teilnehmer_id, $nummer, $teilnehmer_id]);
            if ($updS->rowCount() === 0) {
                throw new RuntimeException('Startnummer ' . $nummer . ' ist nicht verfügbar.');
            }
            $updT = $pdo->prepare("UPDATE teilnehmer SET startnummer = ? WHERE id = ?");
            $updT->execute([$nummer, $teilnehmer_id]);
        }

        if ($markPaid) {
            $updP = $pdo->prepare('UPDATE teilnehmer SET bezahlt = 1, bezahlt_am = COALESCE(bezahlt_am, NOW()) WHERE id = ?');
            $updP->execute([$teilnehmer_id]);
        }

        if ($ownTransaction) {
            $pdo->commit();

            // @doc-note Nach dem Commit sofort an den LaneCounter uebergeben, statt bis zu LC_BRIDGE_INTERVAL_S zu warten.
            //           Nur bei eigener Transaktion, weil die Bruecke eine eigene Verbindung nutzt und offene
            //           Transaktionen des Aufrufers nicht sieht. Die CheckDeck-Verbindung sichert dabei den
            //           Bahnenstand eines eventuellen Nummernwechsels am Teilnehmer.
            if (function_exists('lc_bridge_run_now')) {
                lc_bridge_run_now($pdo);
            }
        }

        return $nummer > 0 ? $nummer : null;
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
