# Cron image: the scheduler needs the application source and production vendor
# dependencies, not only the crontab, so `php artisan` can boot in /var/www.
FROM composer:2 AS vendor

WORKDIR /app

COPY composer.json composer.lock ./
COPY app ./app
COPY bootstrap ./bootstrap
COPY database ./database

# ponytail: the scheduler never processes media, so the medialibrary ext-exif
# requirement is ignored here. Add exif to this stage if a scheduled command
# starts reading image metadata.
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-scripts \
    --prefer-dist \
    --optimize-autoloader \
    --ignore-platform-req=ext-exif

FROM php:8.3-fpm-alpine

RUN apk add --no-cache oniguruma-dev libzip-dev \
    && docker-php-ext-install pdo pdo_mysql bcmath zip

WORKDIR /var/www

COPY . /var/www
COPY --from=vendor /app/vendor /var/www/vendor
COPY docker-compose/crontab /etc/crontabs/root

# The build context may carry cached provider manifests from a host with dev
# dependencies; remove them so the container discovers packages against the
# production vendor on first boot.
RUN rm -f bootstrap/cache/*.php

CMD ["crond", "-f"]