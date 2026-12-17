# syntax=docker/dockerfile:1
# Docker phase (odd/tasks/docker-phase.md, ADR 0008). Official images, pinned by tag and digest
# (docs/docker-phase.md). Two runtime targets share one vendor stage:
#   octane (default): Laravel Octane on FrankenPHP (worker mode), non-root, port 8080
#   fpm:              PHP-FPM for the D4 bench behind nginx (deploy/nginx/default.conf), port 9000
ARG COMPOSER_IMAGE=composer:2.11.4@sha256:513292111b748cce9a7a781a50a2a8d8cdffbb7d846d8c9434fa6ef43068e818
ARG FRANKENPHP_IMAGE=dunglas/frankenphp:1.14.2-php8.4-alpine@sha256:31081c3d0c628a22b6cb50a9ec1424aa9e8087d2079a680fc3c214dc7893634a
ARG FPM_IMAGE=php:8.4.29-fpm-alpine3.25@sha256:59e30273cbfe476a1f9aa44a99f5ea7f4b121d1fb5879dad4d0440d331692e58

FROM ${COMPOSER_IMAGE} AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress \
      --ignore-platform-req=ext-* \
 && rm -rf /root/.composer/cache /tmp/*
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts --no-interaction \
 && chmod 0755 deploy/docker-entrypoint.sh \
 && cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/frankenphp-worker.php

FROM ${FRANKENPHP_IMAGE} AS octane
# Alpine (E006: the bookworm bases carried 197 High/Critical, 182 without a fix). apk upgrade pulls
# the fixed packages published after the base was built.
RUN apk upgrade --no-cache \
 && install-php-extensions pdo_mysql pcntl \
 && apk add --no-cache --virtual .cap libcap-utils \
 && setcap -r /usr/local/bin/frankenphp \
 && apk del .cap \
 && addgroup -g 10001 aforo && adduser -D -H -u 10001 -G aforo -s /sbin/nologin aforo \
 && mkdir -p /config/caddy /data/caddy \
 && chown -R aforo:aforo /config/caddy /data/caddy
COPY deploy/php/zz-aforo.ini $PHP_INI_DIR/conf.d/zz-aforo.ini
WORKDIR /app
COPY --from=vendor /app /app
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr AFORO_ADDR=0.0.0.0 AFORO_PORT=8080 \
    XDG_CONFIG_HOME=/config XDG_DATA_HOME=/data
USER aforo
EXPOSE 8080
HEALTHCHECK --interval=5s --timeout=3s --retries=20 CMD ["php", "-r", "exit(@file_get_contents('http://127.0.0.1:8080/healthz') === false ? 1 : 0);"]
ENTRYPOINT ["/app/deploy/docker-entrypoint.sh"]
CMD ["php", "artisan", "octane:frankenphp", "--host=0.0.0.0", "--port=8080", "--workers=4", "--max-requests=10000"]

FROM ${FPM_IMAGE} AS fpm
RUN apk upgrade --no-cache && docker-php-ext-install pdo_mysql opcache
COPY deploy/php/zz-aforo.ini $PHP_INI_DIR/conf.d/zz-aforo.ini
COPY deploy/php/zz-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-aforo.conf
WORKDIR /app
COPY --from=vendor /app /app
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr AFORO_ADDR=0.0.0.0
USER www-data
EXPOSE 9000
ENTRYPOINT ["/app/deploy/docker-entrypoint.sh"]
CMD ["php-fpm", "--nodaemonize"]
