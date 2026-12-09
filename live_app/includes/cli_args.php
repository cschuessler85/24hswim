<?php
/**
 * @doc-file
 * @doc-id live_app.includes.cli_args
 * @doc-kind library
 * @doc-purpose Einheitlicher Parser fuer CLI-Argumente (--key=value und Positionsparameter). Er beseitigt
 *             die frueher doppelt vorhandene Logik in scripts/devops.php und seed_test_data.php (ARCH-19).
 * @doc-entry Wird von privaten CLI-Skripten per require_once eingebunden.
 * @doc-input Roh-Argumentliste (typisch globales $argv).
 * @doc-output Assoziative Optionsliste bzw. Modus plus Optionsliste.
 * @doc-side-effects Keine (reine Funktionen).
 * @doc-note Nur --key=value bzw. --flag-Formen werden als Optionen verstanden; ein Flag ohne "=" erhaelt
 *           den Wert "1". Der erste Parameter ohne fuehrende Striche gilt als Modus/Positionsargument.
 */
declare(strict_types=1);

/**
 * Wandelt Rohargumente in Modus und Optionsliste um.
 *
 * @doc-function live_app.includes.cli_args.cli_parse_args
 * @doc-purpose Trennt den ersten Positionsparameter (Modus) von --key=value-Optionen.
 * @doc-param array<int,string> $argv Rohargumente (inkl. Programmpfad an Position 0).
 * @doc-return array{mode:string,opts:array<string,string>} Modus und Optionsliste.
 *
 * @param array<int,string> $argv Rohargumente (inkl. Programmpfad an Position 0).
 * @return array{mode:string,opts:array<string,string>}
 */
if (!function_exists('cli_parse_args')) {
    function cli_parse_args(array $argv): array
    {
        $mode = '';
        $opts = [];
        foreach (array_slice($argv, 1) as $arg) {
            if (str_starts_with($arg, '--')) {
                $eq = strpos($arg, '=');
                if ($eq === false) {
                    $opts[substr($arg, 2)] = '1';
                } else {
                    $opts[substr($arg, 2, $eq - 2)] = substr($arg, $eq + 1);
                }
            } elseif ($mode === '') {
                $mode = $arg;
            }
        }
        return ['mode' => $mode, 'opts' => $opts];
    }
}

/**
 * Liest ausschliesslich die --key=value-Optionen aus den Rohargumenten.
 *
 * @doc-function live_app.includes.cli_args.cli_parse_opts
 * @doc-purpose Kompakter Zugriff auf die Optionsliste fuer Skripte ohne Modusparameter.
 * @doc-param array<int,string> $argv Rohargumente (inkl. Programmpfad an Position 0).
 * @doc-return array<string,string> Optionsliste ohne fuehrendes "--" (Wert "1" bei Flags ohne "=").
 *
 * @param array<int,string> $argv Rohargumente (inkl. Programmpfad an Position 0).
 * @return array<string,string> Optionsliste ohne fuehrendes "--".
 */
if (!function_exists('cli_parse_opts')) {
    function cli_parse_opts(array $argv): array
    {
        return cli_parse_args($argv)['opts'];
    }
}
