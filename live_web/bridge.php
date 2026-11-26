<?php
/**
 * @doc-file
 * @doc-id live_web.bridge
 * @doc-kind entrypoint-proxy
 * @doc-purpose Oeffentliche Route der LaneCounter-Bruecken-Verwaltung, die an die private Implementierung weiterreicht.
 * @doc-entry HTTP-Aufruf auf /bridge.php.
 * @doc-input Bootstrap-Datei und private Zielroute.
 * @doc-output HTML der LaneCounter-Bruecken-Verwaltung.
 * @doc-side-effects Laedt Bootstrap und bindet private Zielseite ein.
 * @doc-source live_app/bridge.php
 */
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
app_require_private('bridge.php');
