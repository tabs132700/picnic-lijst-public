#!/bin/sh
set -e

if [ -z "$APP_KEY" ] || [ -z "$APP_PIN" ]; then
    echo "Set APP_KEY and APP_PIN first: see 'Running without your PC' in README.md." >&2
    exit 1
fi

# The database and the photos live on the disk, the code in the image.
mkdir -p /data/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
touch /data/database.sqlite
rm -rf storage/app/private
mkdir -p storage/app
ln -s /data/private storage/app/private
chown -R www-data:www-data /data storage bootstrap/cache

runuser -u www-data -- php artisan package:discover
runuser -u www-data -- php artisan migrate --force

exec apache2-foreground
