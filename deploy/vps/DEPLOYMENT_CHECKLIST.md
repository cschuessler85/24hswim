# Deployment-Checkliste – Check Deck + LaneCounter auf dem VPS

Chronologische Copy-Paste-Anleitung für den Strato-Linux-VPS (Debian 12, 1 vCPU, 1 GB RAM,
kein Docker). LEMP: nginx + PHP-FPM + MariaDB auf `127.0.0.1:3306`. Die PHP-Version ist **nicht**
fest verdrahtet: sie wird in „Umgebung & PHP-Version" einmal als `PHPVER` gesetzt und in allen
Schritten sowie in den Vorlagen über den Platzhalter `CHANGE_ME_PHPVER` referenziert.

Zielstruktur:

| Anwendung    | Pfad                          | Öffentlicher Webroot            | Domain                          |
| ------------ | ----------------------------- | ------------------------------- | ------------------------------- |
| Check Deck   | `/var/www/checkdeck/`         | `/var/www/checkdeck/live_web`   | `CHANGE_ME_CHECKDECK_DOMAIN`    |
| LaneCounter  | `/var/www/lanecounter/`       | `/var/www/lanecounter/php`      | `CHANGE_ME_LANECOUNTER_DOMAIN`  |

Beide Anwendungen teilen sich **eine** Datenbank (`dlrg_schwimmen`) und **einen** PHP-FPM-Socket.

> **Sicherheit:** In allen hier beschriebenen Schritten werden ausschließlich Platzhalter
> (`CHANGE_ME_*`) verwendet – auch für die Domains (`CHANGE_ME_CHECKDECK_DOMAIN` und
> `CHANGE_ME_LANECOUNTER_DOMAIN`). Echte Passwörter und Hostnamen trägst du erst auf dem Server ein –
> niemals in Dateien, Tickets oder Git. `deploy/` enthält nur Schema- und Recht-Vorlagen ohne Daten
> und ohne Secrets und wird daher mitversioniert; `.env`, Passwörter und Backups bleiben ignoriert.

Alle Befehle werden als `root` bzw. mit `sudo` ausgeführt, sofern nicht anders angegeben.

---

## Umgebung & PHP-Version

Der Stack kennt **zwei Betriebsarten**. Beide laufen auf Debian 12 mit nginx + MariaDB; nur die
Herkunft von PHP unterscheidet sich. Die Version wird **einmal** gesetzt und überall referenziert –
kein hartkodiertes „8.3" mehr.

```bash
# Ziel-PHP-Version einmalig setzen (an die Umgebung anpassen; 8.4 = aktuelle CloudPanel-Version):
export PHPVER="8.4"
```

| Betriebsart                   | PHP-Herkunft                                    | Verwaltung                            | Konfig-Pfad               |
| ----------------------------- | ----------------------------------------------- | ------------------------------------- | ------------------------- |
| **Managed (CloudPanel)**      | CloudPanel-eigenes PHP-Repo (im Panel gepflegt) | Panel verwaltet nginx-Vhosts + FPM    | Panel-Vorgaben            |
| **Self-managed (LEMP + Sury)** | Sury-Repo (`packages.sury.org/php`)             | wir verwalten Vhosts + FPM selbst     | `/etc/php/${PHPVER}/fpm/` |

Wichtige Konsequenzen:

- **Managed (CloudPanel):** nginx-Serverblöcke, PHP-FPM-Pools und TLS werden über das Panel
  (Site-Konfiguration) verwaltet. Die hier gelieferten `nginx-*.conf` und `php-fpm-tuning.conf`
  sind Vorlagen für den **self-managed** Weg; im Panel-Betrieb legst du Vhost/Pool dort an und
  setzt die PHP-Version im Panel. Fehlende Extensions im Managed-Betrieb nachziehen, z. B.
  `apt-get install -y php${PHPVER}-curl`. Die Anwendungsschritte (Schritte 2–5, 8–10) sind gleich.
- **Self-managed (LEMP + Sury):** Schritte 1, 6 und 7 wie unten; `PHPVER` steuert Version,
  Dienstnamen und Socket-Pfade.
- Der **gemeinsame nginx↔PHP-FPM-Socket** beider Anwendungen folgt dem Muster
  `/run/php/php${PHPVER}-fpm-checkdeck.sock`. `prepare-config.sh` setzt `CHANGE_ME_PHPVER` in den
  Vorlagen automatisch auf den Wert des vierten Arguments (Default `8.4`).

---

## Zwei Wege zu den Konfigurationsdateien

Alle Platzhalter lassen sich auf zwei Arten füllen – beide führen zum identischen Ergebnis.
In den betroffenen Schritten (**3, 6, 7, 8 und 9**) ist jeweils **Weg A** und **Weg B** angegeben.

- **Weg A – Skript (empfohlen, weniger Tippfehler):** `deploy/vps/prepare-config.sh` erzeugt aus den
  versionierten Vorlagen fertige Dateien in einem Zielverzeichnis (Default `/root/checkdeck-config`),
  setzt beide Domains und die PHP-Version (`CHANGE_ME_PHPVER`) ein und ersetzt **jeden** übrigen
  `CHANGE_ME_*`-Platzhalter durch ein frisch generiertes Zufallspasswort. Die Vorlagen im Repo
  bleiben unangetastet.
- **Weg B – Handarbeit:** Du kopierst die Vorlagen selbst und ersetzt jeden Platzhalter von Hand
  (Editor auf dem Server / `nano`). Passwörter z. B. mit `openssl rand -base64 32` erzeugen.

> Beide Wege erzeugen am Ende dieselben Dateien. Weg A ist schneller und schließt Tippfehler aus,
> Weg B braucht keine Skript-Ausführung und ist vollständig transparent.

---

## Schritt 1 – Systempakete, Zeitzone und Benutzer

```bash
# Zeitzone (Cron und Logs laufen in deutscher Zeit).
sudo timedatectl set-timezone Europe/Berlin

# nginx, MariaDB, Hilfsmittel.
sudo apt update
sudo apt install -y nginx mariadb-server unzip curl ca-certificates

# PHP aus dem Sury-Repo – NUR fuer den self-managed Weg (Debian 12 liefert nur 8.2;
# im Managed-Betrieb (CloudPanel) ist PHP bereits vorhanden, Schritt ueberspringen).
sudo apt install -y apt-transport-https lsb-release gnupg2
sudo curl -sSLo /usr/share/keyrings/deb.sury.org-php.gpg https://packages.sury.org/php/apt.gpg
echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" \
  | sudo tee /etc/apt/sources.list.d/sury-php.list
sudo apt update
sudo apt install -y php${PHPVER}-fpm php${PHPVER}-cli php${PHPVER}-mysql php${PHPVER}-mbstring php${PHPVER}-xml php${PHPVER}-curl php${PHPVER}-gd

# Let's Encrypt.
sudo apt install -y certbot python3-certbot-nginx
```

Prüfen:

```bash
php -v                      # erwartet: PHP ${PHPVER}.x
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

# Deploy-Vorlagen ebenfalls auf den Server legen (nur Lesen/Kopieren, keine Secrets):
#   /root/deploy/vps/               -> setup_db_users.sql, nginx-checkdeck.conf,
#                                      nginx-lanecounter.conf, cron-checkdeck,
#                                      prepare-config.sh, mariadb-99-checkdeck.cnf,
#                                      php-fpm-tuning.conf, logrotate-checkdeck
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

### Weg A – Passwörter automatisch erzeugen und einsetzen (empfohlen)

```bash
# Erzeugt aus den Vorlagen fertige Dateien in /root/checkdeck-config:
#   - Domains und PHP-Version (${PHPVER}) werden eingesetzt
#   - jeder uebrige CHANGE_ME_* wird zu einem frischen Zufallspasswort
sudo bash /root/deploy/vps/prepare-config.sh <checkdeck-domain> <lanecounter-domain> /root/checkdeck-config "${PHPVER}"

# Benutzer samt Rechten anlegen (Passwörter sind bereits eingesetzt):
sudo mariadb < /root/checkdeck-config/setup_db_users.sql
```

Erzeugte Dateien in `/root/checkdeck-config/` (Verzeichnis `0700`):

| Datei                      | Inhalt                                                        |
| -------------------------- | ------------------------------------------------------------- |
| `setup_db_users.sql`       | 5 Datenbankbenutzer mit gesetzten Passwörtern                 |
| `nginx-checkdeck.conf`     | Server-Block Check Deck mit echter Domain                      |
| `nginx-lanecounter.conf`   | Server-Block LaneCounter mit echter Domain                     |
| `php-fpm-tuning.conf`      | PHP-FPM-Pool mit eingesetzter PHP-Version (`${PHPVER}`)        |
| `cron-checkdeck`           | Cron mit Backup-/DSGVO-Passwörtern                             |
| `.env`                     | Check-Deck-Konfiguration (cd_app/cd_bridge, Origin, Bug-Report) |
| `lanecounter-config.json`  | LaneCounter-Konfiguration (lc_app)                             |
| `passwords.txt`            | Klartext-Übersicht (`0600`, nur root)                          |

> **Wichtig:** `/root/checkdeck-config/passwords.txt` enthält die Passwörter im Klartext. Nur für
> root lesbar halten und niemals in Git, Tickets oder einen Chat kopieren.

### Weg B – Passwörter von Hand setzen

```bash
# Passwörter sicher erzeugen (je Benutzer ein eigener Wert), z. B.:
openssl rand -base64 32

# Vorlage kopieren, alle CHANGE_ME_* im Editor ersetzen, dann ausführen:
sudo cp /root/deploy/vps/setup_db_users.sql /root/setup_db_users.sql
sudo nano /root/setup_db_users.sql
sudo mariadb < /root/setup_db_users.sql
```

### Kontrolle und Passwort-Zuordnung (für beide Wege)

Erwartete Kontrollausgabe am Ende: `SHOW GRANTS` für `cd_migrator`, `cd_backup`, `cd_app`,
`cd_bridge`, `lc_app` – jeweils beschränkt auf `@'127.0.0.1'`.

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

# Idempotente Migration + Audit-Trigger (Marker: storage/.schema_v7.migrated):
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

## Schritt 6 – PHP-FPM konfigurieren (self-managed)

> **Managed (CloudPanel):** PHP-FPM-Pools werden vom Panel verwaltet – diesen Schritt überspringen und
> den Pool/die PHP-Version im Panel anlegen. Die folgende Vorlage gilt für den self-managed Weg.

**Weg A** – fertige Pool-Datei übernehmen (`CHANGE_ME_PHPVER` bereits auf `PHPVER` gesetzt):

```bash
sudo cp /root/checkdeck-config/php-fpm-tuning.conf /etc/php/${PHPVER}/fpm/pool.d/checkdeck.conf
```

**Weg B** – Vorlage kopieren und `CHANGE_ME_PHPVER` von Hand ersetzen:

```bash
sudo cp /root/deploy/vps/php-fpm-tuning.conf /etc/php/${PHPVER}/fpm/pool.d/checkdeck.conf
sudo nano /etc/php/${PHPVER}/fpm/pool.d/checkdeck.conf   # CHANGE_ME_PHPVER -> ${PHPVER}
```

Übernehmen (für beide Wege):

```bash
sudo php-fpm${PHPVER} -t
sudo systemctl restart php${PHPVER}-fpm
systemctl status php${PHPVER}-fpm --no-pager
ls -l /run/php/php${PHPVER}-fpm-checkdeck.sock     # Socket muss existieren
```

> **Urkunden:** Im Live-Betrieb gilt `memory_limit = 64M`. Erst für die mPDF-Urkundenerzeugung
> (`export.php`) nach der Veranstaltung im Pool auf `256M` anheben und `sudo systemctl reload php${PHPVER}-fpm`.
> Mit `pm.max_children = 3` bleibt auch dann `3 × 256M = 768M` unter dem 1-GB-Limit.

---

## Schritt 7 – nginx-Serverblöcke und TLS

> **Managed (CloudPanel):** Vhosts und TLS werden über das Panel angelegt – die folgenden
> Server-Blöcke sind für den self-managed Weg. Im Panel-Betrieb nur die `fastcgi_pass`-Zeile bzw.
> den Socket auf `/run/php/php${PHPVER}-fpm-checkdeck.sock` beachten, falls du die Vorlage nutzt.

### Weg A – fertige Server-Blöcke übernehmen (Domains bereits eingesetzt)

```bash
sudo cp /root/checkdeck-config/nginx-checkdeck.conf   /etc/nginx/sites-available/checkdeck
sudo cp /root/checkdeck-config/nginx-lanecounter.conf /etc/nginx/sites-available/lanecounter
```

### Weg B – Vorlagen kopieren und Domains von Hand ersetzen

```bash
sudo cp /root/deploy/vps/nginx-checkdeck.conf   /etc/nginx/sites-available/checkdeck
sudo cp /root/deploy/vps/nginx-lanecounter.conf /etc/nginx/sites-available/lanecounter

# In beiden Dateien die Domains ersetzen (server_name UND ssl_certificate-Pfade):
sudo nano /etc/nginx/sites-available/checkdeck     # CHANGE_ME_CHECKDECK_DOMAIN
sudo nano /etc/nginx/sites-available/lanecounter   # CHANGE_ME_LANECOUNTER_DOMAIN
```

### Aktivieren (für beide Wege)

```bash
sudo ln -sf /etc/nginx/sites-available/checkdeck   /etc/nginx/sites-enabled/checkdeck
sudo ln -sf /etc/nginx/sites-available/lanecounter /etc/nginx/sites-enabled/lanecounter

# Standardseite entfernen (falls vorhanden).
sudo rm -f /etc/nginx/sites-enabled/default

sudo nginx -t && sudo systemctl reload nginx
```

TLS-Zertifikate ausstellen (ergänzt die `ssl_certificate`-Pfade):

```bash
sudo certbot --nginx -d <checkdeck-domain> -d <lanecounter-domain>
sudo systemctl reload nginx
```

Prüfen:

```bash
curl -sI https://<checkdeck-domain> | head -n 20   # HTTP/2 200/302, HSTS-Header
curl -sI https://<lanecounter-domain> | head -n 20
```

---

## Schritt 8 – Anwendungs-Konfiguration

### Check Deck (`/var/www/checkdeck/live_app/config/.env`)

**Weg A** – fertige `.env` direkt übernehmen:

```bash
sudo cp /root/checkdeck-config/.env /var/www/checkdeck/live_app/config/.env
```

**Weg B** – Vorlage kopieren und Werte von Hand eintragen:

```bash
sudo cp /var/www/checkdeck/live_app/config/.env.example /var/www/checkdeck/live_app/config/.env
sudo nano /var/www/checkdeck/live_app/config/.env
```

In der `.env` **zwingend** setzen (Weg B; bei Weg A bereits enthalten):

```
APP_ENV=production
APP_DEBUG=0
APP_ORIGIN=https://<checkdeck-domain>
WEBAUTHN_RP_ID=<checkdeck-domain>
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

**Weg A** – fertige Datei übernehmen:

```bash
sudo cp /root/checkdeck-config/lanecounter-config.json /var/www/lanecounter/config.json
```

**Weg B** – Datei anlegen und Werte eintragen:

```bash
sudo nano /var/www/lanecounter/config.json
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

### Erst-Admin anlegen (Pflicht)

Ohne Nutzer ist der Login gesperrt. Das Passwort wird interaktiv abgefragt, nie als Argument:

```bash
cd /var/www/checkdeck/live_app
sudo -u www-data php scripts/create_admin.php <benutzername> admin
```

---

## Schritt 9 – Cron einrichten und Funktion prüfen

**Weg A** – fertige Cron-Datei übernehmen (Passwörter bereits gesetzt):

```bash
sudo cp /root/checkdeck-config/cron-checkdeck /etc/cron.d/checkdeck
```

**Weg B** – Vorlage kopieren und Passwörter von Hand eintragen:

```bash
sudo cp /root/deploy/vps/cron-checkdeck /etc/cron.d/checkdeck
# Passwörter für Backup/DSGVO in der Datei eintragen (CHANGE_ME_BACKUP, CHANGE_ME_MIGRATOR):
sudo nano /etc/cron.d/checkdeck
```

Rechte setzen (für beide Wege – die Datei enthält Klartext-Passwörter):

```bash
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

- [ ] `https://<checkdeck-domain>` lädt Check Deck, Login möglich (nach Schritt 8 – Erst-Admin).
- [ ] `https://<lanecounter-domain>` lädt LaneCounter.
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
