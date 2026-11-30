<?php
/**
 * @doc-file
 * @doc-id tests.functional.06_export_csv_pdf
 * @doc-kind test-suite
 * @doc-purpose Funktionale Pruefung des Datenexports: CSV-Vorschau, CSV-Download-Header, UTF-8-BOM,
 *             semikolongetrennte Header-Zeile, Formula-Injection-Schutz (app_csv_safe) und optionaler
 *             PDF-Export.
 * @doc-entry CLI: php tests/functional/06_export_csv_pdf.php
 * @doc-input TH_BASE_URL, Testkonto mit Exportrecht (TH_USER_ORGA/TH_PASS_ORGA) sowie optional TH_DB_*
 *            fuer den Formula-Injection-Fixture.
 * @doc-output PM3-Ergebnis (tests/_results/...json) inkl. Findings.
 * @doc-side-effects Legt bei verfuegbarer Testdatenbank einen Teilnehmer-Fixture an und entfernt ihn wieder.
 * @doc-note Der Formula-Injection-Test prueft nur, wenn die eingesetzte Fixture im Export sichtbar ist
 *           (gleiche App-/Testdatenbank). Andernfalls wird er sauber uebersprungen.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('functional/06_export_csv_pdf', 'CSV-Export, Header, BOM und Formula-Injection-Schutz');

$base = th_base_url();
th_require_target($base, 'Check Deck');

/**
 * Zerlegt einen CSV-Body in die naechste Datenzeile ohne BOM und ohne Kopfzeile.
 *
 * @doc-function tests.functional.06.th_export_csv_row
 * @doc-purpose Liest die erste Datenzeile eines CSV-Exports fuer gezielte Zellpruefungen.
 * @doc-param string $body Roh-CSV-Body.
 * @doc-param int $index Zeilenindex der Datenzeile (0 = erste nach der Kopfzeile).
 * @doc-return array<int,string> Zellen der Zeile oder leeres Array.
 *
 * @param string $body Roh-CSV-Body.
 * @param int $index Zeilenindex der Datenzeile (0 = erste nach der Kopfzeile).
 * @return array<int,string>
 */
function th_export_csv_row(string $body, int $index = 0): array
{
    $body = ltrim($body, "\xEF\xBB\xBF");
    $lines = preg_split('/\r\n|\n|\r/', trim($body)) ?: [];
    $data = array_slice($lines, 1);
    if (!isset($data[$index]) || $data[$index] === '') {
        return [];
    }
    return str_getcsv($data[$index], ';', '"', '\\');
}

$user = (string)th_cfg('TH_USER_ORGA', '');
$pass = (string)th_cfg('TH_PASS_ORGA', '');
if ($user === '' || $pass === '') {
    th_skip('Export: Testkonto', 'TH_USER_ORGA/TH_PASS_ORGA nicht konfiguriert.');
    th_resilience(3, 'Export (uebersprungen)');
    th_finish();
    exit(TH_EXIT_SKIP);
}

$login = th_login($user, $pass, $base);
th_check(
    'Export: Login mit Exportrecht (orga)',
    $login['ok'],
    'HTTP ' . $login['status'],
    'kritisch',
    'Login und Recht exports.participants pruefen.'
);

$score = 1;
if ($login['ok']) {
    $cookies = $login['cookies'];
    $cols = 'columns[]=id&columns[]=vorname&columns[]=nachname&columns[]=startnummer';

    // 1) Vorschau (HTML) -----------------------------------------------------
    $preview = th_http('GET', $base . '/export.php?source=participants&action=preview&' . $cols, [
        'cookies' => $cookies,
        'follow'  => true,
    ]);
    $previewOk = $preview['status'] === 200
        && (stripos($preview['body'], '<!doctype') !== false || stripos($preview['body'], '<html') !== false);
    th_check('Export: action=preview liefert HTTP 200 und HTML', $previewOk, 'HTTP ' . $preview['status'], 'hoch', 'Export-Vorschau pruefen.');

    // 2) CSV-Download --------------------------------------------------------
    $export = th_http('GET', $base . '/export.php?source=participants&action=export&' . $cols, [
        'cookies' => $cookies,
        'follow'  => true,
        'timeout' => 20,
    ]);
    $ct = strtolower((string)($export['headers']['content-type'] ?? ''));
    th_check(
        'Export: CSV-Download liefert Content-Type text/csv',
        $export['status'] === 200 && str_contains($ct, 'text/csv'),
        'HTTP ' . $export['status'] . ' CT=' . $ct,
        'hoch',
        'CSV-Header pruefen.'
    );

    $hasBom = str_starts_with($export['body'], "\xEF\xBB\xBF");
    th_check('Export: CSV beginnt mit UTF-8-BOM', $hasBom, 'Praefix=' . bin2hex(substr($export['body'], 0, 3)), 'mittel', 'BOM voranstellen.');

    $bodyNoBom = $hasBom ? substr($export['body'], 3) : $export['body'];
    $firstLine = (string)strtok($bodyNoBom, "\n");
    $hasHeader = $firstLine !== '' && str_contains($firstLine, ';') && str_contains($firstLine, 'Nachname');
    th_check('Export: CSV enthaelt semikolongetrennte Header-Zeile', $hasHeader, 'erste Zeile=' . substr($firstLine, 0, 80), 'mittel', 'Header-Zeile pruefen.');

    $csvHeadersOk = strtolower((string)($export['headers']['x-content-type-options'] ?? '')) === 'nosniff'
        && str_contains(strtolower((string)($export['headers']['cache-control'] ?? '')), 'no-store')
        && stripos((string)($export['headers']['content-disposition'] ?? ''), 'attachment') !== false;
    th_check(
        'Export: Download-Header (nosniff, no-store, attachment)',
        $csvHeadersOk,
        'X-Content-Type-Options=' . (string)($export['headers']['x-content-type-options'] ?? ''),
        'mittel',
        'Security-Header ergaenzen.'
    );

    th_metric('export_csv_bytes', strlen($export['body']), 'bytes');

    // 3) Formula-Injection-Schutz -------------------------------------------
    $pdo = th_db();
    if ($pdo === null) {
        th_skip('Export: Formula-Injection-Schutz', 'TH_DB_* nicht verfuegbar; Fixture nicht moeglich.');
    } else {
        $dangerous = ['=SUM(A1:A2)', '+1+2', '@cmd'];
        $checked = 0;
        $unsafe = [];
        foreach ($dangerous as $value) {
            $fixtureId = 0;
            try {
                $fix = th_fixture_participant($pdo, ['nachname' => $value, 'vorname' => 'Formula']);
                $fixtureId = (int)$fix['id'];
                $furl = $base . '/export.php?source=participants&action=export&columns[]=nachname'
                    . '&filters[search]=' . rawurlencode((string)$fix['code']);
                $fexp = th_http('GET', $furl, ['cookies' => $cookies, 'follow' => true]);
                $row = th_export_csv_row($fexp['body']);
                if ($row !== [] && ($row[0] ?? '') !== '') {
                    $checked++;
                    $cell = (string)$row[0];
                    if (in_array($cell[0], ['=', '+', '@', '-'], true)) {
                        $unsafe[] = $value . ' => ' . $cell;
                    }
                }
            } catch (Throwable $e) {
                th_note('Formula-Fixture uebersprungen: ' . $e->getMessage());
            } finally {
                if ($fixtureId > 0) {
                    th_fixture_remove_participant($pdo, $fixtureId);
                }
            }
        }
        if ($checked === 0) {
            th_skip('Export: Formula-Injection-Schutz', 'Fixture im Export nicht sichtbar (Test-DB != App-DB?).');
        } else {
            th_check(
                'Export: Formula-Injection wird neutralisiert',
                $unsafe === [],
                $unsafe === [] ? $checked . ' Zelle(n) geprueft' : implode('; ', $unsafe),
                'hoch',
                'app_csv_safe vor CSV-Ausgabe anwenden.'
            );
        }
    }

    // 4) PDF-Export (optional) ----------------------------------------------
    $pdf = th_http('GET', $base . '/export.php?source=participants&action=pdf&' . $cols, [
        'cookies' => $cookies,
        'follow'  => true,
    ]);
    $pdfCt = strtolower((string)($pdf['headers']['content-type'] ?? ''));
    if (str_contains($pdfCt, 'application/pdf')) {
        th_check(
            'Export: PDF-Export liefert application/pdf',
            $pdf['status'] === 200 && str_starts_with($pdf['body'], '%PDF'),
            'HTTP ' . $pdf['status'] . ' CT=' . $pdfCt,
            'niedrig',
            'PDF-Ausgabe pruefen.'
        );
    } else {
        th_skip('Export: PDF-Ausgabe', 'Kein PDF-Export im Endpunkt vorhanden (CT=' . $pdfCt . ').');
    }

    $score = ($previewOk && $hasBom && $hasHeader) ? 3 : 2;
}

th_resilience($score, 'Export-Funktion');
th_finish();
exit(th_exit_code());
