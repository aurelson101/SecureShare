FROM nginx:stable-alpine@sha256:901e593c95dc85f5a729f5765516321366ef4ac401821431d408897e95287d0a
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/routes.conf /etc/nginx/secureshare-routes.conf
COPY public /srv/public
COPY docker/nginx/start.sh /start.sh
RUN chmod 755 /start.sh
USER 101:101
ENTRYPOINT ["/start.sh"]
