#!/usr/bin/env bash
# Install or update WP Dev on this server. Run with sudo. It is safe to run again.

set -euo pipefail

APP_DIR=/srv/wpdev
CONF_DIR=/etc/wpdev
LOG_DIR=/var/log/wpdev
BACKUP_DIR=/var/backups/wpdev
SOURCE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if [[ ${EUID} -ne 0 ]]; then
    echo "Run this script with sudo." >&2
    exit 1
fi

say() { printf '\n== %s\n' "$1"; }

say "PHP extensions"
if ! php -m | grep -qi '^zip$'; then
    echo "Installing the PHP zip extension (wp-cli needs it to unpack WordPress)."
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq php-zip \
        || DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "php$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')-zip" \
        || echo "Could not install php-zip. Install it by hand." >&2
    phpenmod zip >/dev/null 2>&1 || true
    systemctl reload apache2 >/dev/null 2>&1 || true
fi

say "Directories"
install -d -m 0755 "$APP_DIR" "$CONF_DIR"
install -d -m 0755 "$LOG_DIR" "$LOG_DIR/jobs" "$BACKUP_DIR"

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
chmod 0755 "$APP_DIR/bin/wpdev" "$APP_DIR/bin/wpdev-apply"

if [[ ! -f "$CONF_DIR/db.pass" ]]; then
    say "Database password"
    openssl rand -hex 24 > "$CONF_DIR/db.pass"
    chmod 0640 "$CONF_DIR/db.pass"
fi

DB_PASS="$(cat "$CONF_DIR/db.pass")"

if [[ ! -f "$CONF_DIR/config.php" ]]; then
    say "Config file"
    sed "s|__DB_PASS__|${DB_PASS}|" "$APP_DIR/config/config.example.php" > "$CONF_DIR/config.php"
    chmod 0640 "$CONF_DIR/config.php"
fi

say "Config permissions"
# www-data must read the config to reach the state database. It holds no root password.
chown root:www-data "$CONF_DIR/config.php"
chmod 0640 "$CONF_DIR/config.php"

say "State database"
mysql <<SQL
CREATE DATABASE IF NOT EXISTS wpdev CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'wpdev'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER 'wpdev'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON wpdev.* TO 'wpdev'@'localhost';
FLUSH PRIVILEGES;
SQL

say "Schema"
WPD_DEV_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/wpdev" db:migrate

say "Admin login"
if [[ -z "$(WPD_DEV_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/wpdev" user:list)" ]]; then
    WPD_DEV_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/wpdev" user:create admin
else
    echo "An admin user exists. Set a new password: sudo /srv/wpdev/bin/wpdev user:passwd admin"
fi

say "Helper and sudoers"
cat > /usr/sbin/wpdev-apply <<'WRAPPER'
#!/bin/sh
exec /usr/bin/php /srv/wpdev/bin/wpdev-apply "$@"
WRAPPER
chmod 0755 /usr/sbin/wpdev-apply
install -m 0440 "$APP_DIR/etc/sudoers.d/wpdev" /etc/sudoers.d/wpdev
visudo -cf /etc/sudoers.d/wpdev >/dev/null

say "Worker service"
install -m 0644 "$APP_DIR/systemd/wpdev-worker.service" /etc/systemd/system/wpdev-worker.service
systemctl daemon-reload
systemctl enable --now wpdev-worker
systemctl restart wpdev-worker

say "Apache"
# The vhost uses Header, which needs mod_headers.
if [[ ! -L /etc/apache2/mods-enabled/headers.load ]]; then
    a2enmod headers >/dev/null
fi
install -m 0644 "$APP_DIR/etc/apache/wpdev.test.conf" /etc/apache2/sites-available/wpdev.test.conf
a2ensite wpdev.test >/dev/null
if ! apache2ctl configtest; then
    a2dissite wpdev.test >/dev/null || true
    echo "Apache config test failed. The wpdev.test site is now disabled." >&2
    exit 1
fi
systemctl reload apache2

say "Hosts entry"
if ! grep -q 'wpdev\.test' /etc/hosts; then
    echo '127.0.0.1 wpdev.test # wpdev' >> /etc/hosts
fi

say "Backup retention"
# Remove old backups once a day. The backup job also prunes, so this only catches idle days.
cat > /etc/cron.d/wpdev-backup-prune <<'CRON'
# WP Dev: remove backups older than the retention days.
17 3 * * * root WPD_DEV_CONFIG=/etc/wpdev/config.php /usr/bin/php /srv/wpdev/bin/wpdev backup:prune >/dev/null 2>&1
CRON
chmod 0644 /etc/cron.d/wpdev-backup-prune

say "Doctor"
WPD_DEV_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/wpdev" doctor || true

cat <<'DONE'

Install finished.
  Control plane: http://wpdev.test
  Logs:          /var/log/wpdev/
  Worker log:    /var/log/wpdev/worker.log

If doctor shows failures, fix them and run: sudo /srv/wpdev/bin/wpdev doctor
DONE
