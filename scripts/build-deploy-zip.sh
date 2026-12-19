#!/usr/bin/env bash
# Builds deploy.zip for uploading to AWS Elastic Beanstalk.
# Usage: scripts/build-deploy-zip.sh                              (run from anywhere inside the repo)
#        scripts/build-deploy-zip.sh --skip-ci-check "reason"     (emergency only)
#
# The zip holds exactly the committed HEAD (git archive), less tests/, plus the
# two /version markers. Nothing else from the working folder can get in.
#
# Nothing is built unless: the working tree is clean, HEAD is on origin/main,
# every required CI check for HEAD passed, and the committed public/build is
# what a clean build of HEAD produces. --skip-ci-check skips only the CI check.
set -euo pipefail

# Work from the repo root so paths in the zip start at the app root.
cd "$(dirname "$0")/.."
root="$(pwd -P)"

# The job names in .github/workflows/ci.yml (DeployGateScriptTest checks).
required_checks=(
    "Composer (declared PHP minimum)"
    "Cached boot smoke (general protection)"
    "Tests (SQLite)"
    "Tests (MySQL)"
)

work=""
trap '[ -z "$work" ] || rm -rf "$work"' EXIT

fail() {
    echo "" >&2
    echo "ERROR: $*" >&2
    echo "deploy.zip was NOT built. Fix the problem above and run this script again." >&2
    rm -f "$root/deploy.zip"
    exit 1
}

# An old zip must never be left looking like the result of this run.
rm -f deploy.zip

skip_reason=""
if [ "$#" -gt 0 ]; then
    [ "$1" = "--skip-ci-check" ] || fail "Unknown option: $1
       The only option is: --skip-ci-check \"reason\""
    skip_reason="$(printf '%s' "${2:-}" | tr '\t\r\n' '   ' | sed 's/^ *//; s/ *$//')"
    [ "$#" -eq 2 ] && [ -n "$skip_reason" ] || fail "--skip-ci-check needs one reason, in quotes:
       scripts/build-deploy-zip.sh --skip-ci-check \"why CI can't be waited for\""
fi

# One commit for the whole run, so a commit made meanwhile changes nothing.
commit="$(git rev-parse --verify HEAD)" || fail "This repository has no commit to build."

dirty="$(git status --porcelain --untracked-files=all)" || fail "git status failed."
[ -z "$dirty" ] || fail "The working tree is not clean. Commit (or remove) these first:
$dirty"

remote="$(git ls-remote origin refs/heads/main | cut -f1)" || fail "Couldn't read origin/main. Check your internet connection and GitHub sign-in."
[ -n "$remote" ] || fail "origin has no main branch."
git cat-file -e "${remote}^{commit}" 2>/dev/null || fail "origin/main has commits this copy doesn't have yet. Run: git fetch origin"
git merge-base --is-ancestor "$commit" "$remote" || fail "HEAD ($commit) is not pushed to origin/main.
       Push it, wait for CI to finish, then run this script again."

if [ -z "$skip_reason" ]; then
    command -v gh >/dev/null 2>&1 || fail "The GitHub command line tool (gh) is not installed, so CI can't be checked.
       Install it:  brew install gh     then sign in:  gh auth login"
    gh auth status >/dev/null 2>&1 || fail "gh is not signed in, so CI can't be checked. Run: gh auth login"
    runs="$(gh api --paginate "repos/{owner}/{repo}/commits/$commit/check-runs?per_page=100" \
        --jq '.check_runs[] | [.name, .status, (.conclusion // ""), .app.slug] | @tsv')" \
        || fail "Couldn't read the CI results from GitHub (see the message above).
       Check your connection and run: gh auth status"

    failed=""; pending=""; missing=""
    for check in "${required_checks[@]}"; do
        state="$(awk -F'\t' -v name="$check" '
            $1 == name && $4 == "github-actions" {
                seen = 1
                if ($2 != "completed") pending = 1
                else if ($3 != "success") bad = $3
            }
            END {
                if (bad != "") print "failed " bad
                else if (pending) print "pending"
                else if (seen) print "passed"
                else print "missing"
            }' <<< "$runs")"
        case "$state" in
            passed) ;;
            pending) pending="$pending
         - $check" ;;
            missing) missing="$missing
         - $check" ;;
            *) failed="$failed
         - $check (${state#failed })" ;;
        esac
    done
    [ -z "$failed" ] || fail "CI did not pass for $commit:$failed"
    [ -z "$pending" ] || fail "CI still running for $commit. Wait for:$pending"
    [ -z "$missing" ] || fail "CI has no result for $commit (it may not have started yet):$missing"
    echo "CI passed for $commit."
fi

# --- The stale-build check -------------------------------------------------
# public/build is committed and ships as committed. Build a clean copy of HEAD
# in a temporary folder and compare. The working folder is never rebuilt.
[ -d node_modules ] || fail "node_modules is missing. Run: npm ci"
[ -d vendor ] || fail "vendor is missing (the CSS build reads it). Run: composer install"
php -r '
    $lock = json_decode((string) @file_get_contents("package-lock.json"), true)["packages"] ?? null;
    $have = json_decode((string) @file_get_contents("node_modules/.package-lock.json"), true)["packages"] ?? null;
    if ($lock === null || $have === null) { exit(1); }
    foreach ($lock as $path => $package) {
        if ($path === "") { continue; }
        if (! isset($have[$path])) {
            if (empty($package["optional"]) && empty($package["devOptional"]) && empty($package["peer"])) { exit(1); }
        } elseif (($have[$path]["version"] ?? null) !== ($package["version"] ?? null)) {
            exit(1);
        }
    }
    foreach ($have as $path => $package) {
        if ($path !== "" && ! isset($lock[$path])) { exit(1); }
    }
' || fail "node_modules doesn't match package-lock.json. Run: npm ci"

echo "Building a clean copy of HEAD to check the committed front-end files..."
work="$(mktemp -d "${TMPDIR:-/tmp}/lg-deploy.XXXXXX")"
work="$(cd "$work" && pwd -P)"
mkdir "$work/src" "$work/committed"
git archive "$commit" | tar -x -C "$work/src"
[ -d "$work/src/public/build" ] || fail "public/build is not committed."
mv "$work/src/public/build" "$work/committed/build"
# A real copy: through a link, Vite writes this computer's paths into the manifest.
cp -R node_modules "$work/src/node_modules"
ln -s "$root/vendor" "$work/src/vendor"
(cd "$work/src" && npm run build) || fail "The front-end build failed (see the message above)."

# The manifest, both entry points, the font files, and that every file the
# manifest lists really exists.
(cd "$work/src" && php -r '
    $manifest = json_decode((string) @file_get_contents("public/build/manifest.json"), true);
    if (! is_array($manifest)) { fwrite(STDERR, "public/build/manifest.json is missing or not valid JSON\n"); exit(1); }
    $files = [];
    foreach (["resources/css/app.css", "resources/js/app.js"] as $entry) {
        if (empty($manifest[$entry]["file"])) { fwrite(STDERR, "manifest has no entry for $entry\n"); exit(1); }
    }
    foreach ($manifest as $chunk) {
        $files[] = $chunk["file"];
        foreach ($chunk["assets"] ?? [] as $asset) { $files[] = $asset; }
        foreach ($chunk["css"] ?? [] as $css) { $files[] = $css; }
    }
    // The self-hosted fonts imported in resources/css/app.css (ADR 0038).
    foreach (["public-sans-latin-wght-normal", "overpass-mono-latin-wght-normal"] as $font) {
        if (! preg_grep("/\/$font-[^\/]+\.woff2$/", $files)) { fwrite(STDERR, "self-hosted font $font.woff2 is not in the build\n"); exit(1); }
    }
    foreach (array_unique($files) as $file) {
        if (! is_file("public/build/$file")) { fwrite(STDERR, "manifest lists public/build/$file but it does not exist\n"); exit(1); }
    }
') || fail "The front-end build is incomplete (see the message above)."

differences="$(diff -rq "$work/committed/build" "$work/src/public/build" 2>&1)" || fail "The committed public/build is out of date: a clean build of HEAD differs.
${differences//$work\//}

       Run these, then commit public/build, push and wait for CI:
         php artisan view:clear     (compiled views on this computer change the CSS)
         rm -rf public/build        (so does the previous build)
         npm ci
         npm run build"

# --- The zip ----------------------------------------------------------------
# Markers for /version and mark-deployed.sh. The time is when this zip was
# built, not when it was uploaded.
echo "$commit" > .deploy-zip-commit
date -u +%Y-%m-%dT%H:%M:%SZ > .deploy-zip-time

echo "Creating deploy.zip from $commit..."
git archive --format=zip -o deploy.zip "$commit" -- . ':(exclude)tests' || fail "git archive failed."
zip -q deploy.zip .deploy-zip-commit .deploy-zip-time || fail "Couldn't add the version markers."

# Check the zip itself: exactly the commit's files (less tests/) and the markers.
echo "Checking deploy.zip..."
contents="$(unzip -Z1 deploy.zip | grep -v '/$' | LC_ALL=C sort)"
expected="$( { git -c core.quotePath=false ls-tree -r --name-only "$commit" | grep -v '^tests/'; printf '%s\n' .deploy-zip-commit .deploy-zip-time; } | LC_ALL=C sort)"
[ "$contents" = "$expected" ] || fail "deploy.zip does not hold exactly the committed files (< commit, > zip):
$(diff <(echo "$expected") <(echo "$contents") || true)"

forbidden="$(grep -E '^(public/hot|\.env|storage/app/fraud-eval-cache/.+)$|^\.env\..*|\.(pem|key)$|\.sqlite[^/]*$' <<< "$contents" | grep -vx '.env.example' || true)"
[ -z "$forbidden" ] || fail "The commit holds files that must never ship:
$forbidden"

if [ -n "$skip_reason" ]; then
    printf '%s\tskip-ci\t%s\t%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$commit" "$skip_reason" >> .deploy-log
    echo ""
    echo "!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!"
    echo "!! WARNING: CI WAS NOT CHECKED. This code may be broken."
    echo "!! Commit: $commit"
    echo "!! Reason: $skip_reason"
    echo "!! Recorded in .deploy-log."
    echo "!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!"
fi

echo ""
echo "Front-end files in deploy.zip:"
grep '^public/build/.' <<< "$contents" | sed 's/^/  /'
echo ""
echo "Done: $(du -h deploy.zip | cut -f1) deploy.zip"
echo "Upload it in the Elastic Beanstalk console (Upload and deploy)."

# Reminder only, never blocks the build: does this deploy include database
# migrations since the last deployed commit? If so, take an RDS snapshot first.
set +e
migrations="$(scripts/deploy-migrations.sh)"
migration_check=$?
set -e

if [ -t 1 ]; then bold=$'\033[1;30;43m'; reset=$'\033[0m'; else bold=''; reset=''; fi
echo ""
if [ "$migration_check" -eq 3 ]; then
    echo "${bold} No deployed commit is recorded, so this can't tell whether there are new migrations. ${reset}"
    echo "${bold} To be safe, take an RDS snapshot before uploading.                                     ${reset}"
    echo "After a successful deploy, run: scripts/mark-deployed.sh"
elif [ -n "$migrations" ]; then
    echo "${bold}=====================================================================${reset}"
    echo "${bold} This deploy includes database migrations:                           ${reset}"
    while IFS= read -r file; do echo "${bold}   ${file}${reset}"; done <<< "$migrations"
    echo "${bold} Take an RDS snapshot before uploading.                              ${reset}"
    echo "${bold}=====================================================================${reset}"
    echo "After a successful deploy, run: scripts/mark-deployed.sh"
else
    echo "No migrations in this deploy."
    echo "After a successful deploy, run: scripts/mark-deployed.sh"
fi
