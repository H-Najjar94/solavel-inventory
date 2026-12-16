#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

for cache_file in bootstrap/cache/packages.php bootstrap/cache/services.php; do
    test -f "$cache_file"
    test ! -w "$cache_file" || test "$(stat -c '%A' "$cache_file" | cut -c10)" = "-"
    if [ "$(id -u)" -eq 0 ]; then
        runuser -u www-data -- test -r "$cache_file"
    else
        # Non-root deployment operators cannot switch identities.  Require a
        # read bit for the worker's supplementary-group/other access path;
        # root deployment runs the stronger identity-specific check above.
        test "$(stat -c '%A' "$cache_file" | cut -c8)" = "r"
    fi
done

# The health check reports critical when the web worker cannot write here, so a
# release with the wrong owner or group must never be activated.
if [ "$(id -u)" -eq 0 ]; then
    runuser -u www-data -- test -w bootstrap/cache || { echo "bootstrap/cache is not writable by www-data." >&2; exit 1; }
else
    cache_group=$(stat -c '%G' bootstrap/cache)
    test "$(stat -c '%A' bootstrap/cache | cut -c6)" = "w" && id -nG www-data | tr ' ' '\n' | grep -qxF "$cache_group" || {
        echo "bootstrap/cache must be group-writable by a www-data group (found: $cache_group; run: chgrp -R sharedgroup bootstrap/cache)." >&2
        exit 1
    }
fi

php artisan tinker --execute='if (! app()->bound("view")) { throw new RuntimeException("view service is not bound"); }' >/dev/null
echo "Runtime cache permissions and view binding are valid."
