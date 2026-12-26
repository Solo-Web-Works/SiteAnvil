#!/usr/bin/env bash
# Install or update SiteAnvil on this server. Run with sudo. It is safe to run again.

set -euo pipefail

APP_DIR=/srv/siteanvil
CONF_DIR=/etc/siteanvil
LOG_DIR=/var/log/siteanvil
BACKUP_DIR=/var/backups/siteanvil
SOURCE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# Names from the earlier WP Dev install. An old server is migrated below.
OLD_APP_DIR=/srv/wpdev
OLD_CONF_DIR=/etc/wpdev
OLD_LOG_DIR=/var/log/wpdev
OLD_BACKUP_DIR=/var/backups/wpdev

if [[ ${EUID} -ne 0 ]]; then
    echo "Run this script with sudo." >&2
    exit 1
fi

say() { printf '\n== %s\n' "$1"; }

HAS_OLD=0
if [[ -d "$OLD_APP_DIR" || -d "$OLD_CONF_DIR" || -f /etc/systemd/system/wpdev-worker.service \
    || -f /etc/apache2/sites-available/wpdev.test.conf || -f /usr/sbin/wpdev-apply ]]; then
    HAS_OLD=1
fi

NEW_STATE_DB=0
mysql -N -B -e "SHOW DATABASES LIKE 'siteanvil'" | grep -q siteanvil || NEW_STATE_DB=1
OLD_STATE_DB=0
if [[ "$HAS_OLD" -eq 1 ]] && mysql -N -B -e "SHOW DATABASES LIKE 'wpdev'" | grep -q wpdev; then
    OLD_STATE_DB=1
fi
NEW_BACKUPS=0
[[ -d "$BACKUP_DIR" ]] || NEW_BACKUPS=1
NEW_LOGS=0
[[ -d "$LOG_DIR" ]] || NEW_LOGS=1

say "PHP extensions"
if ! php -m | grep -qi '^zip$'; then
    echo "Installing the PHP zip extension (wp-cli needs it to unpack WordPress)."
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq php-zip \
        || DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "php$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')-zip" \
        || echo "Could not install php-zip. Install it by hand." >&2
    phpenmod zip >/dev/null 2>&1 || true
    systemctl reload apache2 >/dev/null 2>&1 || true
fi

PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"

say "PHP-FPM"
# Each site gets its own PHP-FPM pool. The pool uses the PHP version of the site.
if [[ ! -x "/usr/sbin/php-fpm${PHP_VER}" ]]; then
    echo "Installing php${PHP_VER}-fpm (one worker pool per site)."
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "php${PHP_VER}-fpm" \
        || echo "Could not install php${PHP_VER}-fpm. Install it by hand: sudo apt install php${PHP_VER}-fpm" >&2
fi
systemctl enable --now "php${PHP_VER}-fpm" >/dev/null 2>&1 || true

if [[ "$HAS_OLD" -eq 1 ]]; then
    say "Old install cleanup"
    # Stop the old worker first, so it cannot write while the database is copied.
    systemctl disable --now wpdev-worker >/dev/null 2>&1 || true
    rm -f /etc/systemd/system/wpdev-worker.service
    systemctl daemon-reload >/dev/null 2>&1 || true
    rm -f /usr/sbin/wpdev-apply /etc/sudoers.d/wpdev /etc/cron.d/wpdev-backup-prune

    if [[ -f /etc/apache2/sites-available/wpdev.test.conf ]]; then
        a2dissite wpdev.test >/dev/null 2>&1 || true
        rm -f /etc/apache2/sites-available/wpdev.test.conf
    fi

    # Move the hosts markers, and drop the old control-plane line.
    if [[ -f /etc/hosts ]]; then
        sed -i '/wpdev\.test/d' /etc/hosts
        sed -i 's/# wpdev:/# siteanvil:/g' /etc/hosts
    fi

    # Rename the small metadata file in each managed site.
    if [[ -d /var/www/html ]]; then
        while IFS= read -r -d '' old_meta; do
            site_dir="${old_meta%/.wpdev.json}"
            if [[ ! -f "$site_dir/.siteanvil.json" ]]; then
                if sed 's/"managed_by": "wpdev"/"managed_by": "siteanvil"/' "$old_meta" > "$site_dir/.siteanvil.json"; then
                    chown www-data:www-data "$site_dir/.siteanvil.json" 2>/dev/null || true
                    chmod 0664 "$site_dir/.siteanvil.json" 2>/dev/null || true
                    rm -f "$old_meta"
                else
                    rm -f "$site_dir/.siteanvil.json"
                fi
            fi
        done < <(find /var/www/html -mindepth 2 -maxdepth 2 -name '.wpdev.json' -print0 2>/dev/null)
    fi
fi

say "Directories"
install -d -m 0755 "$APP_DIR" "$CONF_DIR"
install -d -m 0700 "$CONF_DIR/ssl"
install -d -m 0755 "$LOG_DIR" "$LOG_DIR/jobs" "$BACKUP_DIR" "$BACKUP_DIR/state"

if [[ "$HAS_OLD" -eq 1 ]]; then
    if [[ "$NEW_LOGS" -eq 1 && -d "$OLD_LOG_DIR" ]]; then
        cp -a "$OLD_LOG_DIR/." "$LOG_DIR/"
    fi
    if [[ "$NEW_BACKUPS" -eq 1 && -d "$OLD_BACKUP_DIR" ]]; then
        cp -a "$OLD_BACKUP_DIR/." "$BACKUP_DIR/"
    fi
fi

say "Code copy"
if command -v rsync >/dev/null 2>&1; then
    rsync -a --delete --exclude '.git' --exclude 'config/config.php' "$SOURCE_DIR/" "$APP_DIR/"
else
    cp -a "$SOURCE_DIR/." "$APP_DIR/"
    rm -f "$APP_DIR/config/config.php"
fi
chown -R root:root "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0755 {} +
find "$APP_DIR" -type f -exec chmod 0644 {} +
chmod 0755 "$APP_DIR/bin/siteanvil" "$APP_DIR/bin/siteanvil-apply"

say "AdminerEvo"
# Database editor for the database plugin. One PHP file, downloaded from the AdminerEvo release.
ADMINER_DIR="$APP_DIR/vendor/adminerevo"
ADMINER_FILE="$ADMINER_DIR/adminer-4.8.4.php"
ADMINER_URL="https://github.com/adminerevo/adminerevo/releases/download/v4.8.4/adminer-4.8.4.php"
ADMINER_SHA256="e9a9bc2cc2ac46d6d92f008de9379d2b21a3764a5f8956ed68456e190814b149"
if [[ -f "$ADMINER_FILE" ]]; then
    echo "AdminerEvo is in place: $ADMINER_FILE"
else
    install -d -m 0755 "$ADMINER_DIR"
    rm -f "$ADMINER_FILE.tmp"
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL --max-time 60 "$ADMINER_URL" -o "$ADMINER_FILE.tmp" || true
    elif command -v wget >/dev/null 2>&1; then
        wget -q -T 60 -O "$ADMINER_FILE.tmp" "$ADMINER_URL" || true
    else
        echo "curl or wget is needed to download AdminerEvo." >&2
    fi
    if [[ -f "$ADMINER_FILE.tmp" ]]; then
        if echo "$ADMINER_SHA256  $ADMINER_FILE.tmp" | sha256sum -c - >/dev/null 2>&1; then
            mv "$ADMINER_FILE.tmp" "$ADMINER_FILE"
            echo "Downloaded AdminerEvo 4.8.4 to $ADMINER_FILE"
        else
            rm -f "$ADMINER_FILE.tmp"
            echo "AdminerEvo download failed the checksum check. The database page will show a warning." >&2
        fi
    else
        echo "Could not download AdminerEvo. The database page will show a warning. Get it from $ADMINER_URL" >&2
    fi
fi
chown root:root "$ADMINER_DIR" "$ADMINER_FILE" 2>/dev/null || true
chmod 0755 "$ADMINER_DIR" 2>/dev/null || true
chmod 0644 "$ADMINER_FILE" 2>/dev/null || true

if [[ ! -f "$CONF_DIR/db.pass" ]]; then
    say "Database password"
    if [[ "$HAS_OLD" -eq 1 && -f "$OLD_CONF_DIR/db.pass" ]]; then
        install -m 0640 "$OLD_CONF_DIR/db.pass" "$CONF_DIR/db.pass"
    else
        openssl rand -hex 24 > "$CONF_DIR/db.pass"
        chmod 0640 "$CONF_DIR/db.pass"
    fi
fi

DB_PASS="$(cat "$CONF_DIR/db.pass")"

if [[ ! -f "$CONF_DIR/config.php" ]]; then
    say "Config file"
    if [[ "$HAS_OLD" -eq 1 && -f "$OLD_CONF_DIR/config.php" ]]; then
        sed \
            -e 's|/srv/wpdev|/srv/siteanvil|g' \
            -e 's|/etc/wpdev|/etc/siteanvil|g' \
            -e 's|/var/log/wpdev|/var/log/siteanvil|g' \
            -e 's|/var/backups/wpdev|/var/backups/siteanvil|g' \
            -e 's|http://wpdev\.test|http://siteanvil.test|g' \
            -e "s|'name' => 'wpdev'|'name' => 'siteanvil'|g" \
            -e "s|'user' => 'wpdev'|'user' => 'siteanvil'|g" \
            "$OLD_CONF_DIR/config.php" > "$CONF_DIR/config.php"
    else
        sed "s|__DB_PASS__|${DB_PASS}|" "$APP_DIR/config/config.example.php" > "$CONF_DIR/config.php"
    fi
    chmod 0640 "$CONF_DIR/config.php"
fi

say "Config permissions"
# www-data must read the config to reach the state database. It holds no root password.
chown root:www-data "$CONF_DIR/config.php"
chmod 0640 "$CONF_DIR/config.php"

say "State database"
mysql <<SQL
CREATE DATABASE IF NOT EXISTS siteanvil CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'siteanvil'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER 'siteanvil'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON siteanvil.* TO 'siteanvil'@'localhost';
FLUSH PRIVILEGES;
SQL

if [[ "$NEW_STATE_DB" -eq 1 && "$OLD_STATE_DB" -eq 1 ]]; then
    say "Copy state database"
    DUMP_BIN=mariadb-dump
    if ! command -v mariadb-dump >/dev/null 2>&1; then
        DUMP_BIN=mysqldump
    fi
    "$DUMP_BIN" --single-transaction --skip-lock-tables wpdev | mysql siteanvil
    echo "Copied state from wpdev to siteanvil. The old database and /srv/wpdev are left in place as a backup."
fi

say "Schema"
SITEANVIL_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/siteanvil" db:migrate

if [[ "$HAS_OLD" -eq 1 ]]; then
    # Rows that name old absolute paths must point at the copied files.
    mysql siteanvil <<'SQL'
UPDATE backups SET
    path = REPLACE(path, '/var/backups/wpdev/', '/var/backups/siteanvil/'),
    files_path = REPLACE(files_path, '/var/backups/wpdev/', '/var/backups/siteanvil/'),
    db_path = REPLACE(db_path, '/var/backups/wpdev/', '/var/backups/siteanvil/')
WHERE path LIKE '/var/backups/wpdev/%'
   OR files_path LIKE '/var/backups/wpdev/%'
   OR db_path LIKE '/var/backups/wpdev/%';
UPDATE jobs SET log_path = REPLACE(log_path, '/var/log/wpdev/', '/var/log/siteanvil/')
WHERE log_path LIKE '/var/log/wpdev/%';
SQL
fi

say "Admin login"
if [[ -z "$(SITEANVIL_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/siteanvil" user:list)" ]]; then
    SITEANVIL_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/siteanvil" user:create admin
else
    echo "An admin user exists. Set a new password: sudo /srv/siteanvil/bin/siteanvil user:passwd admin"
fi

say "Helper and sudoers"
cat > /usr/sbin/siteanvil-apply <<'WRAPPER'
#!/bin/sh
exec /usr/bin/php /srv/siteanvil/bin/siteanvil-apply "$@"
WRAPPER
chmod 0755 /usr/sbin/siteanvil-apply
install -m 0440 "$APP_DIR/etc/sudoers.d/siteanvil" /etc/sudoers.d/siteanvil
visudo -cf /etc/sudoers.d/siteanvil >/dev/null

say "Worker service"
install -m 0644 "$APP_DIR/systemd/siteanvil-worker.service" /etc/systemd/system/siteanvil-worker.service
systemctl daemon-reload
systemctl enable --now siteanvil-worker
systemctl restart siteanvil-worker

say "Apache"
# The siteanvil vhost uses Header (mod_headers). Site vhosts send PHP to PHP-FPM via proxy_fcgi.
# The SSL plugin needs mod_ssl for the port 443 vhost.
for mod in headers proxy proxy_fcgi ssl; do
    if [[ ! -L "/etc/apache2/mods-enabled/${mod}.load" ]]; then
        a2enmod "$mod" >/dev/null
    fi
done
install -m 0644 "$APP_DIR/etc/apache/siteanvil.test.conf" /etc/apache2/sites-available/siteanvil.test.conf
a2ensite siteanvil.test >/dev/null
if ! apache2ctl configtest; then
    a2dissite siteanvil.test >/dev/null || true
    echo "Apache config test failed. The siteanvil.test site is now disabled." >&2
    exit 1
fi
# A restart is needed after a2enmod, so the proxy modules are in use.
systemctl restart apache2

say "Hosts entry"
if ! grep -q 'siteanvil\.test' /etc/hosts; then
    echo '127.0.0.1 siteanvil.test # siteanvil' >> /etc/hosts
fi

say "Site PHP-FPM pools"
# Write the pool and the vhost of every site again. This moves old sites from mod_php to their pool.
SITEANVIL_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/siteanvil" site:vhost --all || true

say "Backup retention"
# Remove old backups once a day. The backup job also prunes, so this only catches idle days.
cat > /etc/cron.d/siteanvil-backup-prune <<'CRON'
# SiteAnvil: save the control plane database, then remove backups older than the retention days.
47 3 * * * root SITEANVIL_CONFIG=/etc/siteanvil/config.php /usr/bin/php /srv/siteanvil/bin/siteanvil state:backup >/dev/null 2>&1
17 3 * * * root SITEANVIL_CONFIG=/etc/siteanvil/config.php /usr/bin/php /srv/siteanvil/bin/siteanvil backup:prune >/dev/null 2>&1
CRON
chmod 0644 /etc/cron.d/siteanvil-backup-prune

say "Doctor"
SITEANVIL_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/siteanvil" doctor || true

cat <<'DONE'

Install finished.
  Control plane: http://siteanvil.test
  Logs:          /var/log/siteanvil/
  Worker log:    /var/log/siteanvil/worker.log

If doctor shows failures, fix them and run: sudo /srv/siteanvil/bin/siteanvil doctor
DONE
