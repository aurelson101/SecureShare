#!/bin/sh
set -eu
cd /opt/secureshare
trap 'docker compose run --rm --no-deps worker php scripts/console.php certificate-alert || true' EXIT
# Select DNS-01 in the initial certificate command if OVH credentials are configured.
docker compose --profile tls run --rm certbot renew --non-interactive --quiet
set -- /opt/secureshare/certs/live/*/fullchain.pem
[ "$#" -eq 1 ]
cp -- "$1" /opt/secureshare/certs/public.pem
chmod 444 /opt/secureshare/certs/public.pem
nginx -t
systemctl reload nginx
trap - EXIT
