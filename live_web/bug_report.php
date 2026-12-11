<?php
/**
 * @doc-file
 * @doc-id live_web.bug_report
 * @doc-kind entrypoint-proxy
 * @doc-purpose Oeffentliche Route fuer den Bug-Report-Versand, die an die private Implementierung weiterreicht.
 * @doc-entry HTTP-POST auf /bug_report.php.
 * @doc-input Bootstrap-Datei und private Zielroute.
 * @doc-output JSON-Antwort mit Versandergebnis.
 * @doc-side-effects Laedt Bootstrap und bindet private Zielseite ein.
 * @doc-source live_app/bug_report.php
 */
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
app_require_private('bug_report.php');
