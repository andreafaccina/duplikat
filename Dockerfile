FROM node:24-alpine AS frontend
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY vite.config.js ./
COPY resources resources
RUN npm run build

FROM php:8.4-fpm-alpine AS app
RUN apk add --no-cache icu-libs libzip oniguruma \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev oniguruma-dev \
    && docker-php-ext-install pdo_mysql intl bcmath zip pcntl opcache mbstring \
    && apk del .build-deps
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY . .
COPY --from=frontend /app/public/build public/build
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && mkdir -p storage/app/report-exports \
    && chown -R www-data:www-data storage bootstrap/cache
COPY infra/php.ini /usr/local/etc/php/conf.d/production.ini
USER www-data
EXPOSE 9000
CMD ["php-fpm", "-F"]

FROM nginx:alpine AS web
COPY infra/nginx.conf /etc/nginx/conf.d/default.conf
COPY public /var/www/html/public
COPY --from=frontend /app/public/build /var/www/html/public/build
EXPOSE 80
