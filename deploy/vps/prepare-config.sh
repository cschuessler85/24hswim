#!/usr/bin/env bash
#
# deploy/vps/prepare-config.sh
# Erzeugt aus den Deploy-Vorlagen fertige Konfigurationsdateien fuer den VPS:
# die Domains werden eingesetzt und ALLE Datenbank-Platzhalter (CHANGE_ME_*)
# durch frisch generierte Zufallspasswoerter ersetzt. Die versionierten
# Vorlagen bleiben unveraendert; die Ergebnisse landen in einem Zielverzeichnis.
#
# Nutzung:
#   bash prepare-config.sh <checkdeck-domain> <lanecounter-domain> [zielverzeichnis] [php-version]
#
# Beispiel:
#   sudo bash deploy/vps/prepare-config.sh dlrg.example.de lc.example.de /root/checkdeck-config 8.4
#
# ACHTUNG: Die erzeugte passwords.txt enthaelt Klartext-Passwoerter. Sie wird mit
# Rechten 0600 (nur root) angelegt und darf niemals in Git oder ein Ticket.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
ENV_EXAMPLE="${REPO_ROOT}/live_app/config/.env.example"

usage() {
    cat <<'EOF'
Aufruf: prepare-config.sh <checkdeck-domain> <lanecounter-domain> [zielverzeichnis] [php-version]

  checkdeck-domain     z. B. dlrg.example.de
  lanecounter-domain   z. B. lc.example.de
  zielverzeichnis      Default: /root/checkdeck-config
  php-version          Default: 8.4 (setzt CHANGE_ME_PHPVER in den Vorlagen)

Erzeugt im Zielverzeichnis: setup_db_users.sql, nginx-checkdeck.conf,
nginx-lanecounter.conf, php-fpm-tuning.conf, cron-checkdeck, .env,
lanecounter-config.json, passwords.txt (0600).
EOF
}

DOMAIN_CD="${1:-}"
DOMAIN_LC="${2:-}"
OUT_DIR="${3:-/root/checkdeck-config}"
PHPVER="${4:-8.4}"

if [[ -z "$DOMAIN_CD" || -z "$DOMAIN_LC" ]]; then
    usage
    exit 2
fi

for f in "${SCRIPT_DIR}/setup_db_users.sql" \
         "${SCRIPT_DIR}/nginx-checkdeck.conf" \
         "${SCRIPT_DIR}/nginx-lanecounter.conf" \
         "${SCRIPT_DIR}/php-fpm-tuning.conf" \
         "${SCRIPT_DIR}/cron-checkdeck" \
         "${ENV_EXAMPLE}"; do
    if [[ ! -f "$f" ]]; then
        echo "Vorlage fehlt: $f" >&2
        exit 1
    fi
done

# Erzeugt ein langes, zufaelliges Passwort ohne Shell-/SQL-Sonderzeichen.
gen_pw() {
    local raw
    if command -v openssl >/dev/null 2>&1; then
        raw="$(openssl rand -base64 48)"
    else
        raw="$(head -c 48 /dev/urandom | base64)"
    fi
    printf '%s' "$raw" | tr -d '\n=' | tr '/+' '_-'
}

# Maskiert Zeichen, die im sed-Replacement eine Sonderbedeutung haetten.
sed_escape() {
    printf '%s' "$1" | sed -e 's/[&|\\]/\\&/g'
}

# Ersetzt einen Platzhalter ueberall in der Zieldatei.
replace_all() {
    local file="$1" placeholder="$2" value
    value="$(sed_escape "$3")"
    sed -i "s|${placeholder}|${value}|g" "$file"
}

# Ersetzt eine ganze .env-Zeile (Schluessel=<neuer Wert>).
replace_env_line() {
    local file="$1" key="$2" value
    value="$(sed_escape "$3")"
    sed -i "s|^${key}=.*|${key}=${value}|" "$file"
}

mkdir -p "$OUT_DIR"
chmod 700 "$OUT_DIR"

cp "${SCRIPT_DIR}/setup_db_users.sql"        "${OUT_DIR}/setup_db_users.sql"
cp "${SCRIPT_DIR}/nginx-checkdeck.conf"      "${OUT_DIR}/nginx-checkdeck.conf"
cp "${SCRIPT_DIR}/nginx-lanecounter.conf"    "${OUT_DIR}/nginx-lanecounter.conf"
cp "${SCRIPT_DIR}/php-fpm-tuning.conf"       "${OUT_DIR}/php-fpm-tuning.conf"
cp "${SCRIPT_DIR}/cron-checkdeck"            "${OUT_DIR}/cron-checkdeck"
cp "${ENV_EXAMPLE}"                          "${OUT_DIR}/.env"

PW_MIGRATOR="$(gen_pw)"
PW_BACKUP="$(gen_pw)"
PW_APP="$(gen_pw)"
PW_BRIDGE="$(gen_pw)"
PW_LANE="$(gen_pw)"

# --- Domains ---
replace_all "${OUT_DIR}/nginx-checkdeck.conf"   "CHANGE_ME_CHECKDECK_DOMAIN"   "$DOMAIN_CD"
replace_all "${OUT_DIR}/nginx-lanecounter.conf" "CHANGE_ME_LANECOUNTER_DOMAIN" "$DOMAIN_LC"

# --- PHP-Version (CHANGE_ME_PHPVER in nginx- und FPM-Vorlagen) ---
for f in "${OUT_DIR}/nginx-checkdeck.conf" \
         "${OUT_DIR}/nginx-lanecounter.conf" \
         "${OUT_DIR}/php-fpm-tuning.conf"; do
    replace_all "$f" "CHANGE_ME_PHPVER" "$PHPVER"
done

# --- Datenbank-Passwoerter (SQL-Rechtvorlage) ---
replace_all "${OUT_DIR}/setup_db_users.sql" "CHANGE_ME_MIGRATOR" "$PW_MIGRATOR"
replace_all "${OUT_DIR}/setup_db_users.sql" "CHANGE_ME_BACKUP"   "$PW_BACKUP"
replace_all "${OUT_DIR}/setup_db_users.sql" "CHANGE_ME_APP"      "$PW_APP"
replace_all "${OUT_DIR}/setup_db_users.sql" "CHANGE_ME_BRIDGE"   "$PW_BRIDGE"
replace_all "${OUT_DIR}/setup_db_users.sql" "CHANGE_ME_LANE"     "$PW_LANE"

# --- Datenbank-Passwoerter (Cron: Backup/DSGVO inline) ---
replace_all "${OUT_DIR}/cron-checkdeck" "CHANGE_ME_BACKUP"   "$PW_BACKUP"
replace_all "${OUT_DIR}/cron-checkdeck" "CHANGE_ME_MIGRATOR" "$PW_MIGRATOR"

# --- .env (Anwendungszugang + Origin) ---
replace_env_line "${OUT_DIR}/.env" "DB_USER"        "cd_app"
replace_env_line "${OUT_DIR}/.env" "DB_PASS"        "$PW_APP"
replace_env_line "${OUT_DIR}/.env" "LC_DB_USER"     "cd_bridge"
replace_env_line "${OUT_DIR}/.env" "LC_DB_PASS"     "$PW_BRIDGE"
replace_env_line "${OUT_DIR}/.env" "APP_ORIGIN"     "https://${DOMAIN_CD}"
replace_env_line "${OUT_DIR}/.env" "WEBAUTHN_RP_ID" "${DOMAIN_CD}"
replace_env_line "${OUT_DIR}/.env" "BUG_REPORT_EMAIL" "bugreport@${DOMAIN_CD}"

# --- LaneCounter-Konfiguration ---
cat > "${OUT_DIR}/lanecounter-config.json" <<EOF
{
  "db_host": "127.0.0.1",
  "db_name": "dlrg_schwimmen",
  "db_user": "lc_app",
  "db_pass": "${PW_LANE}"
}
EOF

# --- Passwort-Uebersicht ---
cat > "${OUT_DIR}/passwords.txt" <<EOF
Check Deck - generierte DB-Passwoerter ($(date -u +%Y-%m-%dT%H:%M:%SZ))
Nur fuer root lesbar halten (chmod 600). Niemals in Git oder ein Ticket.

cd_migrator : ${PW_MIGRATOR}
cd_backup   : ${PW_BACKUP}
cd_app      : ${PW_APP}
cd_bridge   : ${PW_BRIDGE}
lc_app      : ${PW_LANE}

Domains: ${DOMAIN_CD} / ${DOMAIN_LC}
EOF

chmod 600 "${OUT_DIR}/.env" "${OUT_DIR}/lanecounter-config.json" "${OUT_DIR}/passwords.txt"

cat <<EOF

Fertig. Zielverzeichnis: ${OUT_DIR}  (PHP-Version: ${PHPVER})
  - setup_db_users.sql        (5 Passwoerter gesetzt)
  - nginx-checkdeck.conf      (${DOMAIN_CD})
  - nginx-lanecounter.conf    (${DOMAIN_LC})
  - php-fpm-tuning.conf       (CHANGE_ME_PHPVER -> ${PHPVER})
  - cron-checkdeck            (Backup-/DSGVO-Passwoerter gesetzt)
  - .env                      (cd_app / cd_bridge, Origin gesetzt)
  - lanecounter-config.json   (lc_app)
  - passwords.txt             (0600, Uebersicht)

Weiter laut DEPLOYMENT_CHECKLIST.md:
  sudo mariadb < ${OUT_DIR}/setup_db_users.sql
  sudo cp ${OUT_DIR}/nginx-checkdeck.conf    /etc/nginx/sites-available/checkdeck
  sudo cp ${OUT_DIR}/nginx-lanecounter.conf  /etc/nginx/sites-available/lanecounter
  sudo cp ${OUT_DIR}/php-fpm-tuning.conf     /etc/php/${PHPVER}/fpm/pool.d/checkdeck.conf
  sudo cp ${OUT_DIR}/cron-checkdeck          /etc/cron.d/checkdeck
  sudo cp ${OUT_DIR}/.env                    /var/www/checkdeck/live_app/config/.env
  sudo cp ${OUT_DIR}/lanecounter-config.json /var/www/lanecounter/config.json
EOF
