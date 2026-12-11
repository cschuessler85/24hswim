<?php
/**
 * @doc-file
 * @doc-id tests.security.sec7_payload_limits
 * @doc-kind test-suite
 * @doc-purpose Prueft den Payload-/Groessen-Schutz: uebergrosse POST-Bodies (>262144 Byte) muessen mit 413
 *             abgewiesen werden; die Bug-Report-Route erlaubt ein hoeheres Limit (6815744 Byte) und grosse
 *             Parameter duerfen keinen Serverfehler (5xx) ausloesen.
 * @doc-entry CLI: php tests/security/sec7_payload_limits.php
 * @doc-input TH_BASE_URL.
 * @doc-output JSON-Ergebnis (tests/_results/security_sec7_payload_limits.json) inkl. Findings.
 * @doc-side-effects Sendet absichtlich grosse, aber wirkungslose Anfragen.
 * @doc-note Die Groessenpruefung erfolgt frueh in db_connect.php (app_enforce_request_guards(), vor der Auth)
 *           mit routenabhaengigem Limit ueber app_post_payload_limit_bytes().
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/harness.php';

th_boot('security/sec7_payload_limits', 'Payload-/Groessen-Schutz (413) und Resistenz gegen grosse Parameter');

$base = th_base_url();
th_require_target($base, 'Check Deck');

$bigValue = str_repeat('A', 300000); // deutlich oberhalb von 262144 Byte

// --- 1) Uebergrosser POST an admin.php -> 413 --------------------------------
$r1 = th_http('POST', $base . '/admin.php', [
    'post'    => ['ajax_action' => 'noop', 'blob' => $bigValue],
    'timeout' => 30,
]);
th_check(
    'Uebergrosser POST an admin.php -> 413',
    (int)$r1['status'] === 413,
    'HTTP ' . $r1['status'] . ', Body-Bytes~' . strlen($bigValue),
    'hoch',
    'app_enforce_request_guards(): CONTENT_LENGTH > 262144 -> 413 erzwingen.'
);

// --- 2) Uebergrosser POST an numbers.php -> 413 ------------------------------
$r2 = th_http('POST', $base . '/numbers.php', [
    'post'    => ['action' => 'noop', 'blob' => $bigValue],
    'timeout' => 30,
]);
th_check(
    'Uebergrosser POST an numbers.php -> 413',
    (int)$r2['status'] === 413,
    'HTTP ' . $r2['status'],
    'hoch',
    'Groessenpruefung vor jeder Weiterverarbeitung anwenden.'
);

// --- 3) Knapp unterhalb der Grenze wird nicht per Groesse blockiert ----------
$small = th_http('POST', $base . '/admin.php', [
    'post' => ['ajax_action' => 'noop', 'blob' => str_repeat('B', 1024)],
]);
th_check(
    'Kleiner POST (< Limit) wird nicht mit 413 abgewiesen',
    (int)$small['status'] !== 413 && (int)$small['status'] !== 0,
    'HTTP ' . $small['status'],
    'mittel',
    'Nur uebergrosse Bodies abweisen, normale Anfragen unveraendert durchlassen.'
);

// --- 4) Bug-Report-Route hat ein hoeheres Limit (> 262144 wird nicht per Groesse blockiert) -
$bugReport = th_http('POST', $base . '/bug_report.php', [
    'post'    => ['ajax_action' => 'bug_report_send', 'screenshot' => $bigValue],
    'timeout' => 30,
]);
th_check(
    'POST an bug_report.php (> 262144, < 6,5 MB) nicht mit 413 abgewiesen',
    (int)$bugReport['status'] !== 413 && (int)$bugReport['status'] !== 0,
    'HTTP ' . $bugReport['status'],
    'hoch',
    'app_post_payload_limit_bytes(): Bug-Report-Route erlaubt bis 6815744 Byte (Screenshot-Anhang).'
);

// --- 5) Grosser Query-Parameter (GET) -> kein 5xx ----------------------------
$longQuery = str_repeat('x', 8000);
$r3 = th_http('GET', $base . '/admin.php?' . http_build_query(['ajax_action' => 'participant_search', 'q' => $longQuery]), ['follow' => false]);
th_check(
    'Grosser GET-Parameter -> keine 5xx-Antwort',
    (int)$r3['status'] !== 0 && (int)$r3['status'] < 500,
    'HTTP ' . $r3['status'],
    'mittel',
    'Ueberlange Parameter robust (414/4xx) statt mit Serverfehler behandeln.'
);

th_resilience(5, 'Payload-/Limit-Schutz');
th_finish();
exit(th_exit_code());
