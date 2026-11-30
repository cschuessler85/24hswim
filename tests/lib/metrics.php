<?php
/**
 * @doc-file
 * @doc-id tests.lib.metrics
 * @doc-kind test-library
 * @doc-purpose Messwerkzeuge der Testsuite: Perzentile (p50/p95/p99), Systemauslastung (RAM, Load, CPU),
 *             Dateisystem-Kennzahlen und Durchsatzberechnung fuer Last- und Stresslaeufe.
 * @doc-entry Wird von lib/harness.php eingebunden.
 * @doc-input Wertefelder (Laufzeiten) bzw. Systempfade.
 * @doc-output Kennzahlen als skalare Werte.
 * @doc-side-effects Liest /proc und das Dateisystem; keine Schreibzugriffe.
 * @doc-note Auf Linux (Ziel-VPS) aus /proc; auf Windows werden die betroffenen Kennzahlen als null
 *           zurueckgegeben, damit die Suiten portabel bleiben.
 */
declare(strict_types=1);

/**
 * Berechnet Perzentile und Kennzahlen eines Wertefeldes.
 *
 * @doc-function tests.lib.metrics.th_percentiles
 * @doc-purpose Ermittelt p50/p90/p95/p99, Min/Max/Mittel und Anzahl aus Laufzeiten.
 * @param array<int,float> $values Werte (z.B. Millisekunden).
 * @return array{count:int,min:float,max:float,mean:float,p50:float,p90:float,p95:float,p99:float}
 */
function th_percentiles(array $values): array
{
    $values = array_values(array_map('floatval', $values));
    $n = count($values);
    if ($n === 0) {
        return ['count' => 0, 'min' => 0.0, 'max' => 0.0, 'mean' => 0.0, 'p50' => 0.0, 'p90' => 0.0, 'p95' => 0.0, 'p99' => 0.0];
    }
    sort($values, SORT_NUMERIC);

    $pick = static function (float $q) use ($values, $n): float {
        if ($n === 1) {
            return $values[0];
        }
        $pos = ($n - 1) * $q;
        $lo = (int)floor($pos);
        $hi = (int)ceil($pos);
        if ($lo === $hi) {
            return $values[$lo];
        }
        return $values[$lo] + ($values[$hi] - $values[$lo]) * ($pos - $lo);
    };

    return [
        'count' => $n,
        'min'   => round($values[0], 3),
        'max'   => round($values[$n - 1], 3),
        'mean'  => round(array_sum($values) / $n, 3),
        'p50'   => round($pick(0.50), 3),
        'p90'   => round($pick(0.90), 3),
        'p95'   => round($pick(0.95), 3),
        'p99'   => round($pick(0.99), 3),
    ];
}

/**
 * Ermittelt die RAM-Auslastung in Prozent.
 *
 * @doc-function tests.lib.metrics.th_ram_percent
 * @doc-purpose Liest die Speicherauslastung fuer die 1-GB-Budgetpruefung.
 * @return float|null Prozent (0-100) oder null, wenn nicht ermittelbar.
 */
function th_ram_percent(): ?float
{
    if (is_readable('/proc/meminfo')) {
        $data = (string)@file_get_contents('/proc/meminfo');
        if (preg_match('/MemTotal:\s+(\d+)\s+kB/i', $data, $m1) === 1
            && preg_match('/MemAvailable:\s+(\d+)\s+kB/i', $data, $m2) === 1) {
            $total = (float)$m1[1];
            $avail = (float)$m2[1];
            if ($total > 0) {
                return round(100.0 * ($total - $avail) / $total, 2);
            }
        }
    }
    return null;
}

/**
 * Ermittelt die RAM-Groesse in Megabyte.
 *
 * @doc-function tests.lib.metrics.th_ram_total_mb
 * @doc-purpose Liefert den Gesamtspeicher fuer Budgetbetrachtungen.
 * @return float|null Megabyte oder null.
 */
function th_ram_total_mb(): ?float
{
    if (is_readable('/proc/meminfo')) {
        $data = (string)@file_get_contents('/proc/meminfo');
        if (preg_match('/MemTotal:\s+(\d+)\s+kB/i', $data, $m) === 1) {
            return round((float)$m[1] / 1024.0, 1);
        }
    }
    return null;
}

/**
 * Ermittelt die 1-Minuten-Load.
 *
 * @doc-function tests.lib.metrics.th_load1
 * @doc-purpose Liest die Systemlast fuer Belastungsgrenzen.
 * @return float|null Load oder null.
 */
function th_load1(): ?float
{
    if (is_readable('/proc/loadavg')) {
        $raw = (string)@file_get_contents('/proc/loadavg');
        $parts = preg_split('/\s+/', trim($raw));
        if (is_array($parts) && isset($parts[0]) && is_numeric($parts[0])) {
            return round((float)$parts[0], 2);
        }
    }
    return null;
}

/**
 * Ermittelt den freien Speicher eines Pfades in Megabyte.
 *
 * @doc-function tests.lib.metrics.th_disk_free_mb
 * @doc-purpose Ueberwacht das 10-GB-Budget und das FS-Wachstum.
 * @param string $path Pfad.
 * @return float|null Megabyte oder null.
 */
function th_disk_free_mb(string $path): ?float
{
    $free = @disk_free_space($path);
    return is_float($free) || is_int($free) ? round((float)$free / 1048576.0, 1) : null;
}

/**
 * Ermittelt die Speichernutzung eines Pfades in Prozent.
 *
 * @doc-function tests.lib.metrics.th_disk_used_percent
 * @doc-purpose Abort-Kriterium fuer Stresslaeufe (FS-Fuellung).
 * @param string $path Pfad.
 * @return float|null Prozent oder null.
 */
function th_disk_used_percent(string $path): ?float
{
    $free = @disk_free_space($path);
    $total = @disk_total_space($path);
    if (($free === false || $total === false) || (float)$total <= 0) {
        return null;
    }
    return round(100.0 * ((float)$total - (float)$free) / (float)$total, 2);
}

/**
 * Ermittelt die CPU-Auslastung in Prozent ueber ein kurzes Intervall.
 *
 * @doc-function tests.lib.metrics.th_cpu_percent
 * @doc-purpose Beobachtet die CPU unter Last (Linux).
 * @param float $sampleSeconds Messfenster in Sekunden.
 * @return float|null Prozent oder null.
 */
function th_cpu_percent(float $sampleSeconds = 0.5): ?float
{
    if (!is_readable('/proc/stat')) {
        return null;
    }
    $read = static function (): ?array {
        $line = @file('/proc/stat');
        if (!is_array($line) || !isset($line[0])) {
            return null;
        }
        if (preg_match('/^cpu\s+(.*)$/', trim($line[0]), $m) !== 1) {
            return null;
        }
        $cols = array_map('intval', preg_split('/\s+/', trim($m[1])) ?: []);
        if (count($cols) < 4) {
            return null;
        }
        $idle = $cols[3] + ($cols[4] ?? 0);
        return ['total' => array_sum($cols), 'idle' => $idle];
    };

    $a = $read();
    usleep((int)max(0, $sampleSeconds * 1_000_000));
    $b = $read();
    if ($a === null || $b === null) {
        return null;
    }
    $dt = $b['total'] - $a['total'];
    $di = $b['idle'] - $a['idle'];
    if ($dt <= 0) {
        return null;
    }
    return round(100.0 * ($dt - $di) / $dt, 2);
}

/**
 * Berechnet Durchsatz und Fehlerrate eines Lastlaufs.
 *
 * @doc-function tests.lib.metrics.th_throughput
 * @doc-purpose Verdichtet Anfragezahl, Dauer und Fehler zu RPS und Fehlerquote.
 * @param int $requests Anzahl Anfragen.
 * @param float $durationS Dauer in Sekunden.
 * @param int $errors Fehleranzahl.
 * @return array{rps:float,error_rate:float,requests:int,duration_s:float,errors:int}
 */
function th_throughput(int $requests, float $durationS, int $errors): array
{
    $seconds = max(0.001, $durationS);
    return [
        'rps'         => round($requests / $seconds, 2),
        'error_rate'  => $requests > 0 ? round(100.0 * $errors / $requests, 2) : 0.0,
        'requests'    => $requests,
        'duration_s'  => round($durationS, 3),
        'errors'      => $errors,
    ];
}
