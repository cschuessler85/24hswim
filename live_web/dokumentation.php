<?php
/**
 * @doc-file
 * @doc-id live_web.dokumentation
 * @doc-kind entrypoint-proxy
 * @doc-purpose Oeffentliche Route fuer die interne Projekt-Dokumentation mit Delegation in die private Anwendung.
 * @doc-entry HTTP-Aufruf auf /dokumentation.php.
 * @doc-input Bootstrap-Datei und private Zielroute.
 * @doc-output HTML-Uebersicht oder eine einzelne Dokumentationsdatei.
 * @doc-side-effects Laedt Bootstrap und bindet private Zielseite ein.
 * @doc-source live_app/dokumentation.php
 */
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
app_require_private('dokumentation.php');
