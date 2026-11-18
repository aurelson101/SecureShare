#!/bin/sh
set -eu
[ "$(id -u)" = 0 ] || { echo 'Run from the application directory as root.' >&2; exit 1; }
[ -f compose.yaml ] || exit 1
umask 077
mkdir -p secrets storage logs certs acme
chmod 700 secrets storage logs
chmod 755 certs acme
chown 10001:10001 storage
chown 101:101 logs
[ -e .env ] || cp .env.example .env
chmod 600 .env
[ -e secrets/app_key ] || openssl rand -hex 32 > secrets/app_key
[ -e secrets/oauth_cookie ] || openssl rand 32 > secrets/oauth_cookie
# Placeholders keep optional Graph/OVH Compose mounts valid; they are not credentials.
for name in entra_secret graph_certificate.pem graph_private_key.pem ovh.ini; do
 [ -e "secrets/$name" ] || : > "secrets/$name"
done
chown 10001:10001 secrets/app_key secrets/graph_certificate.pem secrets/graph_private_key.pem
chown 65532:65532 secrets/entra_secret secrets/oauth_cookie
chmod 400 secrets/*
echo 'Runtime directories prepared. Configure .env and the Entra secret before starting.'
