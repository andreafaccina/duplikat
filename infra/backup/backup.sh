#!/usr/bin/env bash
set -Eeuo pipefail
SCRIPT_DIRECTORY=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
source "$SCRIPT_DIRECTORY/common.sh"
: "${BACKUP_DATABASE:?BACKUP_DATABASE required}" "${BACKUP_MYSQL_CNF:?BACKUP_MYSQL_CNF required}"
: "${BACKUP_DIRECTORY:?BACKUP_DIRECTORY required}" "${BACKUP_PASSPHRASE_FILE:?BACKUP_PASSPHRASE_FILE required}" "${BACKUP_APP_KEY_FILE:?BACKUP_APP_KEY_FILE required}"
[[ -z ${BACKUP_PREVIOUS_KEYS_FILE:-} && -z ${APP_PREVIOUS_KEYS_FILE:-} ]] || fail "previous_application_keys_require_separate_backup"
DATABASE=$BACKUP_DATABASE
identifier "$DATABASE"
reject_system_database
WORK_ROOT=$(private_directory "$BACKUP_DIRECTORY")
LOCK_OWNED=0
WORK_DIRECTORY=''
STAGE=initialization
finish() {
    local result=$?
    trap - EXIT
    set +e
    local status=failed
    if [[ $result = 0 ]]; then status=complete; fi
    local status_file
    if status_file=$(mktemp "$WORK_ROOT/.status.XXXXXXXX") &&
        printf '{"status":"%s","stage":"%s","finished_at":"%s","artifact":"%s"}\n' "$status" "$STAGE" "$(date -u +%FT%TZ)" "${ARTIFACT:-}" > "$status_file" &&
        chmod 600 "$status_file" && mv -f -- "$status_file" "$WORK_ROOT/.last-backup.json"; then
        :
    else
        result=1
    fi
    safe_cleanup
    exit "$result"
}
mkdir -- "$WORK_ROOT/.backup.lock" 2>/dev/null || fail "backup_already_running_or_stale_lock"
LOCK_OWNED=1
trap finish EXIT
trap 'exit 143' TERM
trap 'exit 130' INT
initialize_work_directory
ERROR_LOG=$WORK_DIRECTORY/client-errors.log
MYSQL_CNF=$BACKUP_MYSQL_CNF
MYSQL_ENDPOINT=()
initialize_clients
initialize_crypto
private_file "$BACKUP_APP_KEY_FILE"
awk 'END { exit NR != 1 }' "$BACKUP_APP_KEY_FILE" || fail "invalid_application_key_file"
grep -Eq '^base64:[A-Za-z0-9+/]{43}=$' "$BACKUP_APP_KEY_FILE" || fail "invalid_application_key_file"
STAGE=preflight
[[ $(query "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$DATABASE'") = 1 ]] || fail "source_database_missing"
[[ $(query "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DATABASE' AND TABLE_NAME IN ('users','trading_accounts','copy_rules','copy_executions','billing_usages','billing_usage_periods')") = 6 ]] || fail "application_schema_missing"
[[ $(query "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DATABASE' AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'") = 0 ]] || fail "non_transactional_table_forbidden"
[[ $(query "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DATABASE' AND TABLE_NAME NOT REGEXP '^[A-Za-z][A-Za-z0-9_]{0,63}$'") = 0 ]] || fail "unsupported_table_identifier"
[[ $(query "SELECT COUNT(*) FROM information_schema.TABLES t WHERE t.TABLE_SCHEMA='$DATABASE' AND t.TABLE_TYPE='BASE TABLE' AND NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS i WHERE i.TABLE_SCHEMA=t.TABLE_SCHEMA AND i.TABLE_NAME=t.TABLE_NAME AND i.INDEX_NAME='PRIMARY')") = 0 ]] || fail "primary_key_required_for_snapshot_verification"
[[ $(query "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='$DATABASE' AND ROUTINE_DEFINITION IS NULL") = 0 ]] || fail "routine_definition_privilege_missing"
SOURCE_UUID=$(query 'SELECT @@server_uuid')
[[ "$SOURCE_UUID" =~ ^[a-fA-F0-9-]{36}$ ]] || fail "invalid_source_server_identity"
SCHEMA_HASH=$(fingerprint)
STAGE=dump
dump > "$WORK_DIRECTORY/database.sql"
[[ -s "$WORK_DIRECTORY/database.sql" ]] || fail "empty_database_dump"
[[ $(fingerprint) = "$SCHEMA_HASH" ]] || fail "schema_changed_during_backup"
cp -- "$BACKUP_APP_KEY_FILE" "$WORK_DIRECTORY/app-key.secret"
CHARACTER_SET=$(query "SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$DATABASE'")
COLLATION=$(query "SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$DATABASE'")
printf 'format_version=1\nsource_database=%s\nsource_server_uuid=%s\nsource_mysql_version=%s\ncharacter_set=%s\ncollation=%s\ncreated_at=%s\ndump_sha256=%s\ndata_sha256=%s\nschema_sha256=%s\napp_key_sha256=%s\nexports_included=false\n' \
    "$DATABASE" "$SOURCE_UUID" "$MYSQL_VERSION" "$CHARACTER_SET" "$COLLATION" "$(date -u +%FT%TZ)" "$(hash_file "$WORK_DIRECTORY/database.sql")" "$(snapshot_data_hash "$WORK_DIRECTORY/database.sql")" "$SCHEMA_HASH" "$(hash_file "$WORK_DIRECTORY/app-key.secret")" > "$WORK_DIRECTORY/manifest.tsv"
STAGE=encryption
ENCRYPTED_STAGE=$(mktemp "$WORK_ROOT/.partial.XXXXXXXX")
tar -czf - -C "$WORK_DIRECTORY" database.sql manifest.tsv app-key.secret 2>>"$ERROR_LOG" | \
    gpg "${GPG_ARGUMENTS[@]}" --symmetric --cipher-algo AES256 --s2k-mode 3 --s2k-digest-algo SHA256 \
        --output "$ENCRYPTED_STAGE" 2>>"$ERROR_LOG"
gpg "${GPG_ARGUMENTS[@]}" --decrypt "$ENCRYPTED_STAGE" > /dev/null 2>>"$ERROR_LOG"
chmod 600 "$ENCRYPTED_STAGE"
durable_sync "$ENCRYPTED_STAGE"
ARTIFACT="duplikat-$(date -u +%Y%m%dT%H%M%SZ)-${ENCRYPTED_STAGE##*.}.tar.gz.gpg"
STAGE=publication
ln -- "$ENCRYPTED_STAGE" "$WORK_ROOT/$ARTIFACT"
durable_sync "$WORK_ROOT"
STAGE=complete
printf '{"status":"complete","artifact":"%s","sha256":"%s","exports_included":false}\n' "$ARTIFACT" "$(hash_file "$WORK_ROOT/$ARTIFACT")"
