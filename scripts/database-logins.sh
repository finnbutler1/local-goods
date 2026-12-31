#!/usr/bin/env bash
# Makes, tests, locks and unlocks the two database logins (ADR 0064), by hand
# on the Beanstalk instance, as root (only root can read the settings):
#
#   sudo /var/app/current/scripts/database-logins.sh create
#   sudo /var/app/current/scripts/database-logins.sh test
#   sudo /var/app/current/scripts/database-logins.sh lock
#   sudo /var/app/current/scripts/database-logins.sh unlock
#
# Passwords are typed at a hidden prompt: they are never an argument, never
# printed and never in the shell's history. docs/runbooks/database-logins.md
# has the steps.
cd "$(dirname "${BASH_SOURCE[0]}")/.." || exit 1

# If you press Ctrl-C at a hidden prompt, the screen must show typing again.
if [ -t 0 ]; then
    screen="$(stty -g)"
    trap 'stty "$screen"' EXIT
    trap 'exit 130' INT TERM
fi
php scripts/database-logins.php "$@"
