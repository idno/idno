# Idno requires PHP 8.4 (composer.json, index.php)
FROM php:8.4-fpm-alpine

LABEL maintainer="Jim Winstead <jimw@trainedmonkey.com>"

# The programs the site runs stay in the image. The headers and compilers the PHP extensions are
# built with go in one named group, removed once the extensions are built; the libraries those
# extensions load are then found from the built files and kept.
RUN apk add --no-cache \
        gettext \
        gifsicle \
        git \
        jpegoptim \
        optipng \
        pngquant \
        mysql-client \
        tzdata \
        zip \
      && apk add --no-cache --virtual .build-deps \
        freetype-dev \
        gettext-dev \
        icu-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libzip-dev \
        linux-headers \
        zlib-dev \
        ${PHPIZE_DEPS} \
      && pecl install xdebug \
      && docker-php-ext-enable xdebug \
      && docker-php-ext-configure gd --with-freetype --with-jpeg \
      && docker-php-ext-install \
          gd \
          gettext \
          intl \
          mysqli \
          opcache \
          pdo \
          pdo_mysql \
          zip \
      && runtime_deps="$(scanelf --needed --nobanner --format '%n#p' --recursive /usr/local/lib/php/extensions \
          | tr ',' '\n' | sort -u \
          | awk 'system("[ -e /usr/local/lib/" $1 " ]") == 0 { next } { print "so:" $1 }')" \
      && apk add --no-cache --virtual .php-runtime-deps $runtime_deps \
      && apk del --no-network .build-deps \
      && rm -rf /tmp/pear

# These defaults are for production usage, other defaults are in
# conf/php/opcache.ini
ENV PHP_OPCACHE_ENABLE=1 \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/* "$PHP_INI_DIR/conf.d"

RUN curl -sS https://getcomposer.org/installer | php \
        && mv composer.phar /usr/local/bin/ \
        && ln -s /usr/local/bin/composer.phar /usr/local/bin/composer

WORKDIR /app

COPY . /app

RUN composer install \
        --no-dev --no-interaction --no-progress \
        --optimize-autoloader --classmap-authoritative
