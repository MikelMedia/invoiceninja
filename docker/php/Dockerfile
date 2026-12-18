# syntax=docker/dockerfile:1.7

FROM php:8.4-fpm-bookworm AS base

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        curl \
        mariadb-client \
    && rm -rf /var/lib/apt/lists/*

RUN install-php-extensions \
        bcmath \
        exif \
        gd \
        gmp \
        intl \
        opcache \
        pcntl \
        pdo_mysql \
        redis \
        soap \
        zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-invoiceninja.ini
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/99-opcache.ini
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /var/www/app
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]

FROM node:22-bookworm-slim AS prod-assets
WORKDIR /var/www/app
COPY package.json package-lock.json vite.config.ts tailwind.config.cjs postcss.config.cjs ./
COPY resources ./resources
COPY public ./public
RUN npm ci && npm run build

FROM base AS prod
ENV APP_ENV=production \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1

RUN sed -i 's/opcache.validate_timestamps = 1/opcache.validate_timestamps = 0/' \
        /usr/local/etc/php/conf.d/99-opcache.ini

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

COPY . .
COPY --from=prod-assets /var/www/app/public/build ./public/build

RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache public/storage \
    && composer dump-autoload --optimize --no-dev \
    && cp -a /var/www/app/public /var/www/public-dist \
    && rm -rf /var/www/public-dist/storage \
    && chown -R www-data:www-data /var/www/app/storage /var/www/app/bootstrap/cache /var/www/app/public/storage
