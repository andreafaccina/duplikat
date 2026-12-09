#!/bin/sh
set -eu
umask 077

if [ "${APP_ENV:-}" != production ] || [ "${APP_DEBUG:-false}" != false ]; then
    printf '%s\n' 'Production containers require APP_ENV=production and APP_DEBUG=false.' >&2
    exit 1
fi
for required in "${APP_KEY_FILE:-}" "${DB_PASSWORD_FILE:-}"; do
    if [ -z "$required" ] || [ ! -f "$required" ] || [ ! -r "$required" ] || [ ! -s "$required" ]; then
        printf '%s\n' 'A required application secret file is missing or unreadable.' >&2
        exit 1
    fi
done

mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
php artisan config:cache --no-interaction --quiet
exec "$@"
