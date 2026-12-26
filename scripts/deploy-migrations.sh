#!/usr/bin/env bash
# Lists migration files added, changed or removed since the last deployed
# commit (recorded in .last-deploy-commit by scripts/mark-deployed.sh), one
# per line, including uncommitted ones. (deploy.zip itself is built from the
# commit, and only from a clean tree.) Prints nothing when there are none.
# Usage: scripts/deploy-migrations.sh [since] [until]   (since defaults to .last-deploy-commit;
#        with until, compares the two commits and leaves out uncommitted files)
# Exit codes: 0 = checked (list may be empty), 3 = no deployed commit known, else the check failed.
set -euo pipefail
cd "$(dirname "$0")/.."

base="${1:-$(cat .last-deploy-commit 2>/dev/null || true)}"
base="$(printf '%s' "$base" | tr -d '[:space:]')"

if [ -z "$base" ] || ! git cat-file -e "${base}^{commit}" 2>/dev/null; then
    exit 3
fi

if [ -n "${2:-}" ]; then
    git diff --name-only "$base" "$2" -- database/migrations | sort -u
    exit
fi

{
    git diff --name-only "$base" -- database/migrations
    git ls-files --others --exclude-standard -- database/migrations
} | sort -u
