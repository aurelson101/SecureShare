#!/bin/sh
# Runs the PHP backend suite inside the application image (build it first: docker compose build app).
set -eu
cd "$(dirname "$0")/.."
docker run --rm -v "$PWD":/src:ro --tmpfs /tmp:exec,mode=1777 \
  -e APP_ENV=test -e DATA_DIR=/tmp/t -e APP_KEY_FILE=/tmp/key -e ADMIN_GROUP_ID=test-admin \
  --entrypoint sh secureshare-app:1.0.0 \
  -c 'mkdir -p /tmp/t && head -c 32 /dev/urandom | od -An -tx1 | tr -d " \n" > /tmp/key && cd /src && php tests/run.php'
