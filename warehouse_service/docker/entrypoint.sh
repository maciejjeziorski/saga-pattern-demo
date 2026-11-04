#!/bin/sh
# Prepares a fresh clone (dependencies), then runs the command.
set -e

# The service and its worker share this directory; only one of them prepares it at a time.
exec 9< composer.json
flock 9

stamp=vendor/.composer-lock.sha256
if ! sha256sum -c -s "$stamp" 2>/dev/null; then
    composer install --no-interaction --no-progress
    sha256sum composer.lock > "$stamp"
fi

exec 9<&-
exec "$@"
