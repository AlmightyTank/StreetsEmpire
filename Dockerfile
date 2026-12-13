# Local development only. Verify registry digests and audit dependencies before release.
FROM composer:2@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer
FROM php:8.5.13-fpm-bookworm@sha256:b339335d5afbf13a15433bfb93fc3030942c7f922b512fe4dd2341854c825daa
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libpq-dev libzip-dev \
    && docker-php-ext-install pdo_pgsql zip bcmath \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1
CMD ["php-fpm"]
