#!/bin/sh
# Rotate the application key (APP_KEY).
#
# What it does, in this order:
#   1. stops the web app and the worker (a few seconds of downtime),
#   2. takes a verified full backup,
#   3. generates a new key and re-seals everything protected by the old one
#      (queued e-mails, reminders, deposit recovery tokens) and re-chains the audit trail,
#   4. swaps secrets/app_key and restarts the stack.
# CSRF tokens signed with the old key simply expire; users keep their links and sessions.
# The previous key is kept as secrets/app_key.old-<date>: delete it once you have verified the stack.
#
# Usage:  COMPOSE="docker compose" ./scripts/rotate-key.sh
#         (add "-f compose.yaml -f compose.offline.yaml" etc. to COMPOSE if you use overrides)
set -eu
cd "$(dirname "$0")/.."
COMPOSE="${COMPOSE:-docker compose}"
[ -s secrets/app_key ] || { echo "secrets/app_key is missing" >&2; exit 1; }
umask 077
stamp=$(date +%Y%m%d-%H%M%S)
new=secrets/app_key.new
openssl rand -hex 32 > "$new"
chown "$(stat -c %u:%g secrets/app_key)" "$new" 2>/dev/null || true
restart() { $COMPOSE up -d app worker nginx >/dev/null 2>&1 || true; }
trap 'rm -f "$new"; restart' EXIT
$COMPOSE stop app worker >/dev/null
$COMPOSE run --rm --no-deps worker php scripts/console.php backup >/dev/null
$COMPOSE run --rm --no-deps -v "$PWD/$new:/run/secrets/app_key_new:ro" worker \
  php scripts/console.php rotate-key --old-file /run/secrets/app_key --new-file /run/secrets/app_key_new
cp -p secrets/app_key "secrets/app_key.old-$stamp"
mv "$new" secrets/app_key
trap restart EXIT
$COMPOSE up -d --force-recreate app worker nginx
echo "APP_KEY rotated. Previous key kept in secrets/app_key.old-$stamp (delete it after checking the service)."
