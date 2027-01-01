# syntax=docker/dockerfile:1
# Production image of the API. The same image runs PHP-FPM, the queue worker, the scheduler and the migrations.
# Build it from the backend folder: docker build -f docker/production/Dockerfile -t sbs-api .

ARG PHP_VERSION=8.5

# ---------- PHP with the extensions that the application needs ----------
FROM php:${PHP_VERSION}-fpm-alpine AS base

# fcgi: the health check talks to PHP-FPM directly. tini: passes stop signals on and removes dead processes.
# apk upgrade: security fixes that are newer than the base image
RUN apk upgrade --no-cache && apk add --no-cache fcgi tini icu-libs icu-data-full libpq libpng libjpeg-turbo libwebp libzip oniguruma \
    && apk add --no-cache --virtual .build $PHPIZE_DEPS icu-dev postgresql-dev libpng-dev libjpeg-turbo-dev libwebp-dev libzip-dev oniguruma-dev linux-headers \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" bcmath gd intl pcntl pdo_pgsql zip \
    && apk del .build \
    && rm -rf /tmp/* /usr/src/php.tar.xz*

WORKDIR /var/www/html

# ---------- Composer packages, without development packages ----------
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts && php artisan package:discover --ansi \
    && chmod -R go-w .

# ---------- Tests: the same PHP, with Composer and development packages (used by CI) ----------
FROM base AS test
RUN apk add --no-cache bash git
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer

# ---------- The image that runs on the server ----------
FROM base AS production

COPY docker/production/php.ini "$PHP_INI_DIR/conf.d/zz-sbs.ini"
COPY docker/production/php-fpm.conf /usr/local/etc/php-fpm.d/zz-sbs.conf
COPY --chmod=755 docker/production/entrypoint.sh /usr/local/bin/sbs-entrypoint
COPY --chmod=755 docker/production/healthcheck.sh /usr/local/bin/sbs-healthcheck
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# The code belongs to root, so the running application cannot change it. Only storage/ and bootstrap/cache/ are writable.
# The PHP image makes this folder writable for everybody, and some Composer packages do the same: the last line checks it.
COPY --from=vendor /var/www/html /var/www/html
RUN rm -rf tests docker docs .github phpunit*.xml \
    && mkdir -p storage/app/public storage/app/private storage/logs bootstrap/cache \
        storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && ln -sfn /var/www/html/storage/app/public public/storage \
    && chown root:root . && chmod 755 . \
    && chown -R www-data:www-data storage bootstrap/cache \
    && test -z "$(find . ! -type l \( -perm -0002 -o ! -user root \) ! -path './storage*' ! -path './bootstrap/cache*')"

# Given by docker/release/build.sh, so that everybody can see which code is inside
ARG VERSION=dev REVISION=unknown
LABEL org.opencontainers.image.title="Angkor Mart backend (Laravel, PHP-FPM)" \
      org.opencontainers.image.version="$VERSION" \
      org.opencontainers.image.revision="$REVISION"

USER www-data
ENV APP_ENV=production APP_DEBUG=false
STOPSIGNAL SIGTERM
EXPOSE 9000
ENTRYPOINT ["/sbin/tini", "--", "sbs-entrypoint"]
CMD ["web"]
