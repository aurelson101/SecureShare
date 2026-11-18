FROM php:8.5.12-fpm-alpine3.24@sha256:951fb5b1780219b81d5daffa4cebef8e0077c537f3893d9790a5dfcd66ca334d
RUN apk add --no-cache sqlite tzdata curl && addgroup -g 10001 -S share && adduser -S -D -u 10001 -G share share \
 && php -r 'foreach (["pdo_sqlite","sqlite3","curl","openssl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR,"Missing extension: ".$e); exit(1); } }'
WORKDIR /srv
COPY --chown=root:root app app
COPY --chown=root:root public public
COPY --chown=root:root templates templates
COPY --chown=root:root database database
COPY --chown=root:root scripts scripts
COPY --chown=root:root tests tests
COPY docker/php/php.ini /usr/local/etc/php/conf.d/production.ini
RUN sed -i '/^user =/d; /^group =/d' /usr/local/etc/php-fpm.d/www.conf \
 && printf '\n[www]\nclear_env = no\npm = ondemand\npm.max_children = 6\npm.process_idle_timeout = 15s\npm.max_requests = 300\nrequest_terminate_timeout = 65s\ncatch_workers_output = yes\n' >> /usr/local/etc/php-fpm.d/www.conf
USER 10001:10001
CMD ["php-fpm", "-F"]
