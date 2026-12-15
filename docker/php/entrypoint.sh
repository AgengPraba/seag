#!/bin/sh
set -e

# Sync built public assets into shared volume for Caddy file_server
if [ -d "/shared/public" ]; then
    rm -rf /shared/public/*
    cp -a /var/www/html/public/. /shared/public/
fi

# Ensure writable directories
mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

# Optimize Laravel caches when APP_KEY is present
if [ -n "${APP_KEY:-}" ]; then
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
fi

chown -R www-data:www-data storage bootstrap/cache

exec "$@"
