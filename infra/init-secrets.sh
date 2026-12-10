#!/bin/sh
set -eu
umask 077
destination="${1:-./secrets}"
if [ -L "$destination" ]; then
    printf '%s\n' 'The secret directory must not be a symbolic link.' >&2
    exit 1
fi
mkdir -p "$destination"
chmod 700 "$destination"

create_secret() {
    if [ -L "$destination/$1" ] || { [ -e "$destination/$1" ] && [ ! -f "$destination/$1" ]; }; then
        printf '%s\n' 'Secret destinations must be regular files.' >&2
        exit 1
    fi
    if [ ! -e "$destination/$1" ]; then
        case "$1" in
            app_key) printf 'base64:%s\n' "$(openssl rand -base64 32)" >"$destination/$1" ;;
            *) openssl rand -hex 32 >"$destination/$1" ;;
        esac
    fi
    if [ ! -f "$destination/$1" ] || [ -L "$destination/$1" ]; then
        printf '%s\n' 'Secret destinations must be regular files.' >&2
        exit 1
    fi
    chmod 444 "$destination/$1"
}
for name in app_key db_root_password db_runtime_password db_migration_password db_backup_password gateway_wake_token operations_token backup_passphrase restore_root_password; do
    create_secret "$name"
done
for name in ctrader_client_secret stripe_secret stripe_webhook_secret paypal_secret axerve_api_key mail_password offsite_access_key offsite_secret_key alert_smtp_password; do
    if [ -L "$destination/$name" ] || { [ -e "$destination/$name" ] && [ ! -f "$destination/$name" ]; }; then
        printf '%s\n' 'Secret destinations must be regular files.' >&2
        exit 1
    fi
    if [ ! -e "$destination/$name" ]; then : >"$destination/$name"; fi
    if [ ! -f "$destination/$name" ] || [ -L "$destination/$name" ]; then
        printf '%s\n' 'Secret destinations must be regular files.' >&2
        exit 1
    fi
    chmod 444 "$destination/$name"
done
printf '%s\n' 'Secret files prepared; existing values were preserved. Keep the parent directory private.'
