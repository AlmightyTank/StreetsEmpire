# Local development only. Verify registry digests and audit dependencies before release.
FROM composer:2 AS composer
FROM php:8.5.13-fpm-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libpq-dev libonig-dev libxml2-dev libzip-dev \
    && docker-php-ext-install pdo_pgsql mbstring dom xml xmlwriter zip bcmath \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1
CMD ["php-fpm"]
