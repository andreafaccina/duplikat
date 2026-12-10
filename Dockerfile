# syntax=docker/dockerfile:1
FROM node:24-alpine@sha256:c20202e30389495313c0525dea9595a486ff2b09dda6bdf40bf95706e2498a54 AS frontend
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY vite.config.js ./
COPY resources resources
RUN npm run build

FROM golang:1.26-alpine@sha256:7092ef53ed1c692a612acc4547cd4f7779deff8936f5e12bd0da12e61fc06b95 AS relay-build
WORKDIR /build
COPY resources/terminal/relay ./
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /gateway ./cmd/gateway
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /operations ./cmd/operations

FROM php:8.4-fpm-alpine@sha256:ac0640d15ef5955c61ad141e84707fc1a806770a42547407f56e6257eebe817e AS app
RUN apk add --no-cache icu-libs libzip oniguruma \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev oniguruma-dev \
    && docker-php-ext-install pdo_mysql intl bcmath zip pcntl opcache mbstring \
    && apk del .build-deps
COPY --from=composer:2@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock artisan ./
COPY app app
COPY bootstrap bootstrap
COPY config config
COPY database database
COPY routes routes
COPY resources resources
COPY public public
COPY --from=frontend /app/public/build public/build
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && mkdir -p storage/app/private storage/app/report-exports storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && chown -R www-data:www-data storage bootstrap/cache
COPY infra/php.ini /usr/local/etc/php/conf.d/production.ini
COPY --chmod=755 infra/app-entrypoint.sh /usr/local/bin/duplikat-entrypoint
COPY --chmod=755 infra/app-healthcheck.sh /usr/local/bin/duplikat-healthcheck
USER www-data
ENTRYPOINT ["duplikat-entrypoint"]
EXPOSE 9000
CMD ["php-fpm", "-F"]

FROM nginx:stable-alpine@sha256:8eb04fe3b385090e9aa02961f77398ad09b6bf33ab07f6669a5bb7acce22c0d3 AS web
COPY infra/nginx-main.conf /etc/nginx/nginx.conf
COPY infra/nginx.conf /etc/nginx/conf.d/default.conf
COPY public /var/www/html/public
COPY --from=frontend /app/public/build /var/www/html/public/build
USER nginx
ENTRYPOINT ["nginx"]
EXPOSE 8080
CMD ["-g", "daemon off;"]

FROM caddy:2.11.9-alpine@sha256:003a97808e781aa9f7e75cc2f43d34d461099031faf5e20faefb9f61126836f0 AS proxy
COPY infra/Caddyfile /etc/caddy/Caddyfile

FROM mysql:8.4@sha256:32e5836cf9530d670b55a27114f647c7d6bca27efacb87b47f83b41e7362c378 AS mysql
COPY --chmod=644 infra/mysql-init.sh /docker-entrypoint-initdb.d/10-duplikat-roles.sh
COPY --chmod=755 infra/mysql-healthcheck.sh /usr/local/bin/duplikat-mysql-healthcheck

FROM alpine:3.24@sha256:f59abe656b692d901e184be3445e084786602108599d2a51d229c0f5a48c71bf AS gateway
RUN apk add --no-cache ca-certificates \
    && addgroup -g 10001 gateway && adduser -D -H -u 10001 -G gateway gateway
COPY --from=relay-build /gateway /usr/local/bin/duplikat-gateway
USER gateway
ENTRYPOINT ["duplikat-gateway"]
EXPOSE 8090

FROM alpine:3.24@sha256:f59abe656b692d901e184be3445e084786602108599d2a51d229c0f5a48c71bf AS operations
RUN apk add --no-cache ca-certificates \
    && addgroup -g 10001 operations && adduser -D -H -u 10001 -G operations operations
COPY --from=relay-build /operations /usr/local/bin/duplikat-operations
USER operations
ENTRYPOINT ["duplikat-operations"]
