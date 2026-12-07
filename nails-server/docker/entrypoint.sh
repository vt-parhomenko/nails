#!/bin/sh
# Entrypoint застосунку (арх. 14.2): кеш конфігурації, маршрутів, подій і view
# будуємо під час запуску, бо секрети приходять лише через змінні оточення.
set -e

if [ "${APP_OPTIMIZE:-true}" = "true" ]; then
    php artisan optimize
fi

exec "$@"
