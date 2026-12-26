#!/usr/bin/env bash
# Looks for known security advisories in the locked PHP packages and in the
# JavaScript packages the site uses. Run it before each push:
#
#   scripts/check-advisories.sh
#
# Reads composer.lock and package-lock.json only; changes nothing. Needs the
# internet. CI's Composer job runs this same script. Exits 1 if either audit
# fails. Both always run, so one run shows everything.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

failed=""
unchecked=""

echo "== PHP packages (composer.lock) =="
# Any advisory fails, and so does an abandoned package.
composer audit --locked --no-interaction || failed="$failed PHP"

echo ""
echo "== JavaScript packages the site uses (package-lock.json) =="
# "high" or above fails. Dev-only packages are not checked. npm's audit service
# has hung before, so after two minutes this only warns. (perl's alarm, because
# macOS has no timeout command; 142 = stopped by that alarm.)
perl -e 'alarm shift; exec @ARGV or exit 127' "${NPM_AUDIT_SECONDS:-120}" \
    npm audit --package-lock-only --omit=dev --audit-level=high
code=$?
if [ "$code" -eq 142 ]; then
    unchecked=1
    [ "${GITHUB_ACTIONS:-}" != "true" ] || echo "::warning::npm audit did not answer in time; skipped."
elif [ "$code" -ne 0 ]; then
    failed="$failed JavaScript"
fi

echo ""
if [ -n "$failed" ]; then
    echo "FAILED:$failed. Read the messages above: an advisory needs a package update; anything else, try again." >&2
    exit 1
fi
if [ -n "$unchecked" ]; then
    echo "PHP packages passed. JavaScript packages were NOT checked: npm's audit service didn't answer in time."
    exit 0
fi
echo "Both audits passed."
