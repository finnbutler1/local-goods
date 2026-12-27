#!/usr/bin/env bash
# General protection, CI only: with config, routes, events and views cached,
# sign in as the platform admin, set up the two-step sign-in staff must have
# (ADR 0056) and load /admin. Uses a throwaway SQLite file.
# The setup key and the code are made at run time and never printed.
# Refuses to run anywhere else, so it can't touch a real database or leave a
# cached config behind on someone's machine.
set -euo pipefail

if [ "${CI:-}" != "true" ]; then
    echo "This check only runs in CI (CI=true)." >&2
    exit 1
fi

cd "$(dirname "$0")/.."

WORK="$(mktemp -d)"
PORT=8123
BASE="http://127.0.0.1:$PORT"
JAR="$WORK/cookies"
SERVER_PID=""
SETUP_PATH="/account/two-step-sign-in"

cleanup() {
    [ -z "$SERVER_PID" ] || kill "$SERVER_PID" 2>/dev/null || true
    php artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT

die() {
    echo "Cached boot smoke FAILED: $1" >&2
    tail -n 60 storage/logs/laravel.log 2>/dev/null >&2 || true
    tail -n 20 "$WORK/server.log" 2>/dev/null >&2 || true
    exit 1
}

# visit <page to save in $WORK> <path> [curl options]: prints "<status> <path it was sent to>".
visit() {
    local page="$WORK/$1" url="$BASE$2" answer
    shift 2
    answer="$(curl -s -o "$page" -w '%{http_code} %{redirect_url}' -c "$JAR" -b "$JAR" "$url" "$@")" || true
    echo "${answer/"$BASE"/}"
}

expect() {
    [ "$2" = "$3" ] || die "$1 answered \"$2\", expected \"$3\"."
}

# The form token on a saved page.
token() {
    sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' "$WORK/$1" | head -n 1
}

# What an authenticator app would show now for the setup key on the saved page.
# Only ever piped straight into the form: never printed, stored or an argument.
app_code() {
    php -r '
        require "vendor/autoload.php";
        if (! preg_match("~Setup key</p>\s*<p[^>]*>([A-Z2-7 ]+)</p>~", file_get_contents($argv[1]), $found)) {
            fwrite(STDERR, "No setup key on the page.\n");
            exit(1);
        }
        echo (new PragmaRX\Google2FA\Google2FA)->getCurrentOtp(str_replace(" ", "", $found[1]));
    ' "$WORK/$1"
}

export APP_ENV=ci APP_DEBUG=false APP_URL="$BASE"
export DB_CONNECTION=sqlite DB_DATABASE="$WORK/smoke.sqlite"
export SESSION_DRIVER=file CACHE_STORE=file QUEUE_CONNECTION=sync
export PLATFORM_ADMIN_EMAIL="smoke.admin@example.com"
export DEMO_PASSWORD_PLATFORM_ADMIN="fake-example-smoke-password"

touch "$DB_DATABASE"
php artisan migrate --force --no-interaction
php artisan demo:seed-accounts --no-interaction
php artisan demo:seed-if-empty --no-interaction
php artisan optimize --no-interaction

# Laravel's router looks for index.php in the folder it is started from.
# exception_ignore_args: die() shows the log, and an error in it must not hold the key or the code.
(cd public && exec php -d zend.exception_ignore_args=1 -S "127.0.0.1:$PORT" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >"$WORK/server.log" 2>&1 &
SERVER_PID=$!

for _ in $(seq 1 40); do
    curl -s -o /dev/null "$BASE/up" && break
    sleep 0.25
done

expect "The login page" "$(visit login.html /login)" "200 "
expect "Sign-in" "$(visit out.html /login \
    --data-urlencode "_token=$(token login.html)" \
    --data-urlencode "email=$PLATFORM_ADMIN_EMAIL" \
    --data-urlencode "password=$DEMO_PASSWORD_PLATFORM_ADMIN")" "302 /dashboard"

# With only a password, /admin must not open: it leads to the setup page.
expect "/admin with only a password" "$(visit out.html /admin)" "302 $SETUP_PATH"

# Set it up as a person would: start, read the key, enter the code.
expect "The setup page" "$(visit setup.html "$SETUP_PATH")" "200 "
grep -q 'Set up two-step sign-in</h1>' "$WORK/setup.html" || die "the setup page did not show its heading."
expect "Start setup" "$(visit out.html /user/two-factor-authentication \
    -e "$BASE$SETUP_PATH" --data-urlencode "_token=$(token setup.html)")" "302 $SETUP_PATH"
expect "The page with the setup key" "$(visit setup.html "$SETUP_PATH")" "200 "
expect "/admin before the code" "$(visit out.html /admin)" "302 $SETUP_PATH"
expect "The code" "$(app_code setup.html | visit out.html /user/confirmed-two-factor-authentication \
    -e "$BASE$SETUP_PATH" --data-urlencode "_token=$(token setup.html)" --data-urlencode "code@-")" "302 $SETUP_PATH"
rm -f "$WORK/setup.html"

expect "/admin after two-step sign-in" "$(visit admin.html /admin)" "200 "
grep -q '<h1 class="page-title">Home</h1>' "$WORK/admin.html" || die "/admin did not show the Home heading."

echo "Cached boot smoke passed: a password alone led to two-step setup; with a code, /admin loaded."
