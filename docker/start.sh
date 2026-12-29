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

# Telegram sends "/start" messages, which link accounts, to the webhook. Register it on every
# start so it always points at this server. TELEGRAM_WEBHOOK_URL overrides the address; Railway
# and Render give the public address themselves. A bot has one webhook, so two servers sharing
# a bot take it from each other on every start. A local `php artisan telegram:poll --delete-webhook`
# removes it again, so use a separate bot for local work.
if [ -n "${TELEGRAM_BOT_TOKEN:-}" ] && [ -n "${TELEGRAM_WEBHOOK_SECRET:-}" ]; then
    webhook="${TELEGRAM_WEBHOOK_URL:-}"
    if [ -z "$webhook" ] && [ -n "${RAILWAY_PUBLIC_DOMAIN:-}" ]; then
        webhook="https://${RAILWAY_PUBLIC_DOMAIN}/api/telegram/webhook"
    fi
    if [ -z "$webhook" ] && [ -n "${RENDER_EXTERNAL_URL:-}" ]; then
        webhook="${RENDER_EXTERNAL_URL%/}/api/telegram/webhook"
    fi
    php artisan telegram:set-webhook $webhook || echo "Telegram webhook was not registered; Telegram linking will not work."
fi

# Daily exchange rates and notifications.
php artisan schedule:work &

exec frankenphp php-server --root public/ --listen ":${PORT:-8080}"
