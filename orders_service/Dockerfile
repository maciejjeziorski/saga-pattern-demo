FROM php:8.4-cli-alpine

RUN apk add --no-cache unzip \
    && apk add --no-cache --virtual .build-deps linux-headers \
    && docker-php-ext-install pdo_mysql sockets pcntl \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/saga-entrypoint

WORKDIR /var/www/html
ENTRYPOINT ["saga-entrypoint"]
