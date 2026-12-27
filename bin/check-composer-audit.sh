#!/usr/bin/env bash
#
# Stops the build when an installed PHP package has a known security problem of
# high or critical severity. Lower severities are listed and do not stop it.
#
# Usage: bin/check-composer-audit.sh [composer audit options]
#        bin/check-composer-audit.sh --report file.json   (read a saved report)

set -euo pipefail

if [ "${1:-}" = "--report" ]; then
    report=$(cat "$2")
else
    # The exit code of composer only says that something was found.
    report=$(composer audit --format=json "$@" || true)
fi

# Advisories are grouped by package: {"advisories": {"vendor/package": [{...}]}}.
# Composer writes an empty list when it finds nothing. The problems that
# composer.json excuses are in "ignored-advisories" and count too, so a problem
# that becomes serious later still stops the build. An answer that cannot be
# read stops the build, because it does not prove that the packages are safe.
unreadable() {
    echo "::error::The answer of composer audit could not be read."
    exit 2
}

if ! rows=$(jq -er '
    if has("advisories") then [.advisories, (."ignored-advisories" // {})] else error("no advisories key") end
    | [.[] | .[] | .[]]
    | sort_by(.packageName)
    | (map(select(.severity == "critical" or .severity == "high")) | length | tostring),
      (.[] | "\(.severity // "unknown")\t\(.packageName)\t\(.title)\t\(.link // "")")
' <<< "$report"); then
    unreadable
fi

serious=$(head -n 1 <<< "$rows")
[[ "$serious" =~ ^[0-9]+$ ]] || unreadable
tail -n +2 <<< "$rows"

if [ "$serious" -gt 0 ]; then
    echo "::error::Found $serious security problems of high or critical severity in PHP packages."
    exit 1
fi

echo "No security problems of high or critical severity in PHP packages."
