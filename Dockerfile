# Local development only. Base images are pinned; security updates are applied on top at build time.
# Refresh those updates with: docker compose build --no-cache
FROM composer:2@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer

FROM php:8.5.13-fpm-alpine@sha256:44e6e071a3462296c66f2ccb1f6fa05a4c089c303ecf69fd43ad0169e111c2ad AS extensions
RUN apk upgrade --no-cache \
    && apk add --no-cache $PHPIZE_DEPS postgresql-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql zip bcmath

# Compilers and headers stay in the stage above.
FROM php:8.5.13-fpm-alpine@sha256:44e6e071a3462296c66f2ccb1f6fa05a4c089c303ecf69fd43ad0169e111c2ad AS app
RUN apk upgrade --no-cache \
    && apk add --no-cache git unzip libpq libzip \
    && rm -rf /usr/local/include/php /usr/src/php.tar.xz /usr/src/php.tar.xz.asc
COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1
CMD ["php-fpm"]

FROM postgres:18.7-alpine@sha256:8b91ad9fee480dd9c050dd82285299bd6922db2a7cf19afb00fdb936ec561ce5 AS db
# gosu is only needed to step down from root, so start as postgres and drop it.
RUN apk upgrade --no-cache && rm /usr/local/bin/gosu
# PostgreSQL's own locale sorts the same on every operating system.
ENV POSTGRES_INITDB_ARGS="--locale-provider=builtin --builtin-locale=C.UTF-8"
USER postgres

FROM nginx:stable-alpine@sha256:f0727776f9401cbf050049551a438f4a5343b007220b14c9432af54a0bb9a849 AS web
RUN apk upgrade --no-cache
