#!/bin/sh
set -eu
cd /opt/secureshare
container=$(docker compose -f compose.yaml ps -q worker)
[ -n "$container" ] || status=missing
if [ -n "$container" ]; then status=$(docker inspect --format '{{.State.Health.Status}}' "$container"); fi
case "$status" in healthy|starting) exit 0;; esac
docker compose -f compose.yaml run --rm --no-deps worker php scripts/console.php worker-alert
