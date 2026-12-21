#!/bin/sh
# Starts the API, after bringing the database up to date. Uploaded files live in storage/app,
# so give that folder a lasting volume on the host, or they are lost on every deploy.
set -e

php artisan storage:link --force >/dev/null 2>&1 || true
php artisan config:cache
php artisan route:cache
if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    php artisan migrate --force --isolated
fi

# Daily exchange rates and notifications.
php artisan schedule:work &

exec frankenphp php-server --root public/ --listen ":${PORT:-8080}"
