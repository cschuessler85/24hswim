<?php
/**
 * @doc-file
 * @doc-id live_app.index
 * @doc-kind page-controller
 * @doc-purpose Stellt die Hauptseite fuer Anmeldung und oeffentliche Eventinformationen bereit.
 * @doc-entry HTTP-Aufruf der Startseite.
 * @doc-input Session, Formularwerte, Datenbank und Konfiguration.
 * @doc-output HTML der oeffentlichen Hauptseite.
 * @doc-side-effects Kann Formulardaten verarbeiten und Persistenz ausloesen.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/functions.php';

// @doc-note SEC-11: Die Erfolgsseite zeigt Name und Bezahl-Code; daher kein Browser-/Proxy-Caching dieser Seite.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$success = false;
$error = '';
$saved = [
    'vorname' => '',
    'nachname' => '',
    'volljaehrig' => null,
    'geschlecht' => '',
    'teamname' => '',
    'code' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_verify($_POST['csrf_token'] ?? null)) {
        $error = 'Sicherheitsprüfung fehlgeschlagen. Bitte Seite neu laden und erneut versuchen.';
    } else {
        $teilnahme_ok = isset($_POST['teilnahmebedingungen']) ? 1 : 0;
        $dsgvo_ok = isset($_POST['dsgvo']) ? 1 : 0;
        $bildton_ok = isset($_POST['bildton']) ? 1 : 0;

        // @doc-note ARCH-09: Gemeinsame Erstelllogik mit der Admin-Erfassung (registration_create_participant()).
        //           Die Foto-/Ton-Einwilligung ist freiwillig (Art. 7 Abs. 4 DSGVO) und blockiert nicht.
        $created = registration_create_participant($pdo, [
            'vorname' => (string)($_POST['vorname'] ?? ''),
            'nachname' => (string)($_POST['nachname'] ?? ''),
            'volljaehrig' => $_POST['volljaehrig'] ?? null,
            'geschlecht' => (string)($_POST['geschlecht'] ?? ''),
            'team_select' => (string)($_POST['team_select'] ?? ''),
            'new_team' => trim((string)($_POST['new_team'] ?? '')),
            'bildton_ok' => $bildton_ok,
            'consent_ok' => ($teilnahme_ok === 1 && $dsgvo_ok === 1),
        ]);

        if ($created['success']) {
            $success = true;
            $saved = [
                'vorname' => $created['vorname'],
                'nachname' => $created['nachname'],
                'volljaehrig' => $created['volljaehrig'],
                'geschlecht' => $created['geschlecht'],
                'teamname' => $created['teamname'],
                'code' => $created['code'],
            ];
            push_notify_new_registration();
        } elseif ($created['error'] !== '') {
            $error = $created['error'];
        }
    }
}


$teams = get_existing_teams($pdo);
$assetBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$assetBase = $assetBase === '' ? '' : $assetBase;
?>
<!doctype html>
<html lang="de">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Voranmeldung – <?php echo escape(EVENT_NAME); ?> (<?php echo escape(ORG_NAME); ?>)</title>
    <link rel="stylesheet" href="<?php echo escape($assetBase . '/assets/style.css'); ?>?v=<?php echo escape(app_asset_version('assets/style.css')); ?>" />
  </head>
  <body class="page-reg">
    <div class="page">
      <div class="container">
        <header class="reg-header">
          <!-- @doc-note Logo der veranstaltenden DLRG-Ortsgruppe als Absender der Anmeldung, oberhalb der Ueberschrift. -->
          <img src="<?php echo escape($assetBase . '/assets/logo.png'); ?>" alt="DLRG Sankt Augustin e.V." class="reg-logo-org" width="1714" height="332" decoding="async" />
          <h1 class="reg-title">
            <span>Anmeldung zum</span>
            <span>24‑Stunden‑Schwimmen</span>
          </h1>
        </header>

        <?php if ($success): ?>
          <div class="alert alert-success no-autohide">
            <p class="success-headline"><span class="success-mark" aria-hidden="true"><svg class="success-check" viewBox="0 0 52 52" width="22" height="22" focusable="false"><circle class="success-check-circle" cx="26" cy="26" r="25" fill="none" /><path class="success-check-path" fill="none" d="M14 27.5l7.2 7.2L38 18.9" /></svg></span>Anmeldung erfolgreich!</p>
            <p class="success-warning">Deine (Wunsch-)Startnummer erhältst Du, nachdem Du Dich vor Ort angemeldet hast.</p>
            <p class="success-warning success-warning--spaced">Halte für die Bezahlung den unten angezeigten QR-Code bereit.</p>
            <p class="success-warning">Bitte mache JETZT einen Screenshot dieser Seite oder merke dir deine Daten für die Bezahlung vor Ort!</p>
            <div class="panel success-panel">
              <div class="grid">
                <div><strong>Vorname:</strong> <?php echo escape($saved['vorname']); ?></div>
                <div><strong>Nachname:</strong> <?php echo escape($saved['nachname']); ?></div>
                <div><strong>Volljährig?</strong> <?php echo $saved['volljaehrig'] === 1 ? 'Ja' : 'Nein'; ?></div>
                <div><strong>Geschlecht:</strong> <?php echo escape($saved['geschlecht']); ?></div>
                <div class="grid-full"><strong>Team:</strong> <?php echo $saved['teamname'] !== '' ? escape($saved['teamname']) : '—'; ?></div>
                <div class="grid-full">
                  <strong>Bezahl‑Code:</strong>
                  <span class="code-display"><?php echo escape(registration_code_format($saved['code'])); ?></span>
                  <div class="hint">
                    <!-- @doc-note Dieser Hinweistext ist bewusst fachlich formuliert und kann separat gepflegt werden. -->
                    Diesen Code an der Kasse vorzeigen (QR oder Abtippen). Der Code enthält eine Prüfziffer gegen Tippfehler.
                  </div>
                </div>
              </div>
            </div>
            <div class="panel success-panel--qr">
              <!-- @doc-note Der QR-Code bleibt ueber Flex-Ausrichtung mittig und damit direkt scanbar. -->
              <div id="qr" class="qr-box qr-loading" data-code="<?php echo escape(registration_code_normalize($saved['code'])); ?>" aria-busy="true"></div>
            </div>
          </div>
          <div class="actions">
            <a class="btn btn-wide btn-flat" href="index.php">Weitere Person anmelden</a>
          </div>
        <?php else: ?>
          <?php if ($error !== ''): ?>
            <div class="alert alert-error">
              <strong>Fehler:</strong> <?php echo escape($error); ?>
            </div>
          <?php endif; ?>

          <form class="reg-form" method="post" action="index.php" novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo escape(csrf_token_get()); ?>" />

            <div class="field">
              <label for="vorname">Vorname *</label>
              <input id="vorname" name="vorname" type="text" autocomplete="given-name" required />
            </div>

            <div class="field">
              <label for="nachname">Nachname *</label>
              <input id="nachname" name="nachname" type="text" autocomplete="family-name" required />
            </div>

            <div class="field">
              <label>Ich bin volljährig *</label>
              <div class="radio-row">
                <input id="voll_1" type="radio" name="volljaehrig" value="1" required />
                <label for="voll_1">Ja</label>
              </div>
              <div class="radio-row">
                <input id="voll_0" type="radio" name="volljaehrig" value="0" required />
                <label for="voll_0">Nein</label>
              </div>
            </div>

            <div class="field">
              <label for="geschlecht">Geschlecht *</label>
              <select id="geschlecht" name="geschlecht" required>
                <option value="" selected disabled hidden>Bitte auswählen</option>
                <option value="Männlich">Männlich</option>
                <option value="Weiblich">Weiblich</option>
                <option value="Divers">Divers</option>
              </select>
            </div>

            <div class="field">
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

            <div class="field consent-field">
             <div class="check-row">
                <input id="teilnahmebedingungen" name="teilnahmebedingungen" type="checkbox" required />
                <div class="check-text">
                  <label for="teilnahmebedingungen">Ich akzeptiere die <button class="link-btn caption-link" type="button" data-modal-open="modal_teilnahme">Teilnahmebedingungen*</button> des 24‑Stunden‑Schwimmens.</label>
                </div>
              </div>
            </div>

            <div class="field consent-field">
              <div class="check-row">
                <input id="dsgvo" name="dsgvo" type="checkbox" required />
                <div class="check-text">
                  <label for="dsgvo">Ich stimme der <button class="link-btn caption-link" type="button" data-modal-open="modal_dsgvo">Datenschutzerklärung*</button> zu.</label>
                </div>
              </div>
            </div>

            <div class="field consent-field">
              <div class="check-row">
                <input id="bildton" name="bildton" type="checkbox" />
                <div class="check-text">
                  <label for="bildton">Ich bin mit <button class="link-btn caption-link" type="button" data-modal-open="modal_bildton">Foto‑, Video‑ und Tonaufnahmen</button> sowie deren Veröffentlichung einverstanden (freiwillig).</label>
                </div>
              </div>
            </div>

            <div class="actions">
              <button class="btn btn-wide btn-flat" type="submit">
                Anmelden
              </button>
            </div>
            <p class="muted muted--spaced">
              Datensparsamkeit: Es werden keine E‑Mails, Telefonnummern oder Adressen erfasst. Schutz deiner Daten: <button class="link-btn" type="button" data-modal-open="modal_security">Kurzinfo anzeigen</button>
              <br />
            </p>
          </form>

          <div id="modal_teilnahme" class="modal-overlay" aria-hidden="true">
            <div class="modal-panel" role="dialog" aria-modal="true" aria-labelledby="modal_teilnahme_title" tabindex="-1">
              <div class="modal-header">
                <h2 class="modal-title" id="modal_teilnahme_title">Teilnahmebedingungen</h2>
                <button class="modal-close" type="button" data-modal-close>Schließen</button>
              </div>

              <div class="modal-section-title">1. Gesundheit &amp; Schwimmfähigkeit</div>
              <p>Nur für Schwimmer: Die Teilnahme ist nur Personen gestattet, die mindestens 100&nbsp;m sicher schwimmen können. Nichtschwimmer sind im Becken nicht erlaubt.</p>
              <p>Eigene Verantwortung: Jeder Teilnehmer startet auf eigene Verantwortung und versichert, körperlich gesund zu sein. Bei Erschöpfung oder Unwohlsein ist das Schwimmen sofort abzubrechen.</p>

              <div class="modal-section-title">2. Verhalten im Freibad &amp; auf den Bahnen</div>
              <p>Anweisungen &amp; Hausordnung: Die Haus- und Badeordnung des Freibads Sankt Augustin sowie alle Anweisungen der DLRG-Helfer und des Badpersonals sind strikt zu befolgen.</p>
              <p>Grillen und Feuer: Grillen und Feuer machen ist im Freibad verboten.</p>
              <p>Fairness im Wasser: Auf den Bahnen gilt das Rechtsverkehr-Prinzip (Kreisverkehr). Schnelleren Schwimmern ist das Überholen fair zu ermöglichen.</p>
              <p>Hilfsmittel: Schnorchel, Paddles oder andere Schwimmhilfen sind für die offizielle Meterwertung nicht zugelassen. Flossen können nach Anmeldung genutzt werden.</p>

              <div class="modal-section-title">3. Jugendschutz &amp; Aufsichtspflicht</div>
              <p>Minderjährige: Kinder und Jugendliche unter 18&nbsp;Jahren benötigen das Einverständnis der Erziehungsberechtigten.</p>
              <p>Keine Aufsicht an Land: Die DLRG übernimmt keine Aufsichtspflicht außerhalb des Wassers. Die Aufsichtspflicht verbleibt stets bei den Eltern oder Begleitpersonen.</p>
              <p>Nachtschwimmen: Für Jugendliche unter 16&nbsp;Jahren gelten nachts die gesetzlichen Bestimmungen des Jugendschutzgesetzes.</p>

              <div class="modal-section-title">4. Haftung &amp; Ausschluss</div>
              <p>Wertgegenstände: Für den Verlust oder die Beschädigung von Kleidung, Geld oder Wertsachen im gesamten Freibadbereich wird keine Haftung übernommen.</p>
              <p>Verstöße: Bei rücksichtslosem Verhalten, Unfairness oder Missachtung der Helfer-Anweisungen kann die Veranstaltungsleitung Teilnehmer direkt vom Event ausschließen.</p>
            </div>
          </div>

          <div id="modal_security" class="modal-overlay" aria-hidden="true">
            <div class="modal-panel" role="dialog" aria-modal="true" aria-labelledby="modal_security_title" tabindex="-1">
              <div class="modal-header">
                <h2 class="modal-title" id="modal_security_title">Sicherheitsmaßnahmen (Kurzinfo)</h2>
                <button class="modal-close" type="button" data-modal-close>Schließen</button>
              </div>

              <p>Zum Schutz deiner Daten setzen wir angemessene technische und organisatorische Maßnahmen ein. Aus Sicherheitsgründen veröffentlichen wir keine Detailkonfigurationen.</p>

              <div class="modal-section-title">Übertragung</div>
              <p>Die Seite wird ausschließlich über HTTPS ausgeliefert; die eingegebenen Daten werden verschlüsselt übertragen.</p>

              <div class="modal-section-title">Keine externen Dienste</div>
              <p>Es werden keine externen CDNs, Web‑Fonts, Analyse‑ oder Tracking‑Dienste eingebunden. Alle Skripte, Schriften und Bilder werden von unserem eigenen Server geladen.</p>

              <div class="modal-section-title">Zugriffsschutz</div>
              <p>Verwaltungs- und Exportfunktionen sind nur nach Anmeldung für berechtigte Personen erreichbar und rollenbasiert freigegeben.</p>

              <div class="modal-section-title">Schutz vor Manipulation</div>
              <p>Eingaben werden serverseitig geprüft. Formularübermittlungen sind mit einem CSRF‑Token abgesichert und gegen missbräuchliche Mehrfachübermittlung geschützt.</p>

              <div class="modal-section-title">Datensparsamkeit</div>
              <p>Wir erfassen nur die für die Veranstaltung erforderlichen Angaben. E‑Mail‑Adressen, Telefonnummern und Anschriften werden nicht erhoben. Klartext‑IP‑Adressen von Teilnehmern werden nicht gespeichert; sicherheitsrelevante Ereignisprotokolle werden ausschließlich pseudonymisiert (Hash) geführt.</p>

              <div class="modal-section-title">Cookies</div>
              <p>Es wird ausschließlich ein technisch notwendiges Session‑Cookie gesetzt (HttpOnly, Secure, SameSite=Strict). Tracking‑ oder Marketing‑Cookies gibt es nicht.</p>

              <div class="modal-section-title">Speicherung &amp; Löschung</div>
              <p>Die Daten werden nach Abschluss der Veranstaltung und Abwicklung gelöscht, spätestens vier Wochen nach Ende der Veranstaltung, sofern keine gesetzlichen Aufbewahrungspflichten entgegenstehen. Details und deine Rechte findest du in der Datenschutzerklärung.</p>
            </div>
          </div>

          <div id="modal_dsgvo" class="modal-overlay" aria-hidden="true">
            <div class="modal-panel" role="dialog" aria-modal="true" aria-labelledby="modal_dsgvo_title" tabindex="-1">
              <div class="modal-header">
                <h2 class="modal-title" id="modal_dsgvo_title">Datenschutzerklärung</h2>
                <button class="modal-close" type="button" data-modal-close>Schließen</button>
              </div>

              <p>Der Schutz deiner personenbezogenen Daten ist uns wichtig. Nachfolgend informieren wir dich gemäß Art.&nbsp;13 DSGVO über die Verarbeitung deiner Daten im Rahmen der Voranmeldung zum 24‑Stunden‑Schwimmen.</p>

              <div class="modal-section-title">1. Verantwortlicher</div>
              <p>
                DLRG Ortsgruppe St. Augustin e.V.<br />
                Arnold-Janssen-Straße 24<br />
                53757 Sankt Augustin<br />
                Deutschland
              </p>
              <p>
                Tel.: 015788219692<br />
                E‑Mail: <a href="mailto:info@st-augustin.dlrg.de">info@st-augustin.dlrg.de</a><br />
                Website: <a href="https://st-augustin.dlrg.de/" target="_blank" rel="noopener noreferrer">https://st-augustin.dlrg.de/</a>
              </p>

              <div class="modal-section-title">2. Zweck der Verarbeitung</div>
              <p>Die Angaben aus dem Anmeldeformular werden ausschließlich genutzt, um die Teilnahme am 24‑Stunden‑Schwimmen zu organisieren, die Startnummer zu vergeben, die Bezahlung an der Kasse abzuwickeln sowie die geschwommenen Leistungen (Bahnen) zu erfassen und auszuwerten.</p>

              <div class="modal-section-title">3. Verarbeitete Daten</div>
              <p>Erhoben werden nur die folgenden Angaben: Vorname, Nachname, Angabe zur Volljährigkeit (ja/nein), Geschlecht, gewähltes bzw. neu angelegtes Team sowie der automatisch erzeugte Registrierungs‑/Bezahl‑Code samt Zeitpunkt der Anmeldung. Zusätzlich wird festgehalten, ob die Teilnahmebedingungen und diese Datenschutzerklärung akzeptiert wurden und ob eine Einwilligung zu Bild‑/Tonaufnahmen vorliegt.</p>
              <p>E‑Mail‑Adressen, Telefonnummern und Anschriften werden nicht erhoben. Klartext‑IP‑Adressen der Teilnehmer werden nicht gespeichert; sicherheitsrelevante Ereignisse (z.&nbsp;B. Anmeldung oder Änderungen durch das Orga‑Team) werden in einem internen Protokoll ausschließlich pseudonymisiert (Hash) festgehalten.</p>

              <div class="modal-section-title">4. Rechtsgrundlagen</div>
              <p>Rechtsgrundlage für die Verarbeitung im Rahmen der Anmeldung und Durchführung ist deine Einwilligung (Art.&nbsp;6 Abs.&nbsp;1 lit.&nbsp;a DSGVO) sowie die Erfüllung des mit der Teilnahme verbundenen Vertrags (Art.&nbsp;6 Abs.&nbsp;1 lit.&nbsp;b DSGVO).</p>
              <p>Rechtsgrundlage für das Anfertigen und Veröffentlichen von Foto‑, Video‑ und Tonaufnahmen ist ausschließlich deine freiwillige, gesonderte Einwilligung (Art.&nbsp;6 Abs.&nbsp;1 lit.&nbsp;a DSGVO, §&nbsp;22/§&nbsp;23 KunstUrhG).</p>

              <div class="modal-section-title">5. Empfänger und Drittlandübermittlung</div>
              <p>Eine Weitergabe deiner Daten zu Werbe- oder Analysezwecken findet nicht statt. Die Anwendung wird auf Servern eines Hosters in Deutschland (STRATO AG, Berlin) betrieben; mit dem Hoster besteht ein Vertrag zur Auftragsverarbeitung. Auf der Seite werden keine externen CDNs, Web‑Fonts, Analyse- oder Tracking‑Dienste geladen, sodass über die Anwendung keine Daten an Dritte außerhalb der EU übermittelt werden.</p>

              <div class="modal-section-title">6. Foto-, Video- und Tonaufnahmen</div>
              <p>Beim 24‑Stunden‑Schwimmen handelt es sich um eine öffentliche Veranstaltung. Aufnahmen werden durch den Veranstalter für die eigene Öffentlichkeitsarbeit erstellt und gegebenenfalls auf eigenen Webseiten, in sozialen Medien und in der lokalen Presse veröffentlicht. Deine Einwilligung dazu ist freiwillig und kann jederzeit mit Wirkung für die Zukunft widerrufen werden (Art.&nbsp;7 Abs.&nbsp;3 DSGVO). Ohne diese Einwilligung entstehen dir keine Nachteile bei der Teilnahme am Schwimmen; wer nicht abgebildet werden möchte, kann dies vor Ort mitteilen.</p>

              <div class="modal-section-title">7. Cookies</div>
              <p>Es wird ausschließlich ein technisch notwendiges Session‑Cookie gesetzt, das für den Betrieb des Anmeldeformulars und den Schutz vor Manipulation benötigt wird (HttpOnly, Secure, SameSite=Strict). Tracking- oder Marketing‑Cookies gibt es nicht.</p>

              <div class="modal-section-title">8. Speicherdauer</div>
              <p>Deine Anmelde- und Leistungsdaten werden nach Abschluss der Veranstaltung und der Abwicklung gelöscht, spätestens vier Wochen nach Ende der Veranstaltung. Eine längere Aufbewahrung erfolgt nur, soweit gesetzliche Aufbewahrungspflichten bestehen.</p>

              <div class="modal-section-title">9. Deine Rechte</div>
              <p>Du hast das Recht auf Auskunft (Art.&nbsp;15 DSGVO), Berichtigung (Art.&nbsp;16 DSGVO), Löschung (Art.&nbsp;17 DSGVO), Einschränkung der Verarbeitung (Art.&nbsp;18 DSGVO), Datenübertragbarkeit (Art.&nbsp;20 DSGVO) sowie Widerspruch gegen die Verarbeitung (Art.&nbsp;21 DSGVO). Eine erteilte Einwilligung kannst du jederzeit mit Wirkung für die Zukunft widerrufen (Art.&nbsp;7 Abs.&nbsp;3 DSGVO).</p>
              <p>Zur Ausübung deiner Rechte genügt eine Nachricht an die oben genannten Kontaktdaten. Außerdem steht dir ein Beschwerderecht bei einer Aufsichtsbehörde zu, für uns die Landesbeauftragte für Datenschutz und Informationsfreiheit Nordrhein‑Westfalen (LDI NRW), Kavalleriestraße 2–4, 40213 Düsseldorf.</p>

              <div class="modal-section-title">10. Keine automatisierte Entscheidungsfindung</div>
              <p>Eine automatisierte Entscheidungsfindung einschließlich Profiling findet nicht statt.</p>
            </div>
          </div>

          <div id="modal_bildton" class="modal-overlay" aria-hidden="true">
            <div class="modal-panel" role="dialog" aria-modal="true" aria-labelledby="modal_bildton_title" tabindex="-1">
              <div class="modal-header">
                <h2 class="modal-title" id="modal_bildton_title">Hinweise zu Bild‑/Tonaufnahmen</h2>
                <button class="modal-close" type="button" data-modal-close>Schließen</button>
              </div>

              <p>Liebe Teilnehmerinnen und Teilnehmer, liebe Gäste,</p>
              <p>beim 24-Stunden-Schwimmen der DLRG Ortsgruppe St. Augustin e.V. handelt es sich um eine öffentliche Veranstaltung.</p>
              <p>Bitte beachtet, dass im gesamten Veranstaltungsbereich (Schwimmbecken, Beckenrand und Freibadgelände) Foto-, Video- und Tonaufnahmen durch den Veranstalter angefertigt werden können.</p>
              <p>Diese Aufnahmen dienen unserer Öffentlichkeitsarbeit und werden gegebenenfalls auf unseren offiziellen Webseiten, in den sozialen Medien (z.&nbsp;B. Instagram, Facebook) sowie in der lokalen Presse veröffentlicht.</p>

              <div class="modal-section-title">Freiwillige Einwilligung</div>
              <p>Die Einwilligung in Foto-, Video- und Tonaufnahmen sowie deren Veröffentlichung ist freiwillig. Ohne diese Einwilligung ist die Teilnahme am Schwimmen selbstverständlich uneingeschränkt möglich; es entstehen dir daraus keine Nachteile.</p>
              <p>Du kannst die Einwilligung jederzeit mit Wirkung für die Zukunft widerrufen, z.&nbsp;B. an der Kasse oder per E-Mail an <a href="mailto:info@st-augustin.dlrg.de">info@st-augustin.dlrg.de</a>.</p>
              <p>Vielen Dank für dein Verständnis und viel Erfolg im Wasser!</p>
              <p>Eure DLRG Ortsgruppe St. Augustin e.V.</p>
            </div>
          </div>
        <?php endif; ?>

        <footer class="site-footer">
          <img src="<?php echo escape($assetBase . '/assets/check_deck_logo.jpg'); ?>" alt="Check Deck – Dein Eventmanager" class="site-footer-logo" width="1600" height="893" decoding="async" />
          <p><?php echo escape(EVENT_NAME); ?> – <?php echo escape(ORG_NAME); ?></p>
          <p><a class="link-btn" href="impressum.php">Impressum</a></p>
        </footer>
      </div>
    </div>
    <script src="<?php echo escape($assetBase . '/assets/app.js'); ?>?v=<?php echo escape(app_asset_version('assets/app.js')); ?>"></script>
    <?php if ($success): ?>
      <script src="<?php echo escape($assetBase . '/static/qrcode.min.js'); ?>?v=<?php echo escape(app_asset_version('static/qrcode.min.js')); ?>"></script>
      <script src="<?php echo escape($assetBase . '/assets/registration_qr.js'); ?>?v=<?php echo escape(app_asset_version('assets/registration_qr.js')); ?>"></script>
    <?php endif; ?>
    <?php echo bug_report_fab(); ?>
  </body>
</html>
