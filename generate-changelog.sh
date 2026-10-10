#!/bin/sh
# Regenerates CHANGELOG.md from the Conventional Commits of the current branch, newest first.
set -eu

cd "$(git rev-parse --show-toplevel)"

# Written to a variable first, so a failing "git log" leaves the old file untouched.
# Each commit starts with its date on a line marked by the \001 byte.
log=$(git log --extended-regexp --grep='^[a-z]+(\([^)]+\))?!?: ' \
    --format='%x01%as%n### %s%n%n%b')

{
    echo '# Changelog'
    echo
    # One heading per date, shared by that day's commits.
    printf '%s\n' "$log" | awk '
        /^\001/ { date = substr($0, 2); if (date != last) { print "## " date "\n"; last = date }; next }
        { print }'
} | cat -s > CHANGELOG.md
