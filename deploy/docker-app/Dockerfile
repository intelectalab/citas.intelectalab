FROM php:8.4-fpm-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      libpq-dev libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev \
      libxml2-dev unzip git \
 && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql gd intl zip bcmath exif pcntl opcache sockets \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && rm -f /usr/local/etc/php-fpm.d/zz-docker.conf /usr/local/etc/php-fpm.d/docker.conf /usr/local/etc/php-fpm.d/www.conf.default

COPY php.ini /usr/local/etc/php/conf.d/zz-citas.ini
COPY fpm.conf /usr/local/etc/php-fpm.d/www.conf
COPY fpm-global.conf /usr/local/etc/php-fpm.d/zz-global.conf

ENV COMPOSER_HOME=/tmp/composer
WORKDIR /var/www/citas/apps/api
