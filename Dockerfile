# The Sansom API for a server: Railway, Render, Fly.io or any machine that runs Docker.
FROM dunglas/frankenphp:1-php8.5

RUN install-php-extensions pdo_pgsql intl zip opcache pcntl \
    # The image lets FrankenPHP open ports 80 and 443 through a file capability. Some hosts, Render
    # among them, refuse to start a program that has one ("operation not permitted", exit 126).
    # Sansom listens on $PORT, above 1024, so it does not need it.
    && setcap -r /usr/local/bin/frankenphp
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist
COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && mkdir -p storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chmod +x docker/start.sh

# Settings for a server. The host gives everything secret, such as APP_KEY and the database address.
ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    QUEUE_CONNECTION=sync \
    PORT=8080

EXPOSE 8080
CMD ["docker/start.sh"]
