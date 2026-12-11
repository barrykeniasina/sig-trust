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
  # Face templates for approved photos that have none yet (never blocks the start).
  php artisan sig:face-templates || true
  php artisan config:cache >/dev/null
  php artisan route:cache >/dev/null
fi
exec "$@"
