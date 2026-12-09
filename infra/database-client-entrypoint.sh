#!/bin/bash
set -euo pipefail
umask 077

case "${CLIENT_DB_HOST:-}" in ''|*[!A-Za-z0-9_.-]*) printf '%s\n' 'Invalid database client host.' >&2; exit 1 ;; esac
case "${CLIENT_DB_USER:-}" in duplikat_backup|root) ;; *) printf '%s\n' 'Invalid database client role.' >&2; exit 1 ;; esac
case "${CLIENT_DB_MODE:-}:${CLIENT_DB_USER}" in backup:duplikat_backup|restore:root) ;; *) printf '%s\n' 'Invalid database client mode.' >&2; exit 1 ;; esac
if [ ! -f "${CLIENT_DB_PASSWORD_FILE:-}" ] || [ ! -r "$CLIENT_DB_PASSWORD_FILE" ]; then
    printf '%s\n' 'Database client password file is missing.' >&2
    exit 1
fi
password="$(cat "$CLIENT_DB_PASSWORD_FILE")"
case "$password" in ''|*[!A-Za-z0-9_-]*) printf '%s\n' 'Invalid database client password format.' >&2; exit 1 ;; esac
if [ "${#password}" -lt 32 ] || [ "${#password}" -gt 256 ]; then
    printf '%s\n' 'Invalid database client password format.' >&2
    exit 1
fi
private_directory="$(mktemp -d -t duplikat-client-XXXXXXXX)"
child=''
cleanup() {
    rm -f -- "$private_directory/client.cnf" "$private_directory/app_key" "$private_directory/passphrase"
    rmdir -- "$private_directory" 2>/dev/null || true
}
stop_child() {
    if [ -n "$child" ]; then
        kill -TERM "$child" 2>/dev/null || true
        wait "$child" 2>/dev/null || true
    fi
    exit 143
}
trap cleanup EXIT
trap stop_child TERM INT
client_file="$private_directory/client.cnf"
printf '[client]\nprotocol=tcp\nhost=%s\nport=3306\nuser=%s\npassword=%s\n' "$CLIENT_DB_HOST" "$CLIENT_DB_USER" "$password" >"$client_file"
chmod 600 "$client_file"
unset password
if [ -n "${BACKUP_PASSPHRASE_FILE:-}" ]; then
    cp -- "$BACKUP_PASSPHRASE_FILE" "$private_directory/passphrase"
    chmod 600 "$private_directory/passphrase"
    export BACKUP_PASSPHRASE_FILE="$private_directory/passphrase"
fi
if [ -n "${BACKUP_APP_KEY_FILE:-}" ]; then
    cp -- "$BACKUP_APP_KEY_FILE" "$private_directory/app_key"
    chmod 600 "$private_directory/app_key"
    export BACKUP_APP_KEY_FILE="$private_directory/app_key"
fi
if [ "$CLIENT_DB_MODE" = backup ]; then export BACKUP_MYSQL_CNF="$client_file"; else export RESTORE_MYSQL_CNF="$client_file"; fi
"$@" &
child=$!
wait "$child"
