<?php
/**
 * @doc-file
 * @doc-id live_web.devops
 * @doc-kind entrypoint-proxy
 * @doc-purpose Oeffentliche Route fuer die Dev-Ops-Konsole (Kill-Switch) mit Delegation in die private Anwendung.
 * @doc-entry HTTP-Aufruf auf /devops.php.
 * @doc-input Bootstrap-Datei und private Zielroute.
 * @doc-output HTML oder JSON-Aktionsantworten fuer Dev-Ops.
 * @doc-side-effects Laedt Bootstrap und bindet private Zielseite ein.
 * @doc-source live_app/devops.php
 */
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
app_require_private('devops.php');
