# Frontend assets are built independently so Node is not part of the runtime image.
FROM node:22-bookworm-slim AS frontend-build
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
RUN npm run build

# PHP 8.4's current patch release satisfies the lockfile's PHP >=8.4.1 packages.
FROM php:8.4-fpm-bookworm AS php-base

FROM php-base AS app-build
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        $PHPIZE_DEPS \
        libcurl4-openssl-dev \
        libonig-dev \
        libxml2-dev \
        libzip-dev \
    && docker-php-ext-install -j"$(nproc)" curl exif mbstring pcntl pdo_mysql zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --no-progress \
    --optimize-autoloader \
    --no-scripts

COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts \
    && php artisan package:discover --ansi \
    && composer check-platform-reqs --no-dev

# This upstream ECDSA private-key fixture is used only by the dependency's tests.
# Remove it from the production filesystem copied into the runtime stage.
RUN rm -f \
    vendor/starkbank/ecdsa/tests/privateKey.pem \
    vendor/starkbank/ecdsa/tests/publicKey.pem \
    vendor/sendgrid/sendgrid/.env.sample

# Nginx and PHP-FPM share one Render web-service container.
FROM php-base AS runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        gettext-base \
        libcurl4 \
        libonig5 \
        libxml2 \
        libzip4 \
        nginx \
        supervisor \
    && rm -rf /var/lib/apt/lists/* \
    && rm -f /etc/nginx/sites-enabled/default

COPY --from=app-build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=app-build /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY --from=app-build --chown=root:root /var/www/html /var/www/html
COPY --from=frontend-build --chown=root:root /build/public/build /var/www/html/public/build

COPY deploy/docker/nginx.conf.template /etc/nginx/templates/room-booking.conf.template
COPY deploy/docker/php.ini /usr/local/etc/php/conf.d/zz-room-booking.ini
COPY deploy/docker/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY deploy/docker/supervisord.conf /etc/supervisor/supervisord.conf
COPY deploy/docker/entrypoint.sh /usr/local/bin/room-booking-entrypoint

RUN chmod 0755 /usr/local/bin/room-booking-entrypoint \
    && mkdir -p \
        /var/www/html/storage/app/public \
        /var/www/html/storage/framework/cache/data \
        /var/www/html/storage/framework/sessions \
        /var/www/html/storage/framework/views \
        /var/www/html/storage/logs \
        /var/www/html/bootstrap/cache \
        /run/nginx \
        /var/lib/nginx/body \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

WORKDIR /var/www/html
EXPOSE 10000
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -fsS "http://127.0.0.1:${PORT:-10000}/up" >/dev/null || exit 1

CMD ["/usr/local/bin/room-booking-entrypoint"]
