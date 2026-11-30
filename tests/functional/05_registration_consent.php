<?php
/**
 * @doc-file
 * @doc-id tests.functional.05_registration_consent
 * @doc-kind test-suite
 * @doc-purpose Funktionale Pruefung der oeffentlichen Registrierung auf index.php: Formularauslieferung,
 *             Freiwilligkeit der Einwilligungstexte und Ablehnung einer Anmeldung ohne DSGVO-Einwilligung.
 * @doc-entry CLI: php tests/functional/05_registration_consent.php
 * @doc-input TH_BASE_URL, optionale Test-DB (TH_DB_*).
 * @doc-output JSON-Ergebnis (tests/_results/...) inkl. Findings.
 * @doc-side-effects Sendet eine Testregistrierung (ohne echte Personendaten); schreibt nur bei akzeptierter
 *                 Anmeldung (hier erwartet: keine Schreibwirkung).
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('functional/05_registration_consent', 'Oeffentliche Registrierung: Formular, Einwilligungstexte, Abbruch ohne DSGVO');

$base = th_base_url();
th_require_target($base, 'Check Deck');
$pdo = th_db();

// --- 1) Formular wird ausgeliefert -----------------------------------------
$idx = th_http('GET', $base . '/index.php', ['follow' => true]);
$formPresent = str_contains($idx['body'], 'name="vorname"')
    && str_contains($idx['body'], 'name="nachname"')
    && str_contains($idx['body'], 'name="dsgvo"')
    && str_contains($idx['body'], 'name="csrf_token"');
th_check(
    'index.php liefert das Registrierungsformular (HTTP 200)',
    (int)$idx['status'] === 200 && $formPresent,
    'HTTP ' . $idx['status'] . ' formular=' . ($formPresent ? 'ja' : 'nein'),
    'hoch',
    'Oeffentliche Registrierungsseite pruefen.'
);

// --- 2) Einwilligungstexte freiwillig formuliert (Heuristik) ---------------
$body = (string)$idx['body'];
$hasFreiwillig = stripos($body, 'freiwillig') !== false;
$hasKeinNachteil = stripos($body, 'keine Nachteile') !== false;
$hasMandatoryPhrase = preg_match('/Sie müssen[^<]{0,80}(akzeptieren|zustimmen|einwilligen|erforderlich)/iu', $body) === 1;
th_metric('consent_freiwillig', $hasFreiwillig ? 1 : 0, 'bool');
th_note('Einwilligungs-Heuristik: "freiwillig"=' . ($hasFreiwillig ? 'ja' : 'nein')
    . ', "keine Nachteile"=' . ($hasKeinNachteil ? 'ja' : 'nein')
    . ', verpflichtende Formulierung="Sie müssen ..."=' . ($hasMandatoryPhrase ? 'ja' : 'nein'));
th_check(
    'Einwilligungstexte sind freiwillig formuliert (freiwillig/keine Nachteile, keine Muss-Formulierung)',
    $hasFreiwillig && $hasKeinNachteil && !$hasMandatoryPhrase,
    'freiwillig=' . ($hasFreiwillig ? '1' : '0') . ' keine-nachteile=' . ($hasKeinNachteil ? '1' : '0') . ' muss-phrase=' . ($hasMandatoryPhrase ? '1' : '0'),
    'niedrig',
    'Freiwilligkeit der Einwilligung (Art. 7 Abs. 4 DSGVO) pruefen.'
);

// --- 3) Registrierung ohne DSGVO-Einwilligung wird abgelehnt ---------------
$cookies = th_session('reg_consent');
$csrf = th_fetch_csrf($base . '/index.php', $cookies);
if ($csrf === null) {
    th_skip('Registrierung ohne DSGVO-Einwilligung wird abgelehnt', 'Kein CSRF-Token auf index.php gefunden.');
} else {
    $vorname = 'Testfrei' . random_int(1000, 9999);
    $nachname = 'Ohneeinwilligung' . random_int(1000, 9999);

    $before = $pdo instanceof PDO
        ? (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM teilnehmer WHERE vorname = ? AND nachname = ?', [$vorname, $nachname])
        : -1;

    // Pflichtfelder gesetzt, Teilnahmebedingungen akzeptiert, DSGVO-Einwilligung bewusst NICHT gesetzt.
    $r = th_http('POST', $base . '/index.php', [
        'cookies' => $cookies,
        'post'    => [
            'csrf_token'          => (string)$csrf,
            'vorname'             => $vorname,
            'nachname'            => $nachname,
            'volljaehrig'         => '1',
            'geschlecht'          => 'Divers',
            'team_select'         => '',
            'new_team'            => '',
            'teilnahmebedingungen' => '1',
        ],
        'follow' => true,
    ]);
    $notSuccess = !str_contains($r['body'], 'Anmeldung erfolgreich');
    $hasError = stripos($r['body'], 'Datenschutzerklaerung akzeptieren') !== false
        || stripos($r['body'], 'Datenschutzerklärung akzeptieren') !== false
        || stripos($r['body'], 'Fehler') !== false;

    if ($pdo instanceof PDO) {
        $after = (int)th_db_scalar($pdo, 'SELECT COUNT(*) FROM teilnehmer WHERE vorname = ? AND nachname = ?', [$vorname, $nachname]);
        th_check(
            'Registrierung ohne DSGVO-Einwilligung wird abgelehnt (kein neuer Datensatz)',
            $notSuccess && $hasError && $after === $before && $after === 0,
            'HTTP ' . $r['status'] . ' vorher=' . $before . ' nachher=' . $after,
            'kritisch',
            'consent_ok-Pflicht in registration_create_participant pruefen.'
        );
    } else {
        th_check(
            'Registrierung ohne DSGVO-Einwilligung wird abgelehnt (HTTP-Ebene)',
            $notSuccess && $hasError,
            'HTTP ' . $r['status'],
            'kritisch',
            'consent_ok-Pflicht pruefen.'
        );
        th_skip('DB-Verifikation der abgelehnten Registrierung', 'Keine Test-DB verfuegbar (TH_DB_*).');
    }
}

th_resilience(3, 'Oeffentliche Registrierung und Einwilligung');
th_finish();
exit(th_exit_code());
