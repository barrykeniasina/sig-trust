#!/bin/sh
# Prepare the database (create it, migrate, sync the registry, seed reference data),
# then hand over to php-fpm. Safe to run on every start.
set -e
cd /var/www/html
if [ "$1" = "php-fpm" ]; then
  php artisan sig:prepare-database
  php artisan migrate --force --no-interaction
  php artisan sig:registry-sync
  php artisan db:seed --force --no-interaction
  php artisan config:cache >/dev/null
  php artisan route:cache >/dev/null
fi
exec "$@"
