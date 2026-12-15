#!/bin/bash
set -e


# Create required directories if they don't exist
mkdir -p /var/www/html/storage/framework/cache
mkdir -p /var/www/html/storage/framework/sessions
mkdir -p /var/www/html/storage/framework/views
mkdir -p /var/www/html/storage/app/public
mkdir -p /var/www/html/bootstrap/cache


if [ "${SKIP_STORAGE_INITIALIZATION:-0}" = "1" ]; then
    # Worker and scheduler share the web service's private volume.
    chown -R www-data:www-data /var/www/html/storage/framework /var/www/html/bootstrap/cache
    chown www-data:www-data /var/www/html/storage/logs
else
    chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
    # Clear old execute bits first so X restores traversal only on directories.
    chmod -R -P a-x,ug=rwX,o=rX /var/www/html/storage /var/www/html/bootstrap/cache
fi

# Run migrations if the database is ready
if [ "${SKIP_STARTUP_MIGRATIONS:-0}" != "1" ] && [ "$DB_HOST" != "" ]; then
    # Wait for the database to be ready
    until nc -z -v -w30 -- "$DB_HOST" 3306; do
      echo "Waiting for database connection..."
      # Wait for 5 seconds before check again
      sleep 5
    done

    php artisan migrate --force
fi

# Execute the provided command (which is typically php-fpm)
exec "$@"
