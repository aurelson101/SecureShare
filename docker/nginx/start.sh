#!/bin/sh
set -eu
mkdir -p /tmp/client_temp /tmp/proxy_temp /tmp/fastcgi_temp /tmp/uwsgi_temp /tmp/scgi_temp
mode=${TLS_MODE:-shared}
domain=${TLS_DOMAIN:-share.example.com}
case "$domain" in ''|*[!a-zA-Z0-9.-]*) echo 'Invalid TLS_DOMAIN' >&2; exit 1;; esac
render() {
 if [ "$mode" != standalone ]; then
  printf 'server { listen 8080; absolute_redirect off; include /etc/nginx/secureshare-routes.conf; }\n' > /tmp/servers.conf.next
 else
  if [ -r "/certs/live/$domain/fullchain.pem" ] && [ -r "/certs/live/$domain/privkey.pem" ]; then
   redirect="return 301 https://$domain\$request_uri;"
  else
   redirect='return 503;'
  fi
  cat > /tmp/servers.conf.next <<EOF
server {
 listen 8080;
 absolute_redirect off;
 location ^~ /.well-known/acme-challenge/ { root /acme; }
 location = /health {
  allow 127.0.0.1; deny all;
  include /etc/nginx/fastcgi_params;
  fastcgi_param SCRIPT_FILENAME /srv/public/index.php;
  fastcgi_param HTTP_X_AUTH_REQUEST_USER '';
  fastcgi_param HTTP_X_AUTH_REQUEST_EMAIL '';
  fastcgi_pass php;
 }
 location / { $redirect }
}
EOF
  if [ -r "/certs/live/$domain/fullchain.pem" ] && [ -r "/certs/live/$domain/privkey.pem" ]; then
   cat >> /tmp/servers.conf.next <<EOF
server {
 listen 8443 ssl;
 server_name $domain;
 absolute_redirect off;
 ssl_certificate /certs/live/$domain/fullchain.pem;
 ssl_certificate_key /certs/live/$domain/privkey.pem;
 ssl_protocols TLSv1.2 TLSv1.3;
 add_header Strict-Transport-Security 'max-age=31536000' always;
 include /etc/nginx/secureshare-routes.conf;
}
EOF
  fi
 fi
 mv /tmp/servers.conf.next /tmp/servers.conf
}
render
(
 fingerprint='initial'
 while sleep 30; do
  if [ "$mode" = standalone ] && [ -r "/certs/live/$domain/fullchain.pem" ]; then
   current=$(sha256sum "/certs/live/$domain/fullchain.pem" | cut -d ' ' -f 1)
   if [ "$current" != "$fingerprint" ]; then
    cp /tmp/servers.conf /tmp/servers.previous
    render
    if nginx -t; then nginx -s reload; fingerprint=$current; else mv /tmp/servers.previous /tmp/servers.conf; fi
   fi
  fi
  if [ -f /logs/access.log ] && [ "$(wc -c < /logs/access.log)" -gt 10485760 ]; then
   rm -f /logs/access.log.4
   for n in 3 2 1; do [ ! -f /logs/access.log.$n ] || mv /logs/access.log.$n /logs/access.log.$((n+1)); done
   mv /logs/access.log /logs/access.log.1
   nginx -s reopen
  fi
 done
) &
exec nginx -g 'daemon off;'
