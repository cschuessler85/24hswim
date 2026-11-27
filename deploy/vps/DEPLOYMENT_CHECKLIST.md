# Deployment-Checkliste – Check Deck + LaneCounter auf dem VPS

Chronologische Copy-Paste-Anleitung für den Strato-Linux-VPS (Debian 12, 1 vCPU, 1 GB RAM,
kein Docker). LEMP: nginx + PHP-FPM 8.3 (Sury) + MariaDB auf `127.0.0.1:3306`.

Zielstruktur:

| Anwendung    | Pfad                          | Öffentlicher Webroot            | Domain                          |
| ------------ | ----------------------------- | ------------------------------- | ------------------------------- |
| Check Deck   | `/var/www/checkdeck/`         | `/var/www/checkdeck/live_web`   | `CHANGE_ME_CHECKDECK_DOMAIN`   |
| LaneCounter  | `/var/www/lanecounter/`       | `/var/www/lanecounter/php`      | `CHANGE_ME_LANECOUNTER_DOMAIN`     |

Beide Anwendungen teilen sich **eine** Datenbank (`dlrg_schwimmen`) und **einen** PHP-FPM-Socket.

> **Sicherheit:** In allen hier beschriebenen Schritten werden ausschließlich Platzhalter
> (`CHANGE_ME_*`) verwendet – auch für die Domains (`CHANGE_ME_CHECKDECK_DOMAIN` und
> `CHANGE_ME_LANECOUNTER_DOMAIN`). Echte Passwörter und Hostnamen trägst du erst auf dem Server ein –
> niemals in Dateien, Tickets oder Git. `deploy/` enthält nur Schema- und Recht-Vorlagen ohne Daten
> und ohne Secrets und wird daher mitversioniert; `.env`, Passwörter und Backups bleiben ignoriert.

Alle Befehle werden als `root` bzw. mit `sudo` ausgeführt, sofern nicht anders angegeben.

---

## Schritt 1 – Systempakete, Zeitzone und Benutzer

```bash
# Zeitzone (Cron und Logs laufen in deutscher Zeit).
sudo timedatectl set-timezone Europe/Berlin

# nginx, MariaDB, Hilfsmittel.
sudo apt update
sudo apt install -y nginx mariadb-server unzip curl ca-certificates

# PHP 8.3 aus dem Sury-Repo (Debian 12 liefert nur 8.2).
sudo apt install -y apt-transport-https lsb-release gnupg2
sudo curl -sSLo /usr/share/keyrings/deb.sury.org-php.gpg https://packages.sury.org/php/apt.gpg
echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" \
  | sudo tee /etc/apt/sources.list.d/sury-php.list
sudo apt update
sudo apt install -y php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-gd

# Let's Encrypt.
sudo apt install -y certbot python3-certbot-nginx
```

Prüfen:

```bash
php -v                      # erwartet: PHP 8.3.x
systemctl status nginx mariadb --no-pager
```

---

## Schritt 2 – Code ablegen (Split-Webroot)

```bash
# Verzeichnisse anlegen.
sudo mkdir -p /var/www/checkdeck /var/www/lanecounter

# Check Deck hochladen (z. B. per scp/rsync des Projektordners), Zielstruktur:
#   /var/www/checkdeck/live_web/    (öffentlich)
#   /var/www/checkdeck/live_app/    (privat, NICHT über nginx erreichbar)
#   /var/www/checkdeck/docs/        (optional, nur zur Einsicht)

# LaneCounter hochladen (PHP-Variante). Zielstruktur:
#   /var/www/lanecounter/php/       (öffentlich)
#   /var/www/lanecounter/static/    (Assets)
#   /var/www/lanecounter/config.json
#   /var/www/lanecounter/data/      (falls vorhanden)
```

Schreibrechte für den Webserver-Benutzer (nur die Laufzeitverzeichnisse):

```bash
sudo mkdir -p /var/www/checkdeck/live_app/storage/{sessions,logs,backups}
sudo chown -R www-data:www-data /var/www/checkdeck/live_app/storage
sudo chmod 0700 /var/www/checkdeck/live_app/storage/sessions
sudo chmod 0750 /var/www/checkdeck/live_app/storage
```

> **Leak-Check:** Hochgeladene `.env`, `.htpasswd`, `storage/`, `vendor/`, `*_AUDIT.md` und
> `deploy/` dürfen **nie** unter `live_web/` liegen.

---

## Schritt 3 – Datenbankbenutzer anlegen (5-User-Modell)

Datei `setup_db_users.sql` auf den Server kopieren, **alle `CHANGE_ME_*` durch echte, lange
Zufallspasswörter ersetzen** und ausführen:

```bash
# Passwörter sicher erzeugen (je Benutzer ein eigener Wert), z. B.:
openssl rand -base64 32

# Platzhalter in der Datei ersetzen (Editor), dann:
sudo mariadb < /root/deploy/vps/setup_db_users.sql
```

Erwartete Kontrollausgabe am Ende: `SHOW GRANTS` für `cd_migrator`, `cd_backup`, `cd_app`,
`cd_bridge`, `lc_app` – jeweils beschränkt auf `@'127.0.0.1'`.

Passwort-Zuordnung merken:

| Benutzer      | Verwendung                                   | Ablage                                 |
| ------------- | -------------------------------------------- | -------------------------------------- |
| `cd_migrator` | CLI-Migration/DSGVO (DDL, `--force`)         | nur direkt eintippen, **nicht** `.env` |
| `cd_backup`   | Backup-Cron                                  | inline in Cron-ENV                     |
| `cd_app`      | Check Deck Anwendung                         | `.env` (`DB_USER`/`DB_PASS`)           |
| `cd_bridge`   | Brücke Check Deck ↔ LaneCounter              | `.env` (`LC_DB_USER`/`LC_DB_PASS`)     |
| `lc_app`      | LaneCounter Anwendung                        | `config.json` (`db_user`/`db_pass`)    |

---

## Schritt 4 – Schemas einspielen

Zuerst das Check-Deck-Schema (als `cd_migrator`), dann das LaneCounter-Schema.

```bash
# Check-Deck-Grundschema:
sudo mariadb -u cd_migrator -p dlrg_schwimmen < /var/www/checkdeck/live_app/setup.sql

# Idempotente Migration + Audit-Trigger (Marker: storage/.schema_v5.migrated):
cd /var/www/checkdeck/live_app
sudo -u www-data php scripts/migrate.php --force-triggers

# LaneCounter-Schema (1:1 aus init_db()):
sudo mariadb -u cd_migrator -p dlrg_schwimmen < /root/deploy/vps/lanecounter_schema.sql
```

Prüfen:

```bash
sudo mariadb -u cd_migrator -p dlrg_schwimmen -e "SHOW TABLES;"
# Erwartet u. a.: teilnehmer, teams, startnummern, lc_bindung, bahn_ereignisse, audit_log,
#                 benutzer, clients, schwimmer, actions
```

---

## Schritt 5 – MariaDB konfigurieren

```bash
sudo cp /root/deploy/vps/mariadb-99-checkdeck.cnf /etc/mysql/mariadb.conf.d/99-checkdeck.cnf
sudo systemctl restart mariadb
sudo mariadb -e "SELECT @@bind_address, @@innodb_buffer_pool_size, @@max_connections, @@time_zone;"
# Erwartet: 127.0.0.1 | 268435456 | 24 | +00:00
```

---

## Schritt 6 – PHP-FPM konfigurieren

```bash
sudo cp /root/deploy/vps/php-fpm-tuning.conf /etc/php/8.3/fpm/pool.d/checkdeck.conf
sudo php-fpm8.3 -t
sudo systemctl restart php8.3-fpm
systemctl status php8.3-fpm --no-pager
ls -l /run/php/php8.3-fpm-checkdeck.sock     # Socket muss existieren
```

> **Urkunden:** Im Live-Betrieb gilt `memory_limit = 64M`. Erst für die mPDF-Urkundenerzeugung
> (`export.php`) nach der Veranstaltung im Pool auf `256M` anheben und `sudo systemctl reload php8.3-fpm`.
> Mit `pm.max_children = 3` bleibt auch dann `3 × 256M = 768M` unter dem 1-GB-Limit.

---

## Schritt 7 – nginx-Serverblöcke und TLS

```bash
sudo cp /root/deploy/vps/nginx-checkdeck.conf   /etc/nginx/sites-available/checkdeck
sudo cp /root/deploy/vps/nginx-lanecounter.conf /etc/nginx/sites-available/lanecounter

# LaneCounter-Domain in der Datei bestätigen (Standard: CHANGE_ME_LANECOUNTER_DOMAIN):
sudo nano /etc/nginx/sites-available/lanecounter

sudo ln -sf /etc/nginx/sites-available/checkdeck   /etc/nginx/sites-enabled/checkdeck
sudo ln -sf /etc/nginx/sites-available/lanecounter /etc/nginx/sites-enabled/lanecounter

# Standardseite entfernen (falls vorhanden).
sudo rm -f /etc/nginx/sites-enabled/default

sudo nginx -t && sudo systemctl reload nginx
```

TLS-Zertifikate ausstellen (ergänzt die `ssl_certificate`-Pfade):

```bash
sudo certbot --nginx -d CHANGE_ME_CHECKDECK_DOMAIN -d CHANGE_ME_LANECOUNTER_DOMAIN
sudo systemctl reload nginx
```

Prüfen:

```bash
curl -sI https://CHANGE_ME_CHECKDECK_DOMAIN | head -n 20   # HTTP/2 200/302, HSTS-Header
curl -sI https://CHANGE_ME_LANECOUNTER_DOMAIN | head -n 20
```

---

## Schritt 8 – Anwendungs-Konfiguration

### Check Deck (`/var/www/checkdeck/live_app/config/.env`)

```bash
sudo cp /var/www/checkdeck/live_app/config/.env.example /var/www/checkdeck/live_app/config/.env
sudo nano /var/www/checkdeck/live_app/config/.env
sudo chown www-data:www-data /var/www/checkdeck/live_app/config/.env
sudo chmod 0640 /var/www/checkdeck/live_app/config/.env
```

In der `.env` **zwingend** setzen:

```
APP_ENV=production
APP_DEBUG=0
APP_ORIGIN=https://CHANGE_ME_CHECKDECK_DOMAIN
WEBAUTHN_RP_ID=CHANGE_ME_CHECKDECK_DOMAIN
DB_HOST=127.0.0.1
DB_NAME=dlrg_schwimmen
DB_USER=cd_app
DB_PASS=<Passwort cd_app>
LC_DB_USER=cd_bridge
LC_DB_PASS=<Passwort cd_bridge>
```

> **Hinweis:** `APP_ENV=development`/`APP_DEBUG=1` in der Vorlage sind nur Entwicklungswerte.
> In Produktion sind Stacktraces und `display_errors` fail-closed abgeschaltet.

### LaneCounter (`/var/www/lanecounter/config.json`)

```bash
sudo nano /var/www/lanecounter/config.json
sudo chown www-data:www-data /var/www/lanecounter/config.json
sudo chmod 0640 /var/www/lanecounter/config.json
```

Relevante Schlüssel (Format der JSON-Datei):

```json
{
  "db_host": "127.0.0.1",
  "db_name": "dlrg_schwimmen",
  "db_user": "lc_app",
  "db_pass": "<Passwort lc_app>"
}
```

> **Wichtig:** Der bestehende Webspace-Benutzer und die zugehörigen Zugangsdaten aus
> `config.json` gelten für die **alte** Umgebung. Auf dem VPS werden die Werte auf
> `127.0.0.1` / `lc_app` umgestellt. `init_db()` im Requestpfad verursacht mit `lc_app`
> (ohne `CREATE`) einen harmlosen Rechte-Fehler im Log – siehe Schnittstellen-Doku, Abschnitt
> „Empfehlungen“. Empfehlung: per Schalter abschalten.

### Rechte nach dem Kopieren korrigieren

```bash
sudo chown -R www-data:www-data /var/www/checkdeck /var/www/lanecounter
sudo find /var/www/checkdeck /var/www/lanecounter -type d -exec chmod 0750 {} \;
sudo find /var/www/checkdeck /var/www/lanecounter -type f -exec chmod 0640 {} \;
sudo chmod 0700 /var/www/checkdeck/live_app/storage/sessions
```

---

## Schritt 9 – Cron einrichten und Funktion prüfen

```bash
sudo cp /root/deploy/vps/cron-checkdeck /etc/cron.d/checkdeck
# Passwörter für Backup/DSGVO in der Datei eintragen (CHANGE_ME_BACKUP, CHANGE_ME_MIGRATOR):
sudo nano /etc/cron.d/checkdeck
# Datei enthält Klartext-Passwörter -> nur für root lesbar halten:
sudo chown root:root /etc/cron.d/checkdeck
sudo chmod 0600 /etc/cron.d/checkdeck
sudo systemctl restart cron
```

Verifikation:

```bash
# Brücke einmal manuell (erwartet "OK: ... Kandidaten ..."):
cd /var/www/checkdeck/live_app && sudo -u www-data php scripts/lc_bridge.php

# Cron-Logs nach dem ersten Lauf beobachten:
sudo tail -n 30 /var/www/checkdeck/live_app/storage/logs/cron-lc_bridge.log

# Backup einmal manuell (erwartet eine Datei in storage/backups):
cd /var/www/checkdeck/live_app
sudo -u www-data DB_USER=cd_backup DB_PASS='<Passwort cd_backup>' php backup.php
ls -l storage/backups/
```

Abnahme-Checks:

- [ ] `https://CHANGE_ME_CHECKDECK_DOMAIN` lädt Check Deck, Login möglich.
- [ ] `https://CHANGE_ME_LANECOUNTER_DOMAIN` lädt LaneCounter.
- [ ] `storage/`, `.env`, `config.json` sind über die Domains **nicht** abrufbar.
- [ ] `cron-lc_bridge.log` zeigt minütliche erfolgreiche Läufe.
- [ ] `storage/backups/` erhält täglich eine neue Sicherung.
- [ ] Kein `.env`/Secret in `git status --ignored` als zu committende Datei.

---

## Schritt 10 – Logrotation einrichten

Damit die Laufzeit-Logs (Brücke, Backup, DSGVO-Bereinigung) das 10-GB-SSD nicht füllen:

```bash
sudo cp /root/deploy/vps/logrotate-checkdeck /etc/logrotate.d/checkdeck
sudo logrotate -d /etc/logrotate.d/checkdeck   # Dry-Run: zeigt nur die geplanten Aktionen
sudo logrotate -f /etc/logrotate.d/checkdeck   # einmal erzwingen und Ergebnis prüfen
ls -l /var/www/checkdeck/live_app/storage/logs/
```

Abnahme-Check:

- [ ] `logrotate -f` rotiert `*.log` ab 10 MB und behält die letzten 4 Stände (komprimiert).
