#!/usr/bin/env bash
# Everything CI's Composer job checks: composer.json and its lock file agree,
# the PHP minimum holds, and no locked package has a known security advisory
# (PHP, and the JavaScript the site uses). Run it before each push:
#
#   scripts/check-advisories.sh
#
# Reads composer.json and the two lock files; changes nothing. Needs the
# internet. CI's Composer job runs this same script, and the quick checks as
# steps of their own too. Exits 1 if any check fails. All of them always run,
# so one run shows everything.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

failed=""
unchecked=""

echo "== composer.json is valid and the lock is up to date =="
composer validate --strict || failed="$failed composer.json"

echo ""
echo "== The PHP minimum (composer.json and every locked package) =="
php -r '$c = json_decode(file_get_contents("composer.json"), true);
  $want = "^".($c["config"]["platform"]["php"] ?? "missing");
  if ($c["require"]["php"] !== $want) { fwrite(STDERR, "require.php is {$c["require"]["php"]}, config.platform.php says {$want}\n"); exit(1); }' || failed="$failed PHP-minimum"
composer why-not --locked php "$(composer config platform.php)" || failed="$failed PHP-minimum-packages"

echo ""
echo "== Every locked package runs on this computer's PHP =="
composer check-platform-reqs --lock || failed="$failed platform"

echo ""
echo "== PHP packages (composer.lock) =="
# Any advisory fails, and so does an abandoned package.
composer audit --locked --no-interaction || failed="$failed PHP-advisories"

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
    failed="$failed JavaScript-advisories"
fi

echo ""
if [ -n "$failed" ]; then
    echo "FAILED:$failed. Read the messages above: an advisory needs a package update; anything else, try again." >&2
    exit 1
fi
if [ -n "$unchecked" ]; then
    echo "Everything else passed. JavaScript packages were NOT checked: npm's audit service didn't answer in time."
    exit 0
fi
echo "All checks passed."
