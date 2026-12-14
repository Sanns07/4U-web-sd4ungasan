FROM php:8.4-fpm-alpine

RUN apk add --no-cache oniguruma libjpeg-turbo libpng libwebp freetype \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS oniguruma-dev linux-headers libjpeg-turbo-dev libpng-dev libwebp-dev freetype-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j"$(nproc)" mbstring opcache pdo_mysql gd \
    && apk del .build-deps \
    && printf "upload_max_filesize = 10M\npost_max_size = 25M\n" > /usr/local/etc/php/conf.d/uploads.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

EXPOSE 9000
