#!/usr/bin/env bash
# Runs one of a few approved artisan commands on the Beanstalk instance, by
# hand, as the web server's user (webapp) with the Beanstalk environment
# properties loaded, the same way scripts/run-scheduler.sh does. Run it as
# root (only root can read the properties):
#
#   sudo /var/app/current/scripts/artisan-as-webapp.sh demo:check-mail-guard
#
# Only the commands in the list below are allowed; anything else is refused
# before PHP starts. Property values are never printed.

APP_DIR="${APP_DIR:-/var/app/current}"
GET_CONFIG="${GET_CONFIG:-/opt/elasticbeanstalk/bin/get-config}"
RUNUSER_PATHS="${RUNUSER_PATHS:-/usr/sbin/runuser /sbin/runuser /usr/bin/runuser /bin/runuser}"
SU_PATHS="${SU_PATHS:-/usr/bin/su /bin/su}"
SUDO_PATHS="${SUDO_PATHS:-/usr/bin/sudo /bin/sudo}"
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin${PATH:+:$PATH}"

ALLOWED="database:check-connection, demo:check-mail-guard, employer-terms:notify, employer-terms:notify --apply, memberships:audit, stripe:check-reversals, stripe:check-refunds, stripe:check-app-refunds, credits:check-mixed, credits:count-locked-out, purchases:check-references, payments:limit-preview, payments:timings, applications:check-unfinished, reports:check, demo:update-emails, demo:update-emails --apply, retention:preview, reviewers:retire, reviewers:retire --apply, reviewers:retire --anonymize, reviewers:retire --anonymize --apply, auth:disable-two-step <email>, auth:disable-two-step <email> --apply, admin:change-email <email> <email>, admin:change-email <email> <email> --apply, districts:add --slug=<slug> --name=<name> --bid-name=<name> --city=<city> --boundary=database/districts/<slug>.geojson --demo|--real [--apply]"

# An email for auth:disable-two-step: letters, digits and . _ % + - only, one @,
# a dotted domain, and no leading - (so it can't be read as an option). None of
# these characters means anything to the shell, so splitting below is safe.
EMAIL_PATTERN='^[A-Za-z0-9][A-Za-z0-9._%+-]*@[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)*\.[A-Za-z]{2,}$'

# districts:add (ADR 0047 step 7): each argument checked on its own. A name, BID
# name or city is letters, digits, spaces and . , - only (2 to 80, starting with
# a letter or digit); the boundary must be database/districts/<the slug>.geojson.
# Each option at most once; every one but --apply required, with exactly one of
# --demo or --real.
NAME_PATTERN='^[A-Za-z0-9][A-Za-z0-9 .,-]{1,79}$'
SLUG_PATTERN='^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$'

districts_add_allowed() {
    local arg slug="" boundary="" name="" bid="" city="" world="" apply=""
    for arg in "$@"; do
        case "$arg" in
            --slug=*) [ -z "$slug" ] && [[ "${arg#--slug=}" =~ $SLUG_PATTERN ]] || return 1; slug="${arg#--slug=}" ;;
            --name=*) [ -z "$name" ] && [[ "${arg#--name=}" =~ $NAME_PATTERN ]] || return 1; name=1 ;;
            --bid-name=*) [ -z "$bid" ] && [[ "${arg#--bid-name=}" =~ $NAME_PATTERN ]] || return 1; bid=1 ;;
            --city=*) [ -z "$city" ] && [[ "${arg#--city=}" =~ $NAME_PATTERN ]] || return 1; city=1 ;;
            --boundary=*) [ -z "$boundary" ] || return 1; boundary="${arg#--boundary=}" ;;
            --demo | --real) [ -z "$world" ] || return 1; world=1 ;;
            --apply) [ -z "$apply" ] || return 1; apply=1 ;;
            *) return 1 ;;
        esac
    done
    [ -n "$slug" ] && [ -n "$name" ] && [ -n "$bid" ] && [ -n "$city" ] && [ -n "$world" ] \
        && [ "$boundary" = "database/districts/$slug.geojson" ]
}

case "$*" in
    # One of these fixed strings, so splitting it into words below is safe.
    "database:check-connection" | "demo:check-mail-guard" | "demo:update-emails" | "demo:update-emails --apply" \
        | "employer-terms:notify" | "employer-terms:notify --apply" \
        | "memberships:audit" | "stripe:check-reversals" | "stripe:check-refunds" \
        | "stripe:check-app-refunds" | "credits:check-mixed" | "credits:count-locked-out" | "purchases:check-references" | "payments:limit-preview" | "payments:timings" \
        | "applications:check-unfinished" | "reports:check" \
        | "retention:preview" | "reviewers:retire" | "reviewers:retire --apply" \
        | "reviewers:retire --anonymize" | "reviewers:retire --anonymize --apply") args=("$@") ;;
    *)
        # Emergency recovery (CLAUDE.md deploy notes): exactly the command, one
        # email, and optionally --apply, as separate arguments.
        if [ "${1:-}" = "auth:disable-two-step" ] && [[ "${2:-}" =~ $EMAIL_PATTERN ]] \
            && { [ $# -eq 2 ] || { [ $# -eq 3 ] && [ "$3" = "--apply" ]; }; }; then
            args=("$@")
        elif [ "${1:-}" = "admin:change-email" ] && [[ "${2:-}" =~ $EMAIL_PATTERN ]] && [[ "${3:-}" =~ $EMAIL_PATTERN ]] \
            && { [ $# -eq 3 ] || { [ $# -eq 4 ] && [ "$4" = "--apply" ]; }; }; then
            # Moving the platform admin login to a real inbox (ADR 0047 step 10): exactly two emails, optionally --apply.
            args=("$@")
        elif [ "${1:-}" = "districts:add" ] && districts_add_allowed "${@:2}"; then
            args=("$@")
        else
            echo "Refused: only these are allowed: $ALLOWED" >&2
            exit 2
        fi
        ;;
esac

first_executable() {
    local candidate
    for candidate in $1; do
        if [ -x "$candidate" ]; then
            echo "$candidate"
            return 0
        fi
    done
    return 1
}

cd "$APP_DIR" || { echo "FAILED: cannot open $APP_DIR." >&2; exit 1; }

properties="$("$GET_CONFIG" environment 2>/dev/null)" || { echo "FAILED: cannot read the Beanstalk environment properties (run it with sudo)." >&2; exit 1; }

# Same export as the predeploy hook. Values are never printed.
eval "$(printf '%s' "$properties" | php -r '
    foreach (json_decode(stream_get_contents(STDIN), true) ?: [] as $name => $value) {
        if (preg_match("/^[A-Za-z_][A-Za-z0-9_]*$/", $name)) {
            echo "export $name=" . escapeshellarg((string) $value) . "\n";
        }
    }
' 2>/dev/null)" 2>/dev/null

# Each keeps the exported environment (-m / -E): Laravel reads its settings from it.
if switcher="$(first_executable "$RUNUSER_PATHS")"; then
    "$switcher" -u webapp -m -- php artisan "${args[@]}" --no-interaction
elif switcher="$(first_executable "$SU_PATHS")"; then
    # su takes one command string: each argument is quoted for the shell (%q), never pasted in raw.
    "$switcher" -m -s /bin/bash -c "exec php artisan $(printf '%q ' "${args[@]}")--no-interaction" webapp
elif switcher="$(first_executable "$SUDO_PATHS")"; then
    "$switcher" -E -u webapp -- php artisan "${args[@]}" --no-interaction
else
    echo "FAILED: cannot switch to the webapp user (no runuser, su or sudo at: $RUNUSER_PATHS $SU_PATHS $SUDO_PATHS). Nothing ran." >&2
    exit 1
fi
