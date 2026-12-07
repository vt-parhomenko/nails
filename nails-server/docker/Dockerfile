# Образ застосунку nails-server (арх. 2.2, 14.2).
# Усі базові образи закріплено за digest. Stages:
#   base     — FrankenPHP + розширення PHP + Composer;
#   dev      — base + Node (локальна розробка з bind mount, Octane --watch);
#   ci       — dev + усі залежності (з dev) + код: quality, tests, arch;
#   prod     — base + залежності без dev + код + зібраний фронтенд.

ARG FRANKENPHP_IMAGE=dunglas/frankenphp:1.14.1-php8.5.13-trixie@sha256:5d79780df5aabf790f6812481b2515a209a5a9a16d6a9515b7e727f3a1dc30f7
ARG COMPOSER_IMAGE=composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365
ARG EXT_INSTALLER_IMAGE=mlocati/php-extension-installer:2.13.4@sha256:584fcc217b94a10187367552f6571cd8680ee4bf22bd752f1087a7d55e35e7de
ARG NODE_IMAGE=node:26.14.0-trixie-slim@sha256:0266f6c9d930c7e62881a56f737231ea23fc02b0e96703da0784a09032f71389

FROM ${COMPOSER_IMAGE} AS composer
FROM ${EXT_INSTALLER_IMAGE} AS ext-installer
FROM ${NODE_IMAGE} AS node

# ---------------------------------------------------------------------------
FROM ${FRANKENPHP_IMAGE} AS base

# Встановлювач розширень беремо із закріпленого образу, а не той, що вбудований у FrankenPHP.
COPY --from=ext-installer /usr/bin/install-php-extensions /usr/local/bin/install-php-extensions
RUN install-php-extensions pdo_pgsql pcntl intl bcmath zip gd exif redis-6.3.0

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/app.ini "$PHP_INI_DIR/conf.d/zz-app.ini"

COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod 0755 /usr/local/bin/app-entrypoint \
    && mkdir -p /data/caddy /config/caddy

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer \
    COMPOSER_NO_INTERACTION=1

# Образ FrankenPHP перевіряє admin-порт 2019, а Octane слухає admin на іншому порту.
# Перевірки здоров'я задаються для кожного сервісу в compose (арх. 14.2).
HEALTHCHECK NONE

WORKDIR /app
EXPOSE 8080
ENTRYPOINT ["app-entrypoint"]
CMD ["php", "artisan", "list"]

# ---------------------------------------------------------------------------
# Збірка фронтенду (Vite). Node лише на етапі збірки.
FROM node AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.ts tsconfig.json ./
COPY resources ./resources
RUN npm run build

# ---------------------------------------------------------------------------
# Залежності Composer без dev для прод-образу.
FROM base AS vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress

# ---------------------------------------------------------------------------
# Локальна розробка: код приходить через bind mount (compose.dev.yaml).
FROM base AS dev
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && node --version && npm --version
COPY docker/php/dev.ini "$PHP_INI_DIR/conf.d/zz-dev.ini"
# У dev не кешуємо конфіг і маршрути (entrypoint пропускає optimize).
ENV APP_OPTIMIZE=false

# ---------------------------------------------------------------------------
# CI: той самий PHP і ті самі розширення, що й у проді, плюс dev-залежності.
FROM dev AS ci
COPY composer.json composer.lock ./
RUN composer install --no-scripts --no-autoloader --prefer-dist --no-progress
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
RUN composer dump-autoload --optimize \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
CMD ["vendor/bin/pest"]

# ---------------------------------------------------------------------------
FROM base AS prod
ENV APP_ENV=production \
    APP_DEBUG=false
COPY --from=vendor /app/vendor ./vendor
COPY . .
COPY --from=frontend /app/public/build ./public/build
# config:cache і route:cache тут не виконуємо: секрети приходять лише під час запуску (арх. 14.2).
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/frankenphp-worker.php \
    && mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy
USER www-data
CMD ["php", "artisan", "octane:frankenphp", "--host=0.0.0.0", "--port=8080", "--workers=8", "--max-requests=500", "--caddyfile=/app/deploy/Caddyfile", "--log-level=info"]
