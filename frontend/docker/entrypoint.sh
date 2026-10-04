#!/bin/sh
set -eu
cd /var/www/html
mkdir -p runtime web/assets
if [ "$1" = "apache2-foreground" ]; then
    fingerprint=$(cat composer.json composer.lock 2>/dev/null | sha256sum | cut -d ' ' -f 1)
    installed=$(cat runtime/dependencies.sha256 2>/dev/null || true)
    if [ ! -f vendor/autoload.php ] || [ "$fingerprint" != "$installed" ]; then
        COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist --no-progress
        cat composer.json composer.lock | sha256sum | cut -d ' ' -f 1 > runtime/dependencies.sha256
    fi
fi
if [ ! -f runtime/cookie.key ]; then
    php -r 'file_put_contents("runtime/cookie.key", bin2hex(random_bytes(32)));'
fi
chown -R www-data:www-data runtime web/assets
chmod -R ug+rwX runtime web/assets
exec "$@"
