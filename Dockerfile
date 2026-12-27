# syntax=docker/dockerfile:1

FROM php:8.5-apache AS base

# Compile PostgreSQL PDO driver (OPcache is built into PHP 8.5 core)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

# Production-safe PHP configuration (errors go to stderr, never HTTP responses)
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' \
        'expose_php = Off' \
        'display_errors = Off' \
        'display_startup_errors = Off' \
        'log_errors = On' \
        'error_log = /dev/stderr' \
        'variables_order = "EGPCS"' \
        'memory_limit = 128M' \
        'opcache.enable = 1' \
        'opcache.validate_timestamps = 0' \
        'opcache.memory_consumption = 128' \
        'opcache.max_accelerated_files = 10000' \
        > "$PHP_INI_DIR/conf.d/99-app.ini"

# Configure Apache on unprivileged port 8080 with DocumentRoot=/var/www/html/public
RUN sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html
EXPOSE 8080

# -----------------------------------------------------------------------------
# Development stage: includes Composer + live file reload via OPcache timestamp check
# -----------------------------------------------------------------------------
FROM base AS dev

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_HOME=/tmp/composer

RUN printf '%s\n' \
        'opcache.validate_timestamps = 1' \
        'opcache.revalidate_freq = 0' \
        > "$PHP_INI_DIR/conf.d/99-dev.ini"

# -----------------------------------------------------------------------------
# Production vendor stage: installs locked production-only dependencies
# -----------------------------------------------------------------------------
FROM dev AS vendor

COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts --optimize-autoloader

# -----------------------------------------------------------------------------
# Production runtime stage: minimal, non-root, no dev tools or Composer binary
# -----------------------------------------------------------------------------
FROM base AS prod

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    APP_RUNTIME_OPTIONS='{"disable_dotenv":true}'

COPY --from=vendor --chown=www-data:www-data /var/www/html/vendor ./vendor
COPY --chown=www-data:www-data composer.json ./
COPY --chown=www-data:www-data bin ./bin
COPY --chown=www-data:www-data config ./config
COPY --chown=www-data:www-data migrations ./migrations
COPY --chown=www-data:www-data public ./public
COPY --chown=www-data:www-data src ./src

RUN mkdir -p var/cache var/log var/share \
    && chown -R www-data:www-data var

USER www-data

# Pre-compile Symfony DI container & routing/serializer caches as www-data.
# Inline placeholder env vars exist only for this RUN layer (never persisted in image metadata).
RUN APP_SECRET=build-placeholder \
    JWT_SECRET=build-placeholder-secret-32-bytes! \
    JWT_TTL_SECONDS=900 \
    DATABASE_URL="postgresql://app:app@127.0.0.1:5432/app?serverVersion=18&charset=utf8" \
    DEFAULT_URI="https://gymapi.anilsezer.net" \
    php bin/console cache:warmup --env=prod --no-debug
