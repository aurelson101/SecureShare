#!/bin/sh
set -eu
# The Certbot container runs as root:101, allowing group changes without capabilities.
chmod 755 /etc/letsencrypt
for base in /etc/letsencrypt/live /etc/letsencrypt/archive; do
 [ ! -d "$base" ] || chgrp -R 101 "$base"
 [ ! -d "$base" ] || find "$base" -type d -exec chmod 750 '{}' ';'
 [ ! -d "$base" ] || find "$base" -type f -name '*.pem' -exec chmod 640 '{}' ';'
done
set -- /etc/letsencrypt/live/*/fullchain.pem
[ "$#" -eq 1 ]
cp -- "$1" /etc/letsencrypt/public.pem
chmod 444 /etc/letsencrypt/public.pem
