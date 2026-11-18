#!/bin/sh
set -eu
while :; do
 certbot renew --non-interactive --quiet --deploy-hook '/bin/sh /hooks/certificate-permissions.sh' || echo 'ACME renewal failed; retry scheduled' >&2
 sleep 43200
done
