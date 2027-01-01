#!/usr/bin/env bash
# Integration checks for the security fixes. Uses a private MariaDB and fake tools.
# Run as a normal user: bash tests/security-regression.sh
set -uo pipefail

T=/tmp/siteanvil-security
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT" || exit 1

rm -rf "$T"
mkdir -p "$T/run" "$T/data" "$T/www" "$T/logs/jobs" "$T/backups" "$T/apache" "$T/stub" "$T/php/8.5/fpm/pool.d"
chmod +x tests/fixtures/fake-wp

cat > "$T/my.cnf" <<EOF
[mysqld]
user=$(id -un)
datadir=$T/data
socket=$T/run/s.sock
skip-networking
pid-file=$T/run/s.pid
EOF

mariadb-install-db --defaults-file="$T/my.cnf" --datadir="$T/data" \
    --auth-root-authentication-method=normal --skip-test-db > "$T/init.log" 2>&1

mariadbd --defaults-file="$T/my.cnf" >> "$T/server.log" 2>&1 &
DB_PID=$!
WORKER_PID=""
cleanup() {
    [ -n "$WORKER_PID" ] && kill "$WORKER_PID" 2>/dev/null
    kill "$DB_PID" 2>/dev/null
    wait 2>/dev/null
}
trap cleanup EXIT

for _ in $(seq 1 60); do
    mariadb --socket="$T/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break
    sleep 0.5
done

mariadb --socket="$T/run/s.sock" -uroot \
    -e "CREATE DATABASE siteanvil CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
M="mariadb --socket=$T/run/s.sock -uroot -N -e"
MD="mariadb --socket=$T/run/s.sock -uroot -N siteanvil -e"

cat > "$T/config.php" <<PHP
<?php
return [
    'db' => ['socket' => '$T/run/s.sock', 'name' => 'siteanvil', 'user' => 'root', 'pass' => ''],
    'paths' => [
        'webroot' => '$T/www',
        'logs' => '$T/logs',
        'backups' => '$T/backups',
        'apache_sites' => '$T/apache',
        'apachectl' => '$T/stub/apachectl',
        'a2ensite' => '$T/stub/a2ensite',
        'a2dissite' => '$T/stub/a2dissite',
        'hosts' => '$T/hosts',
        'wp_cli' => '$ROOT/tests/fixtures/fake-wp',
        'wp_cli_sha256' => '$(sha256sum "$ROOT/tests/fixtures/fake-wp" | awk '{print $1}')',
    ],
    'owner' => ['user' => '$(id -un)', 'group' => '$(id -un)'],
    'web' => ['base_url' => 'http://127.0.0.1:8098'],
    'fpm' => [
        'etc' => '$T/php',
        'run_dir' => '$T/run/php',
        'bin' => '$T/stub/php-fpm',
        'systemctl' => '$T/stub/systemctl',
    ],
    'ssl' => ['dir' => '$T/ssl', 'openssl' => '/usr/bin/openssl'],
    'backups' => ['retention_days' => 7, 'max_per_site' => 20, 'min_free_mb' => 0],
    'app' => ['secret' => 'integration-test-secret'],
];
PHP

for stub in apachectl a2ensite a2dissite systemctl; do
    printf '#!/bin/sh\nexit 0\n' > "$T/stub/$stub"
done
for stub in php-fpm8.5 php-fpm8.3 php-fpm7.4; do
    printf '#!/bin/sh\nexit 0\n' > "$T/stub/$stub"
done
chmod +x "$T/stub/"*
printf '127.0.0.1 localhost\n' > "$T/hosts"

export SITEANVIL_CONFIG="$T/config.php"

PASS=0
FAIL=0
pass() { PASS=$((PASS + 1)); echo "ok   $1"; }
fail() { FAIL=$((FAIL + 1)); echo "FAIL $1"; }
has() { printf '%s' "$3" | grep -qF -- "$2" && pass "$1" || fail "$1"; }
hasnt() { printf '%s' "$3" | grep -qF -- "$2" && fail "$1" || pass "$1"; }
eq() { [ "$2" = "$3" ] && pass "$1" || fail "$1 (want '$3', got '$2')"; }
hasre() { printf '%s' "$3" | grep -qE -- "$2" && pass "$1" || fail "$1"; }
audit_count() {
    php -r '
        $file = $argv[1];
        $want = array_slice($argv, 2);
        if (!is_file($file)) { echo 0; exit; }
        $n = 0;
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $row = json_decode($line, true);
            if (!is_array($row)) { continue; }
            $ok = true;
            foreach ($want as $pair) {
                [$k, $v] = explode("=", $pair, 2);
                if ((string) ($row[$k] ?? "") !== $v) { $ok = false; break; }
            }
            if ($ok) { $n++; }
        }
        echo $n;
    ' "$T/logs/audit.log" "$@"
}
audit_seen() { [ "$(audit_count "$@")" -gt 0 ] && echo 1 || echo 0; }

# --- Migration defaults and fail-closed plugin check
php bin/siteanvil db:migrate > "$T/migrate.out" 2>&1
eq "db:migrate exit" "0" "$?"
eq "plugin defaults: core on" "1" "$($MD "SELECT enabled FROM plugins WHERE plugin='core'")"
eq "plugin defaults: ssl on" "1" "$($MD "SELECT enabled FROM plugins WHERE plugin='ssl'")"
eq "plugin defaults: database on" "1" "$($MD "SELECT enabled FROM plugins WHERE plugin='database'")"
$MD "DELETE FROM plugins WHERE plugin='ssl'"
MISSING="$(php -r 'require "src/autoload.php"; $c=SiteAnvil\Config::load(); echo SiteAnvil\Plugins\PluginManager::isEnabled("ssl", SiteAnvil\Db::connect($c)) ? "1" : "0";' 2>"$T/plugin.err")"
eq "plugin with no row is off" "0" "$MISSING"

# --- Job queue deduplication, caps and stale job recovery
DEDUP="$(php -r 'require "src/autoload.php"; $c=SiteAnvil\Config::load(); $q=new SiteAnvil\JobQueue(SiteAnvil\Db::connect($c)); $a=$q->enqueue("ping", ["message"=>"dedup-check"]); $b=$q->enqueue("ping", ["message"=>"dedup-check"]); echo $a === $b ? "same" : "diff";' 2>/dev/null)"
eq "duplicate pending job returns the same id" "same" "$DEDUP"
$MD "DELETE FROM jobs WHERE type='ping' AND status='queued'"
for _ in $(seq 1 200); do
    $M "INSERT INTO siteanvil.jobs (type, payload, status) VALUES ('ping', '{}', 'queued')"
done
CAP="$(php -r 'require "src/autoload.php"; $c=SiteAnvil\Config::load(); try { (new SiteAnvil\JobQueue(SiteAnvil\Db::connect($c)))->enqueue("ping", ["message"=>"cap-check"]); echo "queued"; } catch (RuntimeException $e) { echo $e->getMessage(); }' 2>/dev/null)"
has "queue cap stops a flood" "queue is full" "$CAP"
$MD "DELETE FROM jobs WHERE type='ping' AND status='queued'"
$M "INSERT INTO siteanvil.jobs (type, payload, status, started_at) VALUES ('ping', '{\"message\":\"stale\"}', 'running', NOW())"
STALE_ID="$($MD "SELECT MAX(id) FROM jobs WHERE status='running'")"
OUT="$(php bin/siteanvil worker --once 2>&1)"
has "worker start recovers an interrupted job" "Recovered 1" "$OUT"
eq "interrupted job becomes an error" "error" "$($MD "SELECT status FROM jobs WHERE id=$STALE_ID")"
has "interrupted job error is clear" "worker restarted" "$($MD "SELECT error FROM jobs WHERE id=$STALE_ID")"
$MD "DELETE FROM jobs WHERE id=$STALE_ID"

# --- Worker singleton lock
php bin/siteanvil worker --loop > "$T/worker.out" 2>&1 &
WORKER_PID=$!
for _ in $(seq 1 40); do
    [ -f "$T/logs/worker.lock" ] && break
    sleep 0.25
done
$M "SELECT 1" >/dev/null
OUT="$(php bin/siteanvil worker --once 2>&1)"; RC=$?
eq "second worker exits 1" "1" "$RC"
has "second worker says another worker is running" "already running" "$OUT"

# --- Create a site; check WP-CLI isolation flags, secret redaction and permissions
OUT="$(php bin/siteanvil site create blog 2>&1)"; RC=$?
eq "site create exit" "0" "$RC"
[ -d "$T/www/blog" ] && pass "site directory created" || fail "site directory created"
CALLS="$T/www/blog/wp-calls.log"
[ -f "$CALLS" ] && pass "fake WP-CLI logged calls" || fail "fake WP-CLI logged calls"
hasnt "no --allow-root in any WP-CLI call" "--allow-root" "$(cat "$CALLS" 2>/dev/null)"
has "WP-CLI ran without allow-root for core download" "core download" "$(cat "$CALLS" 2>/dev/null)"
php bin/siteanvil core check blog > "$T/core-check.out" 2>&1 || true
has "WP-CLI core calls skip plugins and themes" "--skip-plugins --skip-themes" "$(cat "$CALLS" 2>/dev/null)"

DBPASS="$(sed -n "s/.*DB_PASSWORD', '\([^']*\)'.*/\1/p" "$T/www/blog/wp-config.php")"
[ -n "$DBPASS" ] && pass "wp-config has a database password" || fail "wp-config has a database password"
ALL_LOGS="$(cat "$T/logs/jobs/"*.log "$T/logs/worker.log" "$T/worker.out" 2>/dev/null || true)"
hasnt "database password is not in job or worker logs" "$DBPASS" "$ALL_LOGS"
hasnt "admin_password key is not in job logs" 'admin_password":' "$ALL_LOGS"
printf '%s' "$ALL_LOGS" | grep -qE -- '--admin_password=[^*]' && fail "admin_password value is not in job logs" || pass "admin_password value is not in job logs"
LAST_JOB="$(ls -1t "$T/logs/jobs/"*.log | head -1)"
JOB_TEXT="$(cat "$LAST_JOB")"
hasnt "create job log has no dbpass flag" "--dbpass=$DBPASS" "$JOB_TEXT"

SITE_MODE="$(stat -c %a "$T/www/blog")"
[ $(( 0$SITE_MODE & 7 )) -eq 0 ] && pass "site directory has no world permissions (mode $SITE_MODE)" || fail "site directory has no world permissions (mode $SITE_MODE)"
POOL="$T/php/8.5/fpm/pool.d/siteanvil-blog.conf"
[ -f "$POOL" ] && pass "PHP-FPM pool written" || fail "PHP-FPM pool written"
has "pool runs as configured site user in non-root mode" "user = $(id -un)" "$(cat "$POOL" 2>/dev/null)"
VHOST="$T/apache/blog.conf"
[ -f "$VHOST" ] && pass "vhost written" || fail "vhost written"
has "vhost denies dotfiles" "Require all denied" "$(cat "$VHOST" 2>/dev/null)"
has "vhost ignores .htaccess overrides" "AllowOverride None" "$(cat "$VHOST" 2>/dev/null)"
hasnt "vhost does not allow .htaccess overrides" "AllowOverride All" "$(cat "$VHOST" 2>/dev/null)"
has "vhost has fixed WordPress rewrite rule" "RewriteRule . /index.php [L]" "$(cat "$VHOST" 2>/dev/null)"
has "vhost uses the mDNS site name" "ServerName blog.local" "$(cat "$VHOST" 2>/dev/null)"
has "hosts line uses the mDNS site name" "127.0.0.1 blog.local # siteanvil:blog" "$(cat "$T/hosts" 2>/dev/null)"
has "site create verifies WordPress core checksums" "core verify-checksums" "$(cat "$CALLS" 2>/dev/null)"

OUT="$(php bin/siteanvil plugin install blog classic-editor 2>&1)"; RC=$?
eq "plugin install exit" "0" "$RC"
has "plugin install verifies checksums" "plugin verify-checksums classic-editor" "$(cat "$CALLS" 2>/dev/null)"

OUT="$(php bin/siteanvil theme install blog twentytwentyfour 2>&1)"; RC=$?
eq "theme install exit" "0" "$RC"
hasnt "theme install does not call an unsupported verify command" "theme verify-checksums" "$(cat "$CALLS" 2>/dev/null)"

OUT="$(php bin/siteanvil core update blog 2>&1)"; RC=$?
eq "core update exit" "0" "$RC"
has "core update verifies WordPress checksums" "core verify-checksums" "$(cat "$CALLS" 2>/dev/null)"

touch "$T/www/blog/wp-verify-fail"
OUT="$(php bin/siteanvil plugin update blog classic-editor 2>&1)"; RC=$?
eq "plugin update with bad checksum fails" "1" "$RC"
has "bad checksum error is clear" "checksum" "$OUT"
rm -f "$T/www/blog/wp-verify-fail"

# --- Stored path mismatch is rejected by operations
$MD "UPDATE instances SET path='$T/www/../evil' WHERE slug='blog'"
OUT="$(php bin/siteanvil backup blog 2>&1)"; RC=$?
eq "backup with tampered path exits 1" "1" "$RC"
has "tampered path is named as unsafe" "unsafe path" "$OUT"
hasnt "tampered path does not create a backup file" "evil" "$(ls -1 "$T/backups" 2>/dev/null)"
$MD "UPDATE instances SET path='$T/www/blog' WHERE slug='blog'"

# --- Template injection through stored PHP version and domain
VHOST_BEFORE="$(cat "$VHOST")"
POOL_BEFORE="$(cat "$POOL")"
$MD "UPDATE instances SET php_version='8.5\nuser=root' WHERE slug='blog'"
OUT="$(php bin/siteanvil site:vhost blog 2>&1)"; RC=$?
eq "newline PHP version fails site:vhost" "1" "$RC"
has "PHP version error is clear" "PHP version" "$OUT"
eq "pool did not change on bad PHP version" "$POOL_BEFORE" "$(cat "$POOL")"
hasnt "pool has no injected user" "user=root" "$(cat "$POOL")"
$MD "UPDATE instances SET php_version='8.5', domain='blog.local\nRequire all granted' WHERE slug='blog'"
OUT="$(php bin/siteanvil site:vhost blog 2>&1)"; RC=$?
eq "newline domain fails site:vhost" "1" "$RC"
has "domain error is clear" "domain" "$OUT"
eq "vhost did not change on bad domain" "$VHOST_BEFORE" "$(cat "$VHOST")"
$MD "UPDATE instances SET domain='blog.local' WHERE slug='blog'"
OUT="$(php bin/siteanvil site:vhost blog 2>&1)"; RC=$?
eq "valid site:vhost succeeds again" "0" "$RC"

# --- Backup prune refuses a path outside backups/<slug>
php bin/siteanvil backup blog > "$T/backup.out" 2>&1; RC=$?
eq "backup website exit" "0" "$RC"
BK_ID="$($MD "SELECT id FROM backups WHERE instance_id=(SELECT id FROM instances WHERE slug='blog') ORDER BY id DESC LIMIT 1")"
[ -n "$BK_ID" ] && pass "backup row created" || fail "backup row created"
printf 'do not delete\n' > "$T/victim.txt"
$MD "UPDATE backups SET files_path='$T/victim.txt', db_path='$T/victim.txt', created_at=NOW()-INTERVAL 30 DAY WHERE id=$BK_ID"
OUT="$(php bin/siteanvil backup:prune 2>&1)"; RC=$?
eq "backup:prune exits 0 with a refused row" "0" "$RC"
[ -f "$T/victim.txt" ] && pass "prune kept the file outside backups/<slug>" || fail "prune kept the file outside backups/<slug>"
eq "prune kept the unsafe row" "1" "$($MD "SELECT COUNT(*) FROM backups WHERE id=$BK_ID")"

# --- Restore rejects a symlink in the archive and a traversal member
mkdir -p "$T/backups/blog"
python3 - "$T/backups/blog/evil.tar.gz" <<'PY'
import tarfile, sys
with tarfile.open(sys.argv[1], "w:gz") as t:
    ti = tarfile.TarInfo("blog/evil")
    ti.type = tarfile.SYMTYPE
    ti.linkname = "/etc/passwd"
    t.addfile(ti)
PY
printf 'dump\n' > "$T/backups/blog/evil.sql.gz"
$MD "UPDATE backups SET files_path='$T/backups/blog/evil.tar.gz', db_path='$T/backups/blog/evil.sql.gz', created_at=NOW() WHERE id=$BK_ID"
OUT="$(php bin/siteanvil restore blog "$BK_ID" 2>&1)"; RC=$?
eq "restore with a symlink fails" "1" "$RC"
has "restore names the symlink" "symbolic link" "$OUT"
[ ! -e "$T/www/blog/evil" ] && pass "symlink was not extracted" || fail "symlink was not extracted"

python3 - "$T/backups/blog/traversal.tar.gz" <<'PY'
import io, tarfile, sys
with tarfile.open(sys.argv[1], "w:gz") as t:
    data = b"bad\n"
    ti = tarfile.TarInfo("blog/../../escaped.txt")
    ti.size = len(data)
    t.addfile(ti, io.BytesIO(data))
PY
printf 'dump\n' > "$T/backups/blog/traversal.sql.gz"
$MD "UPDATE backups SET files_path='$T/backups/blog/traversal.tar.gz', db_path='$T/backups/blog/traversal.sql.gz', created_at=NOW() WHERE id=$BK_ID"
OUT="$(php bin/siteanvil restore blog "$BK_ID" 2>&1)"; RC=$?
eq "restore with traversal fails" "1" "$RC"
[ ! -e "$T/www/escaped.txt" ] && [ ! -e "$T/escaped.txt" ] && pass "traversal file was not extracted" || fail "traversal file was not extracted"

# --- Backup quota check
DONE_BACKUPS="$($MD "SELECT COUNT(*) FROM backups WHERE instance_id=(SELECT id FROM instances WHERE slug='blog')")"
NEED=$(( 20 - DONE_BACKUPS ))
printf 'dummy\n' > "$T/backups/blog/dummy.tar.gz"
printf 'dummy\n' > "$T/backups/blog/dummy.sql.gz"
for _ in $(seq 1 "$NEED"); do
    $MD "INSERT INTO backups (instance_id, path, files_path, db_path, label, created_at) SELECT id, '$T/backups/blog', '$T/backups/blog/dummy.tar.gz', '$T/backups/blog/dummy.sql.gz', 'quota-dummy', NOW() FROM instances WHERE slug='blog'"
done
OUT="$(php bin/siteanvil backup blog 2>&1)"; RC=$?
eq "backup over the per-site limit fails" "1" "$RC"
has "backup limit error names the maximum" "maximum number of backups" "$OUT"
$MD "DELETE FROM backups WHERE label='quota-dummy'"

# --- Audit trail lines in the append-only file, outside the state database
eq "audit table is dropped from the state database" "0" "$($MD "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='siteanvil' AND table_name='audit_log'")"
rm -f "$T/logs/audit.log"
php bin/siteanvil user:create audituser --password=audit-pass-12345 > "$T/audit-user.out" 2>&1
eq "user:create writes an audit line" "1" "$(audit_seen action=user.create target=audituser actor=cli)"
php bin/siteanvil user:passwd audituser --password=audit-pass-67890 > "$T/audit-passwd.out" 2>&1
eq "user:passwd writes an audit line" "1" "$(audit_seen action=user.password target=audituser)"
eq "user:passwd increases session_version" "1" "$($MD "SELECT session_version FROM users WHERE username='audituser'")"
OUT="$(php bin/siteanvil backup blog 2>&1)"; RC=$?
eq "backup works again after quota rows are removed" "0" "$RC"
eq "worker writes job result audit lines" "1" "$(audit_seen action=job.ok actor=worker)"
eq "job enqueue writes audit lines" "1" "$(audit_seen action=job.enqueue)"
[ -f "$T/logs/audit.log" ] && [ "$(stat -c %a "$T/logs/audit.log")" = "640" ] && pass "audit file is not world readable" || fail "audit file is not world readable"

# --- Hosts marker boundary on delete
printf '127.0.0.1 old.test # siteanvil:blog-old\n' >> "$T/hosts"
OUT="$(php bin/siteanvil site delete blog 2>&1)"; RC=$?
eq "site delete exit" "0" "$RC"
HOSTS_NOW="$(cat "$T/hosts")"
has "delete keeps the blog-old hosts line" "old.test # siteanvil:blog-old" "$HOSTS_NOW"
hasnt "delete removes the blog hosts line" "blog.local # siteanvil:blog" "$HOSTS_NOW"
[ ! -e "$T/www/blog" ] && pass "delete removes site directory" || fail "delete removes site directory"

# --- State backup permissions and temp cleanup
OUT="$(php bin/siteanvil state:backup 2>&1)"; RC=$?
eq "state:backup exit" "0" "$RC"
STATE_DIR="$T/backups/state"
[ -d "$STATE_DIR" ] && pass "state backup directory exists" || fail "state backup directory exists"
STATE_FILE="$(ls -1 "$STATE_DIR"/*.sql.gz 2>/dev/null | head -1)"
[ -n "$STATE_FILE" ] && pass "state backup file exists" || fail "state backup file exists"
eq "state backup file mode 0640" "640" "$(stat -c %a "$STATE_FILE" 2>/dev/null)"
eq "state backup dir mode 0700" "700" "$(stat -c %a "$STATE_DIR" 2>/dev/null)"
LEFTOVER="$(find "$STATE_DIR" -maxdepth 1 -name '.tmp-*' -print 2>/dev/null)"
eq "no temp folder left in state backup dir" "" "$LEFTOVER"
LEFTOVER_TMP="$(find /tmp -maxdepth 1 -name 'siteanvil-state-*' -user "$(id -un)" -print 2>/dev/null | head -1)"
eq "no temp folder left in /tmp" "" "$LEFTOVER_TMP"

# --- Live root login probe detects a login with no password
PROBE="$(php -r 'require "src/autoload.php"; $c=SiteAnvil\Config::load(); [$ok,$detail]=SiteAnvil\Cli\Doctor::probeRootLogin($c); echo $ok === true ? "accepted" : ($ok === false ? "rejected" : "unknown");' 2>/dev/null)"
eq "root login probe detects a passwordless root login" "accepted" "$PROBE"

# --- Adminer hash constant matches the pinned value (if the file exists locally)
if [ -f vendor/adminer/adminer-6.3.4.php ]; then
    ACTUAL="$(sha256sum vendor/adminer/adminer-6.3.4.php | awk '{print $1}')"
    eq "installed Adminer matches pinned hash" "97c850d110c9b3207ccdea5f83c6314f2e4faacff2607e9d9d143ac89a826b70" "$ACTUAL"
fi

# --- Release build gate: clean tagged tree, tarball and checksum manifest
REL="$T/release-repo"
RELOUT="$T/release-out"
rm -rf "$REL" "$RELOUT"
mkdir -p "$REL/src/Support" "$REL/install" "$REL/config"
cp install/build-release.sh "$REL/install/build-release.sh"
cp src/Config.php "$REL/src/Config.php"
cp src/Support/Release.php "$REL/src/Support/Release.php"
cp config/config.example.php "$REL/config/config.example.php"
cp README.md "$REL/README.md"
cp SBOM.spdx.json "$REL/SBOM.spdx.json"
cp -a licenses "$REL/licenses"
git -C "$REL" init -q
git -C "$REL" add -A
git -C "$REL" -c user.name=Test -c user.email=test@example.invalid commit -q -m init
VERSION="$(php -r 'require "src/Support/Release.php"; require "src/Config.php"; echo SiteAnvil\Config::VERSION;')"
OUT="$(bash "$REL/install/build-release.sh" --out "$RELOUT" 2>&1)"; RC=$?
eq "release build refuses an untagged commit" "1" "$RC"
has "untagged release error is clear" "no tag" "$OUT"
git -C "$REL" tag v0.0.0
OUT="$(bash "$REL/install/build-release.sh" --out "$RELOUT" 2>&1)"; RC=$?
eq "release build refuses a tag that does not match Config::VERSION" "1" "$RC"
has "tag mismatch error is clear" "does not match Config::VERSION" "$OUT"
git -C "$REL" tag -d v0.0.0 >/dev/null
git -C "$REL" tag "v$VERSION"
OUT="$(bash "$REL/install/build-release.sh" --out "$RELOUT" 2>&1)"; RC=$?
eq "release build exits 0 for a clean tagged commit" "0" "$RC"
TARBALL="$RELOUT/siteanvil-$VERSION.tar.gz"
[ -f "$TARBALL" ] && pass "release tarball exists" || fail "release tarball exists"
[ -f "$RELOUT/SHA256SUMS" ] && pass "release checksum manifest exists" || fail "release checksum manifest exists"
( cd "$RELOUT" && sha256sum -c SHA256SUMS >/dev/null 2>&1 ) && pass "release checksum manifest verifies" || fail "release checksum manifest verifies"
LIST="$(tar -tzf "$TARBALL" 2>/dev/null)"
has "release tarball has the RELEASE record" "siteanvil-$VERSION/RELEASE" "$LIST"
has "release tarball has the license folder" "siteanvil-$VERSION/licenses/WP-CLI-MIT.txt" "$LIST"
has "release tarball has the SBOM" "siteanvil-$VERSION/SBOM.spdx.json" "$LIST"
hasnt "release tarball has no .git folder" "/.git" "$LIST"
hasnt "release tarball has no tests folder" "/tests/" "$LIST"
RELEASE_TEXT="$(tar -xOzf "$TARBALL" "siteanvil-$VERSION/RELEASE" 2>/dev/null)"
has "release record has the tag" "tag=v$VERSION" "$RELEASE_TEXT"
has "release record says dirty=no" "dirty=no" "$RELEASE_TEXT"
printf 'changed\n' >> "$REL/README.md"
OUT="$(bash "$REL/install/build-release.sh" --out "$RELOUT" 2>&1)"; RC=$?
eq "release build refuses a dirty tree" "1" "$RC"
has "dirty release error is clear" "uncommitted changes" "$OUT"

echo
echo "passed $PASS, failed $FAIL"
[ "$FAIL" -eq 0 ]
