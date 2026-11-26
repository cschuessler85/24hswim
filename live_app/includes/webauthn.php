<?php
/**
 * @doc-file
 * @doc-id live_app.includes.webauthn
 * @doc-kind shared-library
 * @doc-purpose Implementiert die biometrische Anmeldung (WebAuthn) inklusive CBOR-/COSE-Dekodierung und Signaturpruefung.
 * @doc-entry Wird von includes/functions.php per require_once eingebunden.
 * @doc-input Client-Data/Attestation aus dem Browser und gespeicherte Public Keys.
 * @doc-output Funktionen zum Erzeugen von Challenges und zum Verifizieren von Registrierung/Authentifizierung.
 * @doc-side-effects Keine direkten; prueft ausschliesslich kryptografische Signaturen.
 * @doc-note ARCH-01: Aus der frueheren Monolithdatei includes/functions.php ausgelagertes Themenmodul;
 *           functions.php bindet es per require_once ein (abwaertskompatibel).
 */
declare(strict_types=1);

// @doc-section webauthn
// @doc-purpose Implementiert die biometrische Anmeldung per WebAuthn (Fingerabdruck/Gesicht).
/**
 * @doc-function live_app.includes.webauthn.webauthn_base64url_encode
 * @doc-purpose Kodiert Binaerdaten Base64-URL-konform ohne Auffuellzeichen.
 * @doc-param string $data Rohdaten.
 * @doc-return string Base64-URL-kodierter String.
 *
 * @param string $data Rohdaten.
 * @return string Base64-URL-kodierter String.
 */
function webauthn_base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * @doc-function live_app.includes.webauthn.webauthn_base64url_decode
 * @doc-purpose Dekodiert einen Base64-URL-String zurueck in Binaerdaten.
 * @doc-param string $data Base64-URL-kodierter String.
 * @doc-return string Dekodierte Rohdaten.
 *
 * @param string $data Base64-URL-kodierter String.
 * @return string Dekodierte Rohdaten.
 */
function webauthn_base64url_decode(string $data): string
{
    return base64_decode(strtr($data, '-_', '+/'));
}

/**
 * @doc-function live_app.includes.webauthn.webauthn_cbor_decode
 * @doc-purpose Dekodiert einen CBOR-Wert ab der aktuellen Offset-Position fuer WebAuthn-Daten.
 * @doc-param string $data CBOR-kodierte Rohdaten.
 * @doc-param int &$offset Leseposition, wird beim Dekodieren fortgeschrieben.
 * @doc-param int $depth Aktuelle Rekursionstiefe (intern).
 * @doc-return mixed Dekodierter Wert (int, string, array oder map) oder null bei ungueltigen Daten.
 * @doc-note Der Offset wird als Referenz uebergeben und waehrend der Rekursion aktualisiert.
 * @doc-note SEC-03: Lesevorgaenge pruefen die verbleibende Laenge; Rekursionstiefe (max. 8) und
 *           Elementanzahl je Array/Map (max. 64) sind begrenzt, um Speicher-/Rekursionsueberlauf zu verhindern.
 *
 * @param string $data CBOR-kodierte Rohdaten.
 * @param int &$offset Leseposition, wird beim Dekodieren fortgeschrieben.
 * @return mixed Dekodierter Wert (int, string, array oder map) oder null bei ungueltigen Daten.
 */
function webauthn_cbor_decode(string $data, int &$offset = 0, int $depth = 0)
{
    if ($depth > 8) {
        return null;
    }
    $length = strlen($data);
    if ($offset < 0 || $offset >= $length) {
        return null;
    }
    $initial = $offset;
    $ib = ord($data[$offset++]);
    $major = $ib >> 5;
    $info = $ib & 0x1f;
    if ($info < 24) {
        $val = $info;
    } elseif ($info === 24) {
        if ($offset + 1 > $length) {
            return null;
        }
        $val = ord($data[$offset++]);
    } elseif ($info === 25) {
        if ($offset + 2 > $length) {
            return null;
        }
        $val = unpack('n', substr($data, $offset, 2))[1];
        $offset += 2;
    } elseif ($info === 26) {
        if ($offset + 4 > $length) {
            return null;
        }
        $val = unpack('N', substr($data, $offset, 4))[1];
        $offset += 4;
    } else {
        return null;
    }
    switch ($major) {
        case 0:
            return $val;
        case 1:
            return -1 - $val;
        case 2:
        case 3:
            if ($val > $length - $offset) {
                return null;
            }
            $bytes = substr($data, $offset, $val);
            $offset += $val;
            return $bytes;
        case 4:
            if ($val > 64) {
                return null;
            }
            $arr = [];
            for ($i = 0; $i < $val; $i++) {
                $arr[] = webauthn_cbor_decode($data, $offset, $depth + 1);
            }
            return $arr;
        case 5:
            if ($val > 64) {
                return null;
            }
            $map = [];
            for ($i = 0; $i < $val; $i++) {
                $k = webauthn_cbor_decode($data, $offset, $depth + 1);
                $v = webauthn_cbor_decode($data, $offset, $depth + 1);
                $map[$k] = $v;
            }
            return $map;
        default:
            return null;
    }
}

/**
 * @doc-function live_app.includes.webauthn.webauthn_cose_public_key_to_pem
 * @doc-purpose Wandelt einen COSE-EC2-Schluessel in ein PEM-Format fuer openssl_verify um.
 * @doc-param array $coseKey Dekodierter COSE-Schluessel.
 * @doc-return string|null PEM-Public-Key oder null bei nicht unterstuetztem Schluesseltyp.
 *
 * @param array $coseKey Dekodierter COSE-Schluessel.
 * @return string|null PEM-Public-Key oder null bei nicht unterstuetztem Schluesseltyp.
 */
function webauthn_cose_public_key_to_pem(array $coseKey): ?string
{
    $kty = $coseKey[1] ?? null;
    if ($kty !== 2) {
        return null;
    }
    $x = $coseKey[-2] ?? '';
    $y = $coseKey[-3] ?? '';
    if (strlen($x) !== 32 || strlen($y) !== 32) {
        return null;
    }
    $der = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00\x04" . $x . $y;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    return $pem;
}

/**
 * @doc-function live_app.includes.webauthn.webauthn_generate_challenge
 * @doc-purpose Erzeugt eine zufaellige WebAuthn-Challenge.
 * @doc-return string Base64-URL-kodierte Challenge (ohne Padding), passend zum clientDataJSON-Format.
 * @doc-note Die Challenge muss Base64-URL-kodiert sein, da der Browser sie im clientDataJSON ebenfalls Base64-URL-kodiert zurueckliefert.
 *
 * @return string Base64-URL-kodierte Challenge (ohne Padding), passend zum clientDataJSON-Format.
 */
function webauthn_generate_challenge(): string
{
    return webauthn_base64url_encode(random_bytes(32));
}

/**
 * @doc-function live_app.includes.webauthn.webauthn_expected_origin
 * @doc-purpose Liefert die kanonisch konfigurierte Origin der Anwendung fuer die WebAuthn-Pruefung.
 * @doc-return string Origin ohne abschliessenden Schraegstrich oder leerer String, wenn nicht konfiguriert.
 * @doc-note SEC-03: Die Origin stammt aus APP_ORIGIN und nicht aus dem Request, damit gefaelschte
 *           Host-Header die Assertion nicht auf eine fremde Origin umlenken koennen.
 *
 * @return string Origin ohne abschliessenden Schraegstrich oder leerer String.
 */
function webauthn_expected_origin(): string
{
    $origin = getenv('APP_ORIGIN');
    if ($origin === false || trim((string)$origin) === '') {
        $origin = $_ENV['APP_ORIGIN'] ?? '';
    }
    return rtrim(trim((string)$origin), '/');
}

/**
 * @doc-function live_app.includes.webauthn.webauthn_rp_id
 * @doc-purpose Ermittelt die Relying-Party-ID aus der Konfiguration (nicht aus dem Request-Header).
 * @doc-return string Relying-Party-ID (Domain ohne Schema/Port).
 * @doc-note SEC-03: Reihenfolge WEBAUTHN_RP_ID, sonst Host aus APP_ORIGIN. Der HTTP-Header wird
 *           bewusst nicht mehr herangezogen; der Rueckfall auf 'localhost' dient nur der lokalen Entwicklung.
 *
 * @return string Relying-Party-ID.
 */
function webauthn_rp_id(): string
{
    $configured = getenv('WEBAUTHN_RP_ID');
    if ($configured === false || trim((string)$configured) === '') {
        $configured = $_ENV['WEBAUTHN_RP_ID'] ?? '';
    }
    $configured = trim((string)$configured);
    if ($configured !== '') {
        return $configured;
    }

    $origin = webauthn_expected_origin();
    if ($origin !== '') {
        $host = parse_url($origin, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            return $host;
        }
    }

    return 'localhost';
}

/**
 * @doc-function live_app.includes.webauthn.webauthn_verify_registration
 * @doc-purpose Verifiziert die WebAuthn-Registrierung und extrahiert Credential-ID und Public Key.
 * @doc-param string $clientDataJSON ClientData als JSON.
 * @doc-param string $attestationObject CBOR-kodiertes Attestation-Objekt.
 * @doc-param string $expectedChallenge Erwartete Challenge.
 * @doc-return array|null Daten mit 'credential_id', 'public_key' und 'sign_count' oder null bei Prueffehler.
 * @doc-note SEC-03: Prueft zusaetzlich die Origin der Client-Daten (APP_ORIGIN), begrenzt die
 *           Credential-ID-Laenge und prueft die verbleibende Authenticator-Laenge vor dem Auslesen.
 *
 * @param string $clientDataJSON ClientData als JSON.
 * @param string $attestationObject CBOR-kodiertes Attestation-Objekt.
 * @param string $expectedChallenge Erwartete Challenge.
 * @return array|null Daten mit 'credential_id', 'public_key' und 'sign_count' oder null bei Prueffehler.
 */
function webauthn_verify_registration(string $clientDataJSON, string $attestationObject, string $expectedChallenge): ?array
{
    $clientData = json_decode($clientDataJSON, true);
    if (!$clientData || ($clientData['type'] ?? '') !== 'webauthn.create') {
        return null;
    }
    if (!hash_equals($expectedChallenge, (string)($clientData['challenge'] ?? ''))) {
        return null;
    }
    // @doc-note SEC-03: Origin aus den Client-Daten muss exakt der konfigurierten Origin entsprechen.
    $expectedOrigin = webauthn_expected_origin();
    if ($expectedOrigin !== '' && !hash_equals($expectedOrigin, (string)($clientData['origin'] ?? ''))) {
        return null;
    }
    $attObj = webauthn_cbor_decode($attestationObject);
    if (!is_array($attObj)) {
        return null;
    }
    $authData = $attObj['authData'] ?? '';
    if (!is_string($authData) || strlen($authData) < 55) {
        return null;
    }
    $rpIdHash = substr($authData, 0, 32);
    $expectedRpIdHash = hash('sha256', webauthn_rp_id(), true);
    if (!hash_equals($expectedRpIdHash, $rpIdHash)) {
        return null;
    }
    $flags = ord($authData[32]);
    if (($flags & 0x01) === 0) {
        return null;
    }
    if (($flags & 0x40) === 0) {
        return null;
    }
    $credentialIdLen = unpack('n', substr($authData, 53, 2))[1];
    if ($credentialIdLen < 1 || $credentialIdLen > 1023) {
        return null;
    }
    if (strlen($authData) < 55 + $credentialIdLen) {
        return null;
    }
    $credentialId = substr($authData, 55, $credentialIdLen);
    $coseKeyOffset = 55 + $credentialIdLen;
    $coseKey = webauthn_cbor_decode($authData, $coseKeyOffset);
    if (!is_array($coseKey)) {
        return null;
    }
    $pem = webauthn_cose_public_key_to_pem($coseKey);
    if ($pem === null) {
        return null;
    }
    $signCount = unpack('N', substr($authData, 33, 4))[1];
    return [
        'credential_id' => webauthn_base64url_encode($credentialId),
        'public_key' => $pem,
        'sign_count' => $signCount,
    ];
}

/**
 * @doc-function live_app.includes.webauthn.webauthn_verify_authentication
 * @doc-purpose Verifiziert eine WebAuthn-Anmelde-Assertion per Signaturpruefung.
 * @doc-param string $credentialIdB64 Base64-URL-kodierte Credential-ID.
 * @doc-param string $clientDataJSON ClientData als JSON.
 * @doc-param string $authenticatorData Authenticator-Daten.
 * @doc-param string $signature Signatur ueber die Assertion.
 * @doc-param string $publicKeyPem PEM-Public-Key des Credentials.
 * @doc-param string $expectedChallenge Erwartete Challenge.
 * @doc-param int $storedSignCount Zuletzt gespeicherter Signaturzaehler des Credentials.
 * @doc-param int|null &$newSignCount Wird bei Erfolg auf den neuen Zaehler gesetzt (Ausgabeparameter).
 * @doc-return bool True, wenn die Assertion gueltig ist.
 * @doc-note SEC-03: Prueft die Origin der Client-Daten und vergleicht den Signaturzaehler mit dem
 *           gespeicherten Wert, um geklonte Authenticator-Kopien zu erkennen. Bei Erfolg enthaelt
 *           $newSignCount den fortzuschreibenden Wert.
 *
 * @param string $credentialIdB64 Base64-URL-kodierte Credential-ID.
 * @param string $clientDataJSON ClientData als JSON.
 * @param string $authenticatorData Authenticator-Daten.
 * @param string $signature Signatur ueber die Assertion.
 * @param string $publicKeyPem PEM-Public-Key des Credentials.
 * @param string $expectedChallenge Erwartete Challenge.
 * @return bool True, wenn die Assertion gueltig ist.
 */
function webauthn_verify_authentication(string $credentialIdB64, string $clientDataJSON, string $authenticatorData, string $signature, string $publicKeyPem, string $expectedChallenge, int $storedSignCount = 0, ?int &$newSignCount = null): bool
{
    $newSignCount = null;
    $clientData = json_decode($clientDataJSON, true);
    if (!$clientData || ($clientData['type'] ?? '') !== 'webauthn.get') {
        return false;
    }
    if (!hash_equals($expectedChallenge, (string)($clientData['challenge'] ?? ''))) {
        return false;
    }
    // @doc-note SEC-03: Origin aus den Client-Daten muss exakt der konfigurierten Origin entsprechen.
    $expectedOrigin = webauthn_expected_origin();
    if ($expectedOrigin !== '' && !hash_equals($expectedOrigin, (string)($clientData['origin'] ?? ''))) {
        return false;
    }
    if (strlen($authenticatorData) < 37) {
        return false;
    }
    $rpIdHash = substr($authenticatorData, 0, 32);
    $expectedRpIdHash = hash('sha256', webauthn_rp_id(), true);
    if (!hash_equals($expectedRpIdHash, $rpIdHash)) {
        return false;
    }
    $flags = ord($authenticatorData[32]);
    if (($flags & 0x01) === 0) {
        return false;
    }
    $clientDataHash = hash('sha256', $clientDataJSON, true);
    $signedData = $authenticatorData . $clientDataHash;
    $result = openssl_verify($signedData, $signature, $publicKeyPem, OPENSSL_ALGO_SHA256);
    if ($result !== 1) {
        return false;
    }
    // @doc-note SEC-03: Signaturzaehler darf ausser bei 0/0 nicht zuruecklaufen (Klon-Erkennung).
    $signCount = unpack('N', substr($authenticatorData, 33, 4))[1];
    if (($storedSignCount !== 0 || $signCount !== 0) && $signCount <= $storedSignCount) {
        return false;
    }
    $newSignCount = $signCount;
    return true;
}
