#!/usr/bin/env bash
# Run after a deploy has gone green in Elastic Beanstalk. Records the commit
# that deploy.zip was built from as the deployed one, so the next build can
# say whether it includes new database migrations.
# Usage: scripts/mark-deployed.sh [commit]                      (commit, if given, must match the zip)
#        scripts/mark-deployed.sh --rollback <commit> "reason"  (an earlier deployed version is live again)
# History is kept in .deploy-log (not committed).
set -euo pipefail
cd "$(dirname "$0")/.."

die() {
    echo "ERROR: $*" >&2
    echo "Nothing was recorded." >&2
    exit 1
}

full() { git rev-parse --verify --quiet "${1}^{commit}" || die "$1 is not a commit in this repository."; }

log() { printf '%s\t%s\t%s\t%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1" "$2" "$3" >> .deploy-log; }

# Was this commit ever recorded as live? A skip-ci line is only a build.
was_deployed() {
    [ -f .deploy-log ] && awk -F'\t' -v c="$1" '($2 == "deployed" || $2 == "rollback") && $3 == c { found = 1 } END { exit !found }' .deploy-log
}

previous="$(tr -d '[:space:]' < .last-deploy-commit 2>/dev/null || true)"
# A record made before .deploy-log existed counts as deployed: keep it.
keep_previous() {
    if [ -n "$previous" ] && ! was_deployed "$previous"; then
        log deployed "$previous" "recorded before this log"
    fi
}

if [ "${1:-}" = "--rollback" ]; then
    reason="$(printf '%s' "${3:-}" | tr '\t\r\n' '   ' | sed 's/^ *//; s/ *$//')"
    [ "$#" -eq 3 ] && [ -n "$reason" ] || die "Usage: scripts/mark-deployed.sh --rollback <commit> \"reason\""
    commit="$(full "$2")"
    was_deployed "$commit" || [ "$commit" = "$previous" ] || die "$commit was never recorded as deployed, so it can't be a rollback."
    keep_previous
    log rollback "$commit" "$reason"
else
    [ "$#" -le 1 ] || die "Usage: scripts/mark-deployed.sh [commit]"
    built="$(tr -d '[:space:]' < .deploy-zip-commit 2>/dev/null || true)"
    zipped="$(unzip -p deploy.zip .deploy-zip-commit 2>/dev/null | tr -d '[:space:]' || true)"
    [ -n "$zipped" ] || die "No deploy.zip with a recorded commit. Build it with scripts/build-deploy-zip.sh.
       To record that an earlier version is live again, use --rollback."
    [ "$zipped" = "$built" ] || die "deploy.zip was built from $zipped but .deploy-zip-commit says ${built:-nothing}."
    commit="$(full "$zipped")"
    if [ "$#" -eq 1 ]; then
        given="$(full "$1")"
        [ "$given" = "$commit" ] || die "You gave $given but deploy.zip was built from $commit."
    fi
    keep_previous
    log deployed "$commit" ""
fi

echo "$commit" > .last-deploy-commit
echo "Recorded $(git log -1 --format='%h %s' "$commit") as deployed."
