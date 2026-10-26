FROM php:8.4-cli-alpine

RUN apk add --no-cache unzip libpq \
    && apk add --no-cache --virtual .build-deps libpq-dev linux-headers \
    && docker-php-ext-install pdo_pgsql sockets \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
