#!/usr/bin/env bash
# Install or update SiteAnvil on this server. Run with sudo. It is safe to run again.

set -euo pipefail
umask 077

APP_DIR=/srv/siteanvil
CONF_DIR=/etc/siteanvil
LOG_DIR=/var/log/siteanvil
BACKUP_DIR=/var/backups/siteanvil
SOURCE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# Pinned releases come from one place, src/Support/Release.php.
RELEASE_WP_VERSION="$(php -r 'require $argv[1] . "/src/Support/Release.php"; echo SiteAnvil\Support\Release::WP_CLI_VERSION;' "$SOURCE_DIR")"
RELEASE_WP_SHA256="$(php -r 'require $argv[1] . "/src/Support/Release.php"; echo SiteAnvil\Support\Release::WP_CLI_SHA256;' "$SOURCE_DIR")"
RELEASE_WP_URL="$(php -r 'require $argv[1] . "/src/Support/Release.php"; echo SiteAnvil\Support\Release::WP_CLI_URL;' "$SOURCE_DIR")"
RELEASE_ADMINER_VERSION="$(php -r 'require $argv[1] . "/src/Support/Release.php"; echo SiteAnvil\Support\Release::ADMINER_VERSION;' "$SOURCE_DIR")"
RELEASE_ADMINER_SHA256="$(php -r 'require $argv[1] . "/src/Support/Release.php"; echo SiteAnvil\Support\Release::ADMINER_SHA256;' "$SOURCE_DIR")"
RELEASE_ADMINER_URL="$(php -r 'require $argv[1] . "/src/Support/Release.php"; echo SiteAnvil\Support\Release::ADMINER_URL;' "$SOURCE_DIR")"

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
install -d -m 0750 "$APP_DIR" "$CONF_DIR"
# www-data must enter the config folder to read config.php.
chown root:www-data "$CONF_DIR"
chmod 0750 "$CONF_DIR"
install -d -m 0700 -o root -g root "$CONF_DIR/ssl"
install -d -m 0750 "$LOG_DIR" "$LOG_DIR/jobs"
install -d -m 0700 "$BACKUP_DIR" "$BACKUP_DIR/state"
install -d -m 0750 -o root -g www-data /var/lib/siteanvil
install -d -m 0770 -o root -g www-data /var/lib/siteanvil/sessions
chown root:www-data "$LOG_DIR" "$LOG_DIR/jobs"
chown root:root "$BACKUP_DIR" "$BACKUP_DIR/state"
chmod 0750 "$LOG_DIR" "$LOG_DIR/jobs"
# Older job logs may be root:root; the web app shows them in the job page.
find "$LOG_DIR/jobs" -mindepth 1 -maxdepth 1 -type f -name '*.log' -exec chown root:www-data {} + -exec chmod 0640 {} +
# The audit trail is a JSON-lines file outside the state database. The web app
# and the root worker append to it; it is never truncated on a rerun.
touch "$LOG_DIR/audit.log"
chown root:www-data "$LOG_DIR/audit.log"
chmod 0660 "$LOG_DIR/audit.log"
chmod 0700 "$BACKUP_DIR" "$BACKUP_DIR/state"

if [[ "$HAS_OLD" -eq 1 ]]; then
    if [[ "$NEW_LOGS" -eq 1 && -d "$OLD_LOG_DIR" ]]; then
        cp -a "$OLD_LOG_DIR/." "$LOG_DIR/"
    fi
    if [[ "$NEW_BACKUPS" -eq 1 && -d "$OLD_BACKUP_DIR" ]]; then
        cp -a "$OLD_BACKUP_DIR/." "$BACKUP_DIR/"
    fi
fi

# Service logs are opened by systemd. Create them root-only so the first write
# does not leave a world-readable file, and fix an older file's mode on rerun.
for service_log in worker.log mdns.log; do
    if [[ ! -f "$LOG_DIR/$service_log" ]]; then
        touch "$LOG_DIR/$service_log"
    fi
    chown root:root "$LOG_DIR/$service_log"
    chmod 0600 "$LOG_DIR/$service_log"
done

say "Code copy"
# Copy only runtime files. Never copy .git, .tmp, notes, tests, logs, config/config.php
# or an unverified vendor tree. Remove stale files left by older installs.
install -d -m 0750 "$APP_DIR/config" "$APP_DIR/vendor"
rm -f "$APP_DIR/config/config.php"
for item in bin src views public plugins sql etc systemd install licenses; do
    if [[ -e "$SOURCE_DIR/$item" ]]; then
        rm -rf -- "${APP_DIR:?}/$item"
        cp -a -- "$SOURCE_DIR/$item" "$APP_DIR/$item"
    fi
done
for item in README.md CHANGELOG.md THIRD_PARTY_NOTICES.md SBOM.spdx.json; do
    if [[ -f "$SOURCE_DIR/$item" ]]; then
        install -m 0640 "$SOURCE_DIR/$item" "$APP_DIR/$item"
    else
        rm -f "$APP_DIR/$item"
    fi
done
install -m 0640 "$SOURCE_DIR/config/config.example.php" "$APP_DIR/config/config.example.php"
# Keep only the verified Adminer folder under vendor. Adminer itself is checked below.
find "$APP_DIR/vendor" -mindepth 1 -maxdepth 1 ! -name adminer -exec rm -rf -- {} +
shopt -s dotglob nullglob
for existing in "$APP_DIR"/*; do
    name="${existing##*/}"
    case "$name" in
        bin|src|views|public|plugins|sql|etc|systemd|install|licenses|config|vendor|README.md|CHANGELOG.md|THIRD_PARTY_NOTICES.md|SBOM.spdx.json|RELEASE) ;;
        *) rm -rf -- "$existing" ;;
    esac
done
shopt -u dotglob nullglob
chown -R root:www-data "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0750 {} +
find "$APP_DIR" -type f -exec chmod 0640 {} +
chmod 0750 "$APP_DIR/bin/siteanvil"

# Record the installed version and source commit. A dev checkout can be dirty;
# release builds from a clean tag show dirty=no. A release tarball has no .git,
# so its RELEASE file supplies the commit, tag and dirty flag.
RELEASE_VERSION="$(php -r 'require $argv[1] . "/src/Config.php"; echo SiteAnvil\Config::VERSION;' "$SOURCE_DIR")"
RELEASE_COMMIT="unknown"
RELEASE_TAG="none"
RELEASE_DIRTY="unknown"
if command -v git >/dev/null 2>&1 && git -C "$SOURCE_DIR" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    RELEASE_COMMIT="$(git -C "$SOURCE_DIR" rev-parse HEAD 2>/dev/null || echo unknown)"
    RELEASE_TAG="$(git -C "$SOURCE_DIR" describe --tags --exact-match HEAD 2>/dev/null || echo none)"
    if [[ -z "$(git -C "$SOURCE_DIR" status --porcelain 2>/dev/null)" ]]; then
        RELEASE_DIRTY="no"
    else
        RELEASE_DIRTY="yes"
    fi
elif [[ -f "$SOURCE_DIR/RELEASE" ]]; then
    RELEASE_COMMIT="$(sed -n 's/^commit=//p' "$SOURCE_DIR/RELEASE" | head -n 1)"
    RELEASE_TAG="$(sed -n 's/^tag=//p' "$SOURCE_DIR/RELEASE" | head -n 1)"
    RELEASE_DIRTY="$(sed -n 's/^dirty=//p' "$SOURCE_DIR/RELEASE" | head -n 1)"
    [[ -n "$RELEASE_COMMIT" ]] || RELEASE_COMMIT="unknown"
    [[ -n "$RELEASE_TAG" ]] || RELEASE_TAG="none"
    [[ -n "$RELEASE_DIRTY" ]] || RELEASE_DIRTY="unknown"
fi
printf 'version=%s\ncommit=%s\ntag=%s\ndirty=%s\ninstalled_at=%s\n' \
    "$RELEASE_VERSION" "$RELEASE_COMMIT" "$RELEASE_TAG" "$RELEASE_DIRTY" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
    > "$APP_DIR/RELEASE"
chown root:www-data "$APP_DIR/RELEASE"
chmod 0640 "$APP_DIR/RELEASE"

say "WP-CLI"
# WP-CLI runs site code with the site user privileges. Install the pinned release
# and verify its checksum on every install. Do not keep an unverified binary.
WP_CLI_BIN=/usr/local/bin/wp
if [[ -f "$WP_CLI_BIN" ]] && echo "$RELEASE_WP_SHA256  $WP_CLI_BIN" | sha256sum -c - >/dev/null 2>&1; then
    echo "WP-CLI ${RELEASE_WP_VERSION} is already installed and matches the pinned checksum."
else
    install -d -m 0755 /usr/local/bin
    TMP_WP=/usr/local/bin/.wp-cli.tmp
    rm -f "$TMP_WP"
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL --proto '=https' --tlsv1.2 --max-time 120 "$RELEASE_WP_URL" -o "$TMP_WP" || true
    elif command -v wget >/dev/null 2>&1; then
        wget -q --https-only -T 120 -O "$TMP_WP" "$RELEASE_WP_URL" || true
    else
        echo "curl or wget is needed to download WP-CLI." >&2
    fi
    if [[ -f "$TMP_WP" ]] && echo "$RELEASE_WP_SHA256  $TMP_WP" | sha256sum -c - >/dev/null 2>&1; then
        install -m 0755 "$TMP_WP" "$WP_CLI_BIN"
        rm -f "$TMP_WP"
        echo "Installed WP-CLI ${RELEASE_WP_VERSION} to $WP_CLI_BIN"
    else
        rm -f "$TMP_WP"
        echo "Could not install the pinned WP-CLI ${RELEASE_WP_VERSION} from $RELEASE_WP_URL." >&2
        echo "Expected SHA-256: $RELEASE_WP_SHA256" >&2
        exit 1
    fi
fi
chown root:root "$WP_CLI_BIN"
chmod 0755 "$WP_CLI_BIN"

say "Adminer"
# Database editor for the database plugin. One PHP file from the maintained Adminer
# release. The old AdminerEvo fork is removed when it is present.
ADMINER_DIR="$APP_DIR/vendor/adminer"
ADMINER_FILE="$ADMINER_DIR/adminer-${RELEASE_ADMINER_VERSION}.php"
rm -rf "$APP_DIR/vendor/adminerevo"
rm -f "$ADMINER_FILE.tmp"

# A file that is already there must also match the pinned hash.
if [[ -f "$ADMINER_FILE" ]] && ! echo "$RELEASE_ADMINER_SHA256  $ADMINER_FILE" | sha256sum -c - >/dev/null 2>&1; then
    rm -f "$ADMINER_FILE"
    echo "Removed an Adminer file that failed the checksum check." >&2
fi

install -d -m 0750 "$ADMINER_DIR"
# Keep only the pinned file. Remove other Adminer versions left by older installs.
find "$ADMINER_DIR" -maxdepth 1 -type f -name 'adminer-*.php' ! -name "$(basename "$ADMINER_FILE")" -delete 2>/dev/null || true

if [[ ! -f "$ADMINER_FILE" ]]; then
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL --proto '=https' --tlsv1.2 --max-time 60 "$RELEASE_ADMINER_URL" -o "$ADMINER_FILE.tmp" || true
    elif command -v wget >/dev/null 2>&1; then
        wget -q --https-only -T 60 -O "$ADMINER_FILE.tmp" "$RELEASE_ADMINER_URL" || true
    else
        echo "curl or wget is needed to download Adminer." >&2
    fi
    if [[ -f "$ADMINER_FILE.tmp" ]]; then
        if echo "$RELEASE_ADMINER_SHA256  $ADMINER_FILE.tmp" | sha256sum -c - >/dev/null 2>&1; then
            mv "$ADMINER_FILE.tmp" "$ADMINER_FILE"
            echo "Downloaded Adminer ${RELEASE_ADMINER_VERSION} to $ADMINER_FILE"
        else
            rm -f "$ADMINER_FILE.tmp"
            echo "Adminer download failed the checksum check. The database page will show a warning." >&2
        fi
    else
        echo "Could not download Adminer. The database page will show a warning. Get it from $RELEASE_ADMINER_URL" >&2
    fi
fi

if [[ -f "$ADMINER_FILE" ]]; then
    chown root:www-data "$APP_DIR/vendor" "$ADMINER_DIR" "$ADMINER_FILE" 2>/dev/null || true
    chmod 0750 "$ADMINER_DIR" 2>/dev/null || true
    chmod 0640 "$ADMINER_FILE" 2>/dev/null || true
fi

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

# The password goes into SQL and into the config template. Allow only safe characters.
if [[ ! "$DB_PASS" =~ ^[A-Za-z0-9._-]{1,128}$ ]]; then
    echo "The state database password in $CONF_DIR/db.pass has unsupported characters. Use letters, digits, dot, dash or underscore." >&2
    exit 1
fi

APP_SECRET="$(openssl rand -hex 32)"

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
        sed -e "s|__DB_PASS__|${DB_PASS}|" -e "s|__APP_SECRET__|${APP_SECRET}|" "$APP_DIR/config/config.example.php" > "$CONF_DIR/config.php"
    fi
    chmod 0640 "$CONF_DIR/config.php"
fi

# Existing configs used the old http URL or the .test dashboard name. The control plane
# now redirects to HTTPS and has the mDNS name siteanvil.local.
sed -i \
    -e "s|'http://siteanvil.test'|'https://siteanvil.local'|g" \
    -e "s|'https://siteanvil.test'|'https://siteanvil.local'|g" \
    "$CONF_DIR/config.php"

say "Config permissions"
# www-data must read the config to reach the state database. It holds no root password.
chown root:www-data "$CONF_DIR/config.php"
chmod 0640 "$CONF_DIR/config.php"

say "State database"
mysql <<SQL
CREATE DATABASE IF NOT EXISTS siteanvil CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'siteanvil'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER 'siteanvil'@'localhost' IDENTIFIED BY '${DB_PASS}';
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

say "State database permissions"
# The web login may read state, insert jobs and bulk rows, toggle plugins, update
# the last-login time and rate-limit rows. It cannot change users, site paths,
# backups, job rows or the schema. The root worker uses the root socket login.
mysql <<SQL
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'siteanvil'@'localhost';
GRANT SELECT ON siteanvil.* TO 'siteanvil'@'localhost';
GRANT INSERT ON siteanvil.jobs TO 'siteanvil'@'localhost';
GRANT INSERT, UPDATE ON siteanvil.plugins TO 'siteanvil'@'localhost';
GRANT INSERT ON siteanvil.bulk_runs TO 'siteanvil'@'localhost';
GRANT INSERT ON siteanvil.bulk_results TO 'siteanvil'@'localhost';
GRANT UPDATE (last_login_at) ON siteanvil.users TO 'siteanvil'@'localhost';
GRANT SELECT, INSERT, DELETE ON siteanvil.login_attempts TO 'siteanvil'@'localhost';
FLUSH PRIVILEGES;
SQL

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
# The privileged helper is not used; remove any copy from an older install.
rm -f /usr/sbin/siteanvil-apply /etc/sudoers.d/siteanvil

say "Worker service"
install -m 0644 "$APP_DIR/systemd/siteanvil-worker.service" /etc/systemd/system/siteanvil-worker.service
systemctl daemon-reload
systemctl enable --now siteanvil-worker
systemctl restart siteanvil-worker

say "mDNS"
# Avahi publishes the dashboard and each site .local name on the local network.
if ! command -v avahi-publish >/dev/null 2>&1 || ! command -v avahi-daemon >/dev/null 2>&1; then
    echo "Installing avahi-daemon and avahi-utils (mDNS names for sites)."
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq avahi-daemon avahi-utils \
        || echo "Could not install avahi-daemon and avahi-utils. Sites still work through the hosts file." >&2
fi
systemctl enable --now avahi-daemon >/dev/null 2>&1 || true
install -m 0644 "$APP_DIR/systemd/siteanvil-mdns.service" /etc/systemd/system/siteanvil-mdns.service
systemctl daemon-reload
systemctl enable --now siteanvil-mdns
systemctl restart siteanvil-mdns

say "Control TLS"
# The control plane serves HTTPS with a local self-signed certificate.
TLS_DIR="$CONF_DIR/tls"
TLS_CERT="$TLS_DIR/cert.pem"
TLS_KEY="$TLS_DIR/key.pem"
install -d -m 0700 -o root -g root "$TLS_DIR"
TLS_SAN=""
if [[ -f "$TLS_CERT" ]]; then
    TLS_SAN="$(openssl x509 -in "$TLS_CERT" -noout -text 2>/dev/null || true)"
fi
if [[ ! -f "$TLS_CERT" || ! -f "$TLS_KEY" ]] \
    || ! openssl x509 -in "$TLS_CERT" -noout -checkend 2592000 >/dev/null 2>&1 \
    || [[ "$TLS_SAN" != *"DNS:siteanvil.local"* ]]; then
    rm -f "$TLS_CERT" "$TLS_KEY"
    if ! openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days 825 \
        -keyout "$TLS_KEY" -out "$TLS_CERT" \
        -subj '/CN=siteanvil.local' -addext 'subjectAltName=DNS:siteanvil.local,DNS:siteanvil.test' >/dev/null 2>&1; then
        echo "Could not create the control-plane certificate with openssl." >&2
        exit 1
    fi
fi
chown root:root "$TLS_DIR" "$TLS_CERT" "$TLS_KEY"
chmod 0700 "$TLS_DIR"
chmod 0600 "$TLS_KEY"
chmod 0644 "$TLS_CERT"

say "Apache"
# The siteanvil vhost uses Header (mod_headers). Site vhosts send PHP to PHP-FPM via proxy_fcgi
# and need mod_rewrite for the fixed permalink rules. The SSL plugin needs mod_ssl.
for mod in headers proxy proxy_fcgi ssl rewrite; do
    if [[ ! -L "/etc/apache2/mods-enabled/${mod}.load" ]]; then
        a2enmod "$mod" >/dev/null
    fi
done
# The control plane runs on mod_php. The PHP-FPM package's phpX.Y-fpm.conf
# sets a global FPM handler that can take over the control plane. Site vhosts
# set their own socket, so turn the global handler off.
a2disconf "php${PHP_VER}-fpm" >/dev/null 2>&1 || true
install -m 0644 "$APP_DIR/etc/apache/siteanvil.test.conf" /etc/apache2/sites-available/siteanvil.test.conf
a2ensite siteanvil.test >/dev/null
if ! apache2ctl configtest; then
    a2dissite siteanvil.test >/dev/null || true
    echo "Apache config test failed. The siteanvil.test site is now disabled." >&2
    exit 1
fi
# A restart is needed after a2enmod, so the proxy modules are in use.
systemctl restart apache2

say "Hosts entries"
if ! grep -q 'siteanvil\.test' /etc/hosts; then
    echo '127.0.0.1 siteanvil.test # siteanvil' >> /etc/hosts
fi
if ! grep -q 'siteanvil\.local' /etc/hosts; then
    echo '127.0.0.1 siteanvil.local # siteanvil' >> /etc/hosts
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
if ! SITEANVIL_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/siteanvil" doctor; then
    echo "Doctor found failed checks. Fix them, then run: sudo /srv/siteanvil/bin/siteanvil doctor" >&2
    exit 1
fi

cat <<'DONE'

Install finished.
  Control plane: https://siteanvil.local
  Logs:          /var/log/siteanvil/
  Worker log:    /var/log/siteanvil/worker.log
  mDNS log:      /var/log/siteanvil/mdns.log

If doctor shows failures, fix them and run: sudo /srv/siteanvil/bin/siteanvil doctor
DONE
