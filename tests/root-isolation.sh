#!/usr/bin/env bash
# Root-only host checks for per-site users and file permissions.
# Run on a test host as root: sudo bash tests/root-isolation.sh
# It creates and removes one temporary system user (sa-rootcheck-<hash>).
set -euo pipefail

if [ "$(id -u)" -ne 0 ]; then
    echo "skip: root-only test (run with sudo)"
    exit 77
fi

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

command -v setpriv >/dev/null || { echo "skip: setpriv is missing"; exit 77; }
getent passwd www-data >/dev/null || { echo "skip: www-data is missing"; exit 77; }

T=/tmp/siteanvil-root-test
rm -rf "$T"
mkdir -p "$T"

PASS=0
FAIL=0
pass() { PASS=$((PASS + 1)); echo "ok   $1"; }
fail() { FAIL=$((FAIL + 1)); echo "FAIL $1"; }

SLUG=rootcheck
USER_NAME="$(php -r 'require "src/autoload.php"; echo SiteAnvil\Site\SiteUser::name("rootcheck");')"

cleanup() {
    php -r 'require "src/autoload.php"; SiteAnvil\Site\SiteUser::remove("rootcheck");' >/dev/null 2>&1 || true
}
trap cleanup EXIT

php -r '
require "src/autoload.php";
$c = new SiteAnvil\Config(["owner" => ["user" => "www-data", "group" => "www-data"]]);
$name = SiteAnvil\Site\SiteUser::ensure($c, "rootcheck");
SiteAnvil\Site\Wp::chown($c, null, "/tmp/siteanvil-root-test/site");
' 2>/dev/null || true

if id "$USER_NAME" >/dev/null 2>&1; then
    pass "site user exists ($USER_NAME)"
else
    fail "site user exists ($USER_NAME)"
fi

UID_OUT="$(setpriv --reuid="$USER_NAME" --regid="$USER_NAME" --clear-groups -- id -u 2>/dev/null || true)"
if [ -n "$UID_OUT" ] && [ "$UID_OUT" != "0" ]; then
    pass "WP-CLI style prefix runs as a non-root user"
else
    fail "WP-CLI style prefix runs as a non-root user"
fi

mkdir -p "$T/site"
printf 'secret\n' > "$T/config.php"
chown root:www-data "$T/config.php"
chmod 0640 "$T/config.php"

if setpriv --reuid="$USER_NAME" --regid="$USER_NAME" --clear-groups -- cat "$T/config.php" >/dev/null 2>&1; then
    fail "site user cannot read a root:www-data 0640 config"
else
    pass "site user cannot read a root:www-data 0640 config"
fi

if runuser -u www-data -- cat "$T/config.php" >/dev/null 2>&1; then
    pass "www-data can read the control-plane config"
else
    fail "www-data can read the control-plane config"
fi

printf 'site\n' > "$T/site/file.txt"
php -r '
require "src/autoload.php";
$c = new SiteAnvil\Config(["owner" => ["user" => "www-data", "group" => "www-data"]]);
SiteAnvil\Site\Wp::chown($c, null, "/tmp/siteanvil-root-test/site");
' 2>/dev/null || true
MODE="$(stat -c %a "$T/site/file.txt")"
if [ $(( 0$MODE & 7 )) -eq 0 ]; then
    pass "site file has no world permissions (mode $MODE)"
else
    fail "site file has no world permissions (mode $MODE)"
fi

echo
echo "passed $PASS, failed $FAIL"
[ "$FAIL" -eq 0 ]
