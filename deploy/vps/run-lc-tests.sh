#!/usr/bin/env bash
#
# @doc-file
# @doc-id deploy.vps.run-lc-tests
# @doc-kind script
# @doc-purpose Server-Runner fuer die LaneCounter-Last-/Atomicity-Suiten: prueft die Voraussetzungen,
#             legt bei Bedarf tests/.env.test an (interaktiv, chmod 600) und faehrt die Kategorie
#             lane_counter ueber den einheitlichen Test-Runner.
# @doc-entry Aufruf auf dem VPS: bash deploy/vps/run-lc-tests.sh
# @doc-input tests/ (Testbaum); beim ersten Lauf interaktive Eingaben (LC-URL, Benutzer, Passwort).
# @doc-output Konsolen-Zusammenfassung und tests/_results/aggregate.json; Exit-Code des Runners.
# @doc-side-effects Erzeugt/aendert tests/.env.test (chmod 600) und legt tests/_results/ an.
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
TESTS_DIR="${ROOT}/tests"
ENV_FILE="${TESTS_DIR}/.env.test"
EXAMPLE_FILE="${TESTS_DIR}/.env.test.example"

echo "== LaneCounter-Tests (Kategorie: lane_counter) =="
echo "Projektwurzel: ${ROOT}"

# 1) Voraussetzungen pruefen
if ! command -v php >/dev/null 2>&1; then
  echo "FEHLER: php-cli nicht gefunden. Bitte php-cli passend zur Server-PHP-Version installieren." >&2
  exit 2
fi

PHP_VER="$(php -r 'echo PHP_VERSION;')"
echo "PHP-Version: ${PHP_VER}"
if ! php -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);'; then
  echo "FEHLER: PHP >= 8.2 erforderlich (gefunden ${PHP_VER})." >&2
  exit 2
fi

if ! php -r 'exit(extension_loaded("curl") ? 0 : 1);'; then
  PKG_VER="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
  echo "FEHLER: PHP-Erweiterung 'curl' fehlt in der CLI." >&2
  echo "        Installation auf dem Server: apt-get install -y php${PKG_VER}-curl" >&2
  echo "        Kontrolle danach: php -m | grep -i curl" >&2
  exit 2
fi

if [[ ! -f "${TESTS_DIR}/run-all.php" ]]; then
  echo "FEHLER: ${TESTS_DIR}/run-all.php fehlt. Zuerst die Testdateien hochladen" >&2
  echo "        (lokal: pwsh .\\deploy\\vps\\push-lc-tests.ps1 -Vps <user@host>)." >&2
  exit 2
fi

# 2) Konfiguration sicherstellen (nur beim ersten Lauf interaktiv)
if [[ ! -f "${ENV_FILE}" ]]; then
  echo
  echo "Erste Einrichtung: tests/.env.test wird angelegt."
  echo "Das Passwort wird nicht angezeigt und bleibt ausschliesslich in dieser Datei (chmod 600)."
  read -r -p "LaneCounter-Basis-URL (z. B. https://lc.example.org): " lc_url
  read -r -p "LaneCounter-Benutzer [admin]: " lc_user
  lc_user="${lc_user:-admin}"
  read -r -s -p "LaneCounter-Passwort: " lc_pass
  echo

  if [[ -z "${lc_url}" || -z "${lc_pass}" ]]; then
    echo "FEHLER: URL und Passwort duerfen nicht leer sein." >&2
    exit 2
  fi

  umask 077
  {
    echo "# Automatisch erzeugt durch deploy/vps/run-lc-tests.sh - NICHT versionieren."
    echo "TH_ALLOW_PRODUCTION=1"
    echo "TH_LC_URL=${lc_url}"
    echo "TH_LC_USER=${lc_user}"
    echo "TH_LC_PASS=${lc_pass}"
  } > "${ENV_FILE}"
  chmod 600 "${ENV_FILE}"
  echo "tests/.env.test angelegt (chmod 600)."
else
  echo "tests/.env.test vorhanden - Einrichtung wird uebersprungen."
fi

# 3) Ergebnisverzeichnis und Lauf
mkdir -p "${TESTS_DIR}/_results"

echo
echo "Starte: php tests/run-all.php --category=lane_counter"
echo "--------------------------------------------------------"
set +e
( cd "${ROOT}" && php tests/run-all.php --category=lane_counter )
rc=$?
set -e
echo "--------------------------------------------------------"

echo "Exit-Code: ${rc}  (0=OK, 1=FAIL, 2=SETUP, 3=SKIP)"
echo "Report:    ${TESTS_DIR}/_results/aggregate.json"
if [[ -d "${TESTS_DIR}/_results" ]]; then
  echo "Ergebnisdateien:"
  ls -1 "${TESTS_DIR}/_results" | sed 's/^/  - /'
fi

exit "${rc}"
