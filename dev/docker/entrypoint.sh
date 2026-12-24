#!/bin/bash
set -e
chown www-data:www-data /var/www/flarum /var/www/flarum_import /var/www/.composer
# First start: install Flarum. Later starts skip this.
if [ ! -f /var/www/flarum/.dev-ready ]; then
    setpriv --reuid=www-data --regid=www-data --init-groups env HOME=/var/www flarum-setup
fi
exec docker-php-entrypoint "$@"
