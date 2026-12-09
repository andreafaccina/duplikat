#!/bin/bash
# Sourced by the official MySQL entrypoint on an empty data volume only.
(
set -eu

read_database_secret() {
    local secret_value
    if [ ! -f "$1" ] || [ ! -r "$1" ]; then
        printf '%s\n' 'A database role secret is missing or unreadable.' >&2
        return 1
    fi
    secret_value="$(cat "$1")"
    case "$secret_value" in ''|*[!A-Za-z0-9_-]*)
        printf '%s\n' 'Database role secrets must be base64url strings of 32 to 256 characters.' >&2
        return 1 ;;
    esac
    if [ "${#secret_value}" -lt 32 ] || [ "${#secret_value}" -gt 256 ]; then
        printf '%s\n' 'Database role secrets must be base64url strings of 32 to 256 characters.' >&2
        return 1
    fi
    printf '%s' "$secret_value"
}
case "${MYSQL_DATABASE:-}" in ''|*[!A-Za-z0-9_]*)
    printf '%s\n' 'The database name must be a non-empty SQL identifier.' >&2
    exit 1 ;;
esac
if [ "${#MYSQL_DATABASE}" -gt 64 ]; then
    printf '%s\n' 'The database name exceeds the supported identifier length.' >&2
    exit 1
fi
runtime_password="$(read_database_secret /run/secrets/db_runtime_password)"
migration_password="$(read_database_secret /run/secrets/db_migration_password)"
backup_password="$(read_database_secret /run/secrets/db_backup_password)"
if [ "$runtime_password" = "$migration_password" ] || [ "$runtime_password" = "$backup_password" ] || [ "$migration_password" = "$backup_password" ]; then
    printf '%s\n' 'Database role credentials must be distinct.' >&2
    exit 1
fi
docker_process_sql <<SQL
CREATE USER 'duplikat_runtime'@'%' IDENTIFIED BY '${runtime_password}';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${MYSQL_DATABASE}\`.* TO 'duplikat_runtime'@'%';
CREATE USER 'duplikat_migrate'@'%' IDENTIFIED BY '${migration_password}';
GRANT ALL PRIVILEGES ON \`${MYSQL_DATABASE}\`.* TO 'duplikat_migrate'@'%';
CREATE USER 'duplikat_backup'@'%' IDENTIFIED BY '${backup_password}';
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT ON \`${MYSQL_DATABASE}\`.* TO 'duplikat_backup'@'%';
GRANT SHOW_ROUTINE ON *.* TO 'duplikat_backup'@'%';
SQL
unset runtime_password migration_password backup_password
)
