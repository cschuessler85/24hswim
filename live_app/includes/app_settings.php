<?php
/**
 * @doc-file
 * @doc-id live_app.includes.app_settings
 * @doc-kind helper-module
 * @doc-purpose Liest und schreibt aplikationsweite Schalter (Tabelle app_settings), die bewusst NICHT an
 *             einen einzelnen Benutzer gebunden sind (z. B. den globalen An/Aus-Schalter des Bugreports).
 * @doc-entry Wird von Seitencontrollern und Endpunkten eingebunden (ueber functions.php).
 * @doc-input PDO-Verbindung sowie Schluessel/Wert-Paare.
 * @doc-output Schalterwerte als String bzw. Wahrheitswerte sowie der Schreib-Erfolg als bool.
 * @doc-side-effects Liest und schreibt die Tabelle app_settings.
 */
declare(strict_types=1);

/**
 * Liest einen aplikationsweiten Schalterwert.
 *
 * @doc-function live_app.includes.app_settings.app_setting_get
 * @doc-purpose Liefert den gespeicherten Wert eines app-weiten Schalters oder den uebergebenen Standard.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param string $key Schluesselname (max. 64 Zeichen).
 * @doc-param string $default Rueckfallwert, wenn der Schalter nicht gesetzt ist oder ein Fehler auftritt.
 * @doc-return string Gespeicherter Wert oder Rueckfallwert.
 * @doc-side-effects Liest app_settings; Fehler werden nur protokolliert.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param string $key Schluesselname.
 * @param string $default Rueckfallwert.
 * @return string Gespeicherter Wert oder Rueckfallwert.
 */
function app_setting_get(PDO $pdo, string $key, string $default = ''): string
{
    $key = trim($key);
    if ($key === '') {
        return $default;
    }
    try {
        $stmt = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        if (is_string($value)) {
            return $value;
        }
    } catch (Throwable $e) {
        app_log_error('App-Einstellung konnte nicht geladen werden (' . $key . '): ' . $e->getMessage());
    }
    return $default;
}

/**
 * Schreibt einen aplikationsweiten Schalterwert (Upsert).
 *
 * @doc-function live_app.includes.app_settings.app_setting_set
 * @doc-purpose Speichert einen app-weiten Schalter atomar per Upsert; lange Werte werden gekappt.
 * @doc-param PDO $pdo Aktive Datenbankverbindung.
 * @doc-param string $key Schluesselname (max. 64 Zeichen).
 * @doc-param string $value Neuer Wert (max. 255 Zeichen).
 * @doc-return bool True bei erfolgreichem Schreiben, sonst false.
 * @doc-side-effects Schreibt die Tabelle app_settings.
 *
 * @param PDO $pdo Aktive Datenbankverbindung.
 * @param string $key Schluesselname.
 * @param string $value Neuer Wert.
 * @return bool True bei Erfolg.
 */
function app_setting_set(PDO $pdo, string $key, string $value): bool
{
    $key = trim($key);
    if ($key === '' || strlen($key) > 64) {
        return false;
    }
    $value = (string)$value;
    if (strlen($value) > 255) {
        $value = substr($value, 0, 255);
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO app_settings (setting_key, setting_value) VALUES (:k, :v)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $stmt->execute([':k' => $key, ':v' => $value]);
        return true;
    } catch (Throwable $e) {
        app_log_error('App-Einstellung konnte nicht gespeichert werden (' . $key . '): ' . $e->getMessage());
        return false;
    }
}

/**
 * Interpretiert einen app-weiten Schalter als Wahrheitswert.
 *
 * @doc-function live_app.includes.app_settings.app_setting_bool
 * @doc-purpose Vereinheitlicht die Auswertung boolescher Schalter (1/true/yes/on = aktiv).
 * @doc-param PDO|null $pdo Aktive Datenbankverbindung oder null.
 * @doc-param string $key Schluesselname.
 * @doc-param bool $default Rueckfallwert, wenn keine Datenbank verfuegbar ist.
 * @doc-return bool True, wenn der Schalter aktiv ist.
 *
 * @param PDO|null $pdo Aktive Datenbankverbindung oder null.
 * @param string $key Schluesselname.
 * @param bool $default Rueckfallwert.
 * @return bool True, wenn aktiv.
 */
function app_setting_bool(?PDO $pdo, string $key, bool $default = false): bool
{
    if (!$pdo instanceof PDO) {
        return $default;
    }
    $raw = strtolower(trim(app_setting_get($pdo, $key, $default ? '1' : '0')));
    return in_array($raw, ['1', 'true', 'yes', 'on'], true);
}
