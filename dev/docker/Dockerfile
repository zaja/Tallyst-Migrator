FROM php:8.3-apache

COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
 && apt-get install -y --no-install-recommends mariadb-client unzip git \
 && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions pdo_mysql gd zip intl exif opcache \
 && a2enmod rewrite \
 && mkdir -p /var/www/flarum /var/www/flarum_import /var/www/.composer \
 && chown -R www-data:www-data /var/www

COPY php.ini /usr/local/etc/php/conf.d/zz-dev.ini
COPY vhost.conf /etc/apache2/sites-available/000-default.conf
COPY --chmod=755 entrypoint.sh flarum-setup flarum-reset /usr/local/bin/

ENV COMPOSER_HOME=/var/www/.composer
WORKDIR /var/www/flarum
ENTRYPOINT ["entrypoint.sh"]
CMD ["apache2-foreground"]
