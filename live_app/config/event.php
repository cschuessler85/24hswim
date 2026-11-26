<?php
/**
 * @doc-file
 * @doc-id live_app.config.event
 * @doc-kind library
 * @doc-purpose White-Label-Konfiguration der Veranstaltung: Veranstaltungsname, Ausrichter, Beckenlaenge
 *             und Bahnanzahl werden an einer Stelle gehalten und ueber die .env ueberschreibbar gemacht.
 * @doc-entry Wird frueh aus includes/db_connect.php per require_once eingebunden, damit die Konstanten
 *            in allen Seiten, Templates und CLI-Skripten verfuegbar sind.
 * @doc-input Umgebungswerte aus config/.env (EVENT_NAME, ORG_NAME, POOL_LENGTH_M, LANE_COUNT).
 * @doc-output Definiert die globalen Konstanten EVENT_NAME, ORG_NAME, POOL_LENGTH_M und LANE_COUNT.
 * @doc-side-effects Setzt globale Konstanten (jeweils nur einmal je Prozess, durch defined()-Guard).
 * @doc-note ARCH-08: Fehlen die Umgebungswerte, greifen die Vorgaben der DLRG Sankt Augustin als sichere
 *           Rueckfallwerte (u. a. POOL_LENGTH_M = 100 und LANE_COUNT = 3). POOL_LENGTH_M und LANE_COUNT
 *           werden als Ganzzahlen > 0 validiert; ungueltige oder fehlende Werte fallen auf den Default zurueck.
 */
declare(strict_types=1);

// @doc-note Eigenstaendige Ladbarkeit: app_security_env() stammt aus security_bootstrap.php; wird die
//           Konfiguration isoliert eingebunden, wird die Sicherheitsgrundlage hier nachgeladen.
if (!function_exists('app_security_env')) {
    require_once dirname(__DIR__) . '/includes/security_bootstrap.php';
}

if (!function_exists('app_event_config_int')) {
    /**
     * @doc-function live_app.config.event.app_event_config_int
     * @doc-purpose Liest einen ganzzahligen Umgebungswert und faellt bei ungueltigen oder nicht-positiven
     *             Werten auf einen sicheren Standardwert zurueck.
     * @doc-param string $key Name des Umgebungswerts.
     * @doc-param int $default Rueckfallwert (muss groesser als 0 sein).
     * @doc-return int Gepruefter Ganzzahlwert groesser 0.
     *
     * @param string $key Name des Umgebungswerts.
     * @param int $default Rueckfallwert (muss groesser als 0 sein).
     * @return int Gepruefter Ganzzahlwert groesser 0.
     */
    function app_event_config_int(string $key, int $default): int
    {
        $raw = trim(app_security_env($key, ''));
        if ($raw === '' || preg_match('/^[0-9]+$/', $raw) !== 1) {
            return $default;
        }

        $value = (int)$raw;
        return $value > 0 ? $value : $default;
    }
}

// @doc-section event-values
// @doc-purpose Setzt die zentralen Veranstaltungswerte mit DLRG-Sankt-Augustin-Vorgaben als Rueckfall.
if (!defined('EVENT_NAME')) {
    define('EVENT_NAME', app_security_env('EVENT_NAME', 'DLRG 24-Stunden-Schwimmen'));
}
if (!defined('ORG_NAME')) {
    define('ORG_NAME', app_security_env('ORG_NAME', 'DLRG Ortsgruppe St. Augustin e.V.'));
}
if (!defined('POOL_LENGTH_M')) {
    define('POOL_LENGTH_M', app_event_config_int('POOL_LENGTH_M', 100));
}
if (!defined('LANE_COUNT')) {
    define('LANE_COUNT', app_event_config_int('LANE_COUNT', 3));
}
