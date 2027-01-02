#!/usr/bin/env bash
# Web checks for the security fixes: JSON auth, headers, CSRF, login throttle,
# signed password change, and Adminer gating. Private MariaDB, no root.
# Run: bash tests/web-security.sh
set -uo pipefail

T=/tmp/siteanvil-websec
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT" || exit 1

rm -rf "$T"
mkdir -p "$T/run" "$T/data" "$T/www/alpha/logs" "$T/logs/jobs" "$T/backups" "$T/apache" "$T/stub" "$T/php/8.5/fpm/pool.d"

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
WEB_PID=""
WORKER_PID=""
cleanup() {
    [ -n "$WEB_PID" ] && kill "$WEB_PID" 2>/dev/null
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
        'wp_cli' => '$T/stub/wp',
        'wp_cli_sha256' => '$(printf '#!/bin/sh\nexit 0\n' | sha256sum | awk '{print $1}')',
    ],
    'owner' => ['user' => '$(id -un)', 'group' => '$(id -un)'],
    'web' => ['base_url' => 'http://127.0.0.1:8097'],
    'fpm' => [
        'etc' => '$T/php',
        'run_dir' => '$T/run/php',
        'bin' => '$T/stub/php-fpm',
        'systemctl' => '$T/stub/systemctl',
    ],
    'backups' => ['retention_days' => 7, 'max_per_site' => 20, 'min_free_mb' => 0],
    'app' => ['secret' => 'web-test-secret-value'],
];
PHP

for stub in apachectl a2ensite a2dissite systemctl wp; do
    printf '#!/bin/sh\nexit 0\n' > "$T/stub/$stub"
done
for stub in php-fpm8.5 php-fpm8.3 php-fpm7.4; do
    printf '#!/bin/sh\nexit 0\n' > "$T/stub/$stub"
done
chmod +x "$T/stub/"*
printf '127.0.0.1 localhost\n' > "$T/hosts"

export SITEANVIL_CONFIG="$T/config.php"

php bin/siteanvil db:migrate > "$T/migrate.out" 2>&1 || { echo "migrate failed"; cat "$T/migrate.out"; exit 1; }
php bin/siteanvil user:create admin --password=admin-pass-12345 > "$T/user.out" 2>&1 || { echo "user create failed"; cat "$T/user.out"; exit 1; }

$MD "INSERT INTO instances (slug, domain, path, php_version, db_name, db_user, db_pass, status, admin_user, admin_email, size_bytes)
     VALUES ('alpha','alpha.test','$T/www/alpha','8.5','wp_alpha','wp_alpha','site-db-secret','running','admin','admin@alpha.test',0)"
$M "CREATE DATABASE wp_alpha; CREATE USER 'wp_alpha'@'localhost' IDENTIFIED BY 'site-db-secret'; GRANT ALL ON wp_alpha.* TO 'wp_alpha'@'localhost'; CREATE TABLE wp_alpha.wp_options (id int); FLUSH PRIVILEGES;"
printf '<?php\n' > "$T/www/alpha/wp-config.php"

php bin/siteanvil worker --loop > "$T/worker.out" 2>&1 &
WORKER_PID=$!

php -d "mysqli.default_socket=$T/run/s.sock" -d "pdo_mysql.default_socket=$T/run/s.sock" \
    -S 127.0.0.1:8097 -t public public/index.php > "$T/web.out" 2>&1 &
WEB_PID=$!
for _ in $(seq 1 40); do
    curl -s -o /dev/null "http://127.0.0.1:8097/login" && break
    sleep 0.25
done

BASE=http://127.0.0.1:8097
JAR="$T/cookies.txt"
JAR2="$T/cookies2.txt"
HDR="$T/headers"
BODY="$T/body"
PASS=0
FAIL=0
pass() { PASS=$((PASS + 1)); echo "ok   $1"; }
fail() { FAIL=$((FAIL + 1)); echo "FAIL $1"; }
has() { grep -qF -- "$2" "$3" && pass "$1" || fail "$1"; }
hasnt() { grep -qF -- "$2" "$3" && fail "$1" || pass "$1"; }
hasre() { grep -qiE -- "$2" "$3" && pass "$1" || fail "$1"; }
eq() { [ "$2" = "$3" ] && pass "$1" || fail "$1 (want '$3', got '$2')"; }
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
token() { sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' "$BODY" | head -1; }
req() {
    local jar="$1"; shift
    curl -sS -D "$HDR" -o "$BODY" -b "$jar" -c "$jar" "$@" >/dev/null 2>&1 || true
    CODE="$(awk 'toupper($1) ~ /^HTTP\// {c=$2} END {print c}' "$HDR")"
    LOCATION="$(awk 'tolower($1)=="location:" {print $2}' "$HDR" | tr -d '\r' | tail -1)"
}

# 1. JSON endpoint without login returns 401 JSON, not a redirect, and no-store.
req "$JAR" "$BASE/jobs/1.json"
eq "unauthenticated JSON status" "401" "$CODE"
has "unauthenticated JSON body" '"error":"unauthorized"' "$BODY"
hasre "unauthenticated JSON has no-store" '^cache-control: no-store' "$HDR"

# 2. Static shortcut on the built-in server cannot serve config or test files.
req "$JAR" "$BASE/../config/config.example.php"
hasnt "built-in server does not serve config" "__DB_PASS__" "$BODY"
req "$JAR" "$BASE/assets/../index.php"
hasnt "built-in server traversal is not a static file" "APP_SECRET" "$BODY"

# 3. Sign in and check headers.
req "$JAR" "$BASE/login"
eq "login page status" "200" "$CODE"
TOKEN="$(token)"
req "$JAR" -X POST "$BASE/login" --data-urlencode "_token=$TOKEN" --data-urlencode "username=admin" --data-urlencode "password=admin-pass-12345"
eq "login status" "303" "$CODE"
req "$JAR" "$BASE/"
eq "dashboard status" "200" "$CODE"
hasre "dashboard has no-store" '^cache-control: no-store' "$HDR"
hasre "dashboard CSP has base-uri none" "base-uri 'none'" "$HDR"
hasre "dashboard CSP has object-src none" "object-src 'none'" "$HDR"
has "dashboard has a new site link" 'href="/sites/new"' "$BODY"

# 3a. Site page shows a configurable Samba path with copy and open actions.
req "$JAR" "$BASE/sites/alpha"
eq "site page status" "200" "$CODE"
has "site page shows the default Samba path" '\\siteanvil.local\web\alpha' "$BODY"
has "site page shows a copy action for the Samba path" 'data-copy-text="\\siteanvil.local\web\alpha"' "$BODY"
has "site page shows an open-share link" 'href="smb://siteanvil.local/web/alpha"' "$BODY"

# 3a. A running job shows its log before log_path is set at job end.
$MD "INSERT INTO jobs (type, payload, status, started_at) VALUES ('ping', '{}', 'running', NOW())"
LOG_JOB="$($MD "SELECT MAX(id) FROM jobs WHERE type='ping' AND status='running'")"
printf '[test] live log line\n' > "$T/logs/jobs/$LOG_JOB.log"
req "$JAR" "$BASE/jobs/$LOG_JOB.json"
has "running job JSON includes log lines before finish" 'live log line' "$BODY"
$MD "DELETE FROM jobs WHERE id=$LOG_JOB"

# 3b. Site route names use the same bounds as Rules::slug.
LONG_SLUG="$(printf 'a%.0s' $(seq 1 40))"
req "$JAR" "$BASE/sites/$LONG_SLUG"
eq "long site name route is not found" "404" "$CODE"
req "$JAR" "$BASE/sites/a"
eq "one-character site name route is not found" "404" "$CODE"

# 4. Login rotation and throttle: 5 wrong from fresh sessions, then 6th is 429.
for i in $(seq 1 5); do
    req "$JAR2" "$BASE/login"
    TOKEN2="$(token)"
    req "$JAR2" -X POST "$BASE/login" --data-urlencode "_token=$TOKEN2" --data-urlencode "username=admin" --data-urlencode "password=wrong-$i"
    if [ "$i" -lt 5 ]; then eq "wrong login $i status" "401" "$CODE"; fi
done
eq "fifth wrong login status" "401" "$CODE"
# A fresh cookie jar must still see the database throttle.
rm -f "$T/cookies3.txt"
req "$T/cookies3.txt" "$BASE/login"
TOKEN3="$(token)"
req "$T/cookies3.txt" -X POST "$BASE/login" --data-urlencode "_token=$TOKEN3" --data-urlencode "username=admin" --data-urlencode "password=admin-pass-12345"
eq "throttled login returns 429 with a new session" "429" "$CODE"
has "throttle message shown" "Too many tries" "$BODY"
# Clear throttle rows for the rest of the test.
$MD "DELETE FROM login_attempts"
eq "audit trail records a failed sign-in" "1" "$(audit_seen action=auth.login result=error)"
eq "audit trail records a blocked sign-in" "1" "$(audit_seen action=auth.login result=blocked)"

# 5. CSRF guard on site create.
req "$JAR" "$BASE/sites/new"
TOKEN="$(token)"
req "$JAR" -X POST "$BASE/sites" --data "slug=beta&admin_user=admin&php_version=8.5"
eq "site create without CSRF redirects" "303" "$CODE"
eq "site create without CSRF target" "/sites/new" "$LOCATION"
eq "no beta job was queued" "0" "$($MD "SELECT COUNT(*) FROM jobs WHERE type='create_site'")"
req "$JAR" -X POST "$BASE/sites" --data-urlencode "_token=$TOKEN" --data "slug=beta&admin_user=admin&php_version=8.5"
eq "site create with CSRF redirects" "303" "$CODE"

# 5b. Other POST routes also need a CSRF token and queue nothing without it.
req "$JAR" -X POST "$BASE/sites/alpha/backup"
eq "site backup without CSRF redirects" "303" "$CODE"
eq "site backup without CSRF target" "/sites/alpha" "$LOCATION"
eq "no backup job was queued" "0" "$($MD "SELECT COUNT(*) FROM jobs WHERE type='backup_site'")"
req "$JAR" -X POST "$BASE/sites/alpha/delete" --data "confirm=yes"
eq "site delete without CSRF redirects" "303" "$CODE"
eq "site delete without CSRF target" "/sites/alpha" "$LOCATION"
eq "no delete job was queued" "0" "$($MD "SELECT COUNT(*) FROM jobs WHERE type='delete_site'")"
req "$JAR" -X POST "$BASE/versions"
eq "versions scan without CSRF redirects" "303" "$CODE"
eq "versions scan without CSRF target" "/versions" "$LOCATION"

# 6. Account password change is queued, signed and applied by the worker.
req "$JAR" "$BASE/account"
TOKEN="$(token)"
req "$JAR" -X POST "$BASE/account/password" --data-urlencode "_token=$TOKEN" \
    --data "current_password=admin-pass-12345&new_password=changed-pass-67890&confirm_password=changed-pass-67890"
eq "account password change redirects" "303" "$CODE"
for _ in $(seq 1 60); do
    STATUS="$($MD "SELECT status FROM jobs WHERE type='set_password' ORDER BY id DESC LIMIT 1")"
    [ "$STATUS" = "ok" ] || [ "$STATUS" = "error" ] && break
    sleep 0.25
done
eq "set_password job is ok" "ok" "$STATUS"
eq "password change increases session_version" "1" "$($MD "SELECT session_version FROM users WHERE username='admin'")"
req "$JAR" "$BASE/"
eq "old session is ended after a password change" "303" "$CODE"
eq "old session redirects to login" "/login" "$LOCATION"
eq "audit trail records the password change" "1" "$(audit_seen action=auth.password_change)"
PW_JOB="$($MD "SELECT id FROM jobs WHERE type='set_password' ORDER BY id DESC LIMIT 1")"
PW_LOG="$T/logs/jobs/$PW_JOB.log"
hasnt "password hash is not in the set_password job log" "changed-pass-67890" "$PW_LOG"
rm -f "$T/cookies4.txt"
req "$T/cookies4.txt" "$BASE/login"
TOKEN4="$(token)"
req "$T/cookies4.txt" -X POST "$BASE/login" --data-urlencode "_token=$TOKEN4" --data-urlencode "username=admin" --data-urlencode "password=wrong-again"
# Clear throttle after one known failure, then sign in with the new password.
$MD "DELETE FROM login_attempts"
req "$T/cookies4.txt" "$BASE/login"
TOKEN4="$(token)"
req "$T/cookies4.txt" -X POST "$BASE/login" --data-urlencode "_token=$TOKEN4" --data-urlencode "username=admin" --data-urlencode "password=changed-pass-67890"
eq "login with changed password" "303" "$CODE"
JAR="$T/cookies4.txt"
eq "audit trail records a successful sign-in" "1" "$(audit_seen action=auth.login result=ok)"

# 6b. Plugin toggle is audited, and logout is audited.
req "$JAR" "$BASE/plugins"
TOKEN="$(token)"
req "$JAR" -X POST "$BASE/plugins/ssl/disable" --data-urlencode "_token=$TOKEN"
eq "plugin disable redirects" "303" "$CODE"
eq "audit trail records plugin disable" "1" "$(audit_seen action=plugin.disable target=ssl)"
req "$JAR" "$BASE/plugins"
TOKEN="$(token)"
req "$JAR" -X POST "$BASE/plugins/ssl/enable" --data-urlencode "_token=$TOKEN"
req "$T/cookies5.txt" "$BASE/login"
TOKEN5="$(token)"
req "$T/cookies5.txt" -X POST "$BASE/login" --data-urlencode "_token=$TOKEN5" --data-urlencode "username=admin" --data-urlencode "password=changed-pass-67890"
req "$T/cookies5.txt" "$BASE/account"
TOKEN5="$(token)"
req "$T/cookies5.txt" -X POST "$BASE/logout" --data-urlencode "_token=$TOKEN5"
eq "logout redirects" "303" "$CODE"
eq "audit trail records logout" "1" "$(audit_seen action=auth.logout)"

# 7. Adminer needs POST + CSRF; GET with a site is refused.
if [ -f "$ROOT/vendor/adminer/adminer-6.3.4.php" ]; then
    req "$JAR" "$BASE/adminer/?site=alpha"
    eq "Adminer GET with site is refused" "403" "$CODE"
    has "Adminer GET refusal names the Databases page" "Databases page" "$BODY"
    req "$JAR" "$BASE/adminer/?file=../../etc/passwd"
    eq "Adminer bad file is refused" "400" "$CODE"
    req "$JAR" "$BASE/databases"
    eq "databases page status" "200" "$CODE"
    has "database page has POST form" 'action="/adminer/"' "$BODY"
    has "database page has hidden site" 'name="site" value="alpha"' "$BODY"
    TOKEN="$(token)"
    req "$JAR" -X POST "$BASE/adminer/" --data-urlencode "_token=$TOKEN" --data-urlencode "site=alpha"
    eq "Adminer POST redirects" "303" "$CODE"
    eq "audit trail records Adminer open" "1" "$(audit_seen action=adminer.open target=alpha)"
    ADMINER_NEXT="$BASE/adminer/$LOCATION"
    req "$JAR" "$ADMINER_NEXT"
    eq "Adminer page opens after POST" "200" "$CODE"
    has "Adminer page shows Adminer" "Adminer" "$BODY"
    has "Adminer page shows the database" "wp_alpha" "$BODY"
    req "$JAR" "$BASE/adminer/?file=default.css"
    eq "Adminer stylesheet loads" "200" "$CODE"
    hasre "Adminer stylesheet is CSS" '^content-type: text/css' "$HDR"
    [ "$(wc -c < "$BODY")" -gt 1000 ] && pass "Adminer stylesheet is not empty" || fail "Adminer stylesheet is not empty"
    req "$JAR" "$BASE/adminer/?site=alpha&server=localhost&username=wp_alpha&db=wp_alpha"
    eq "Adminer page reopens with site" "200" "$CODE"
    rm -f "$T/cookies_adminer.txt"
    req "$T/cookies_adminer.txt" "$BASE/login"
    TOKEN6="$(token)"
    req "$T/cookies_adminer.txt" -X POST "$BASE/login" --data-urlencode "_token=$TOKEN6" --data-urlencode "username=admin" --data-urlencode "password=changed-pass-67890"
    req "$T/cookies_adminer.txt" "$BASE/adminer/?username=wp_alpha&server=localhost"
    eq "Adminer follow-up without an Adminer session is refused" "403" "$CODE"
else
    echo "skip Adminer page checks (vendor/adminer not installed)"
    req "$JAR" "$BASE/adminer/?site=alpha"
    eq "Adminer missing returns 503" "503" "$CODE"
fi

# 8. A deleted SiteAnvil user loses access, including the Adminer wrapper.
$MD "DELETE FROM users WHERE username='admin'"
req "$JAR" "$BASE/"
eq "deleted user dashboard redirects" "303" "$CODE"
eq "deleted user dashboard target" "/login" "$LOCATION"
req "$JAR" "$BASE/adminer/?site=alpha&username=wp_alpha"
eq "deleted user Adminer redirects" "303" "$CODE"
eq "deleted user Adminer target" "/login" "$LOCATION"

echo
echo "passed $PASS, failed $FAIL"
[ "$FAIL" -eq 0 ]
