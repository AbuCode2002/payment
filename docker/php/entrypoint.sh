#!/usr/bin/env bash
set -e

cd /var/www/html

if [ ! -d vendor ]; then
    echo "==> vendor/ missing, running composer install"
    composer install --no-interaction --prefer-dist
fi

if [ ! -f .env ]; then
    echo "==> .env missing, copying .env.example"
    cp .env.example .env
fi

if ! grep -q '^APP_KEY=base64:' .env; then
    echo "==> generating APP_KEY"
    php artisan key:generate --force
fi

mkdir -p storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache
chmod -R 777 storage bootstrap/cache || true

exec "$@"
