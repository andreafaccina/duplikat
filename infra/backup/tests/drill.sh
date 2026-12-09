#!/usr/bin/env bash
# Integration test: existing migrated test schema, two separate disposable MySQL 8.4 servers.
set -Eeuo pipefail
SCRIPT_DIRECTORY=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)
source "$SCRIPT_DIRECTORY/common.sh"
: "${SOURCE_MYSQL_CNF:?SOURCE_MYSQL_CNF required}" "${RESTORE_MYSQL_CNF:?RESTORE_MYSQL_CNF required}"
: "${SOURCE_DATABASE:?SOURCE_DATABASE required}" "${TEST_WORK_ROOT:?TEST_WORK_ROOT required}"
: "${SOURCE_HOST:?SOURCE_HOST required}" "${SOURCE_PORT:?SOURCE_PORT required}"
: "${RESTORE_TARGET_HOST:?RESTORE_TARGET_HOST required}" "${RESTORE_TARGET_PORT:?RESTORE_TARGET_PORT required}"
[[ "$SOURCE_DATABASE" = duplikat_test || "$SOURCE_DATABASE" = duplikat_concurrency ]] || fail "integration_schema_must_be_test_only"
WORK_ROOT=$(private_directory "$TEST_WORK_ROOT")
WORK_PARENT=$WORK_ROOT
WORK_DIRECTORY=$(mktemp -d "$WORK_PARENT/duplikat-backup.XXXXXXXX")
ERROR_LOG=$WORK_ROOT/test-errors.log
MYSQL_CNF=$SOURCE_MYSQL_CNF
MYSQL_ENDPOINT=("--host=$SOURCE_HOST" "--port=$SOURCE_PORT")
initialize_clients
SOURCE_ADMIN_NATIVE=$MYSQL_CNF_NATIVE
RESTORE_ADMIN_NATIVE=$(client_option_path "$RESTORE_MYSQL_CNF")
NONCE=$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')
FIXTURE_DATABASE=duplikat_backup_$NONCE
BACKUP_USER=bk_$NONCE
DATABASE=$FIXTURE_DATABASE
cleanup_test() {
    local result=$?
    trap - EXIT
    if [[ "$FIXTURE_DATABASE" =~ ^duplikat_backup_[a-f0-9]{8}$ && "$BACKUP_USER" =~ ^bk_[a-f0-9]{8}$ ]]; then
        if [[ $result != 0 ]]; then
            (MYSQL_CNF_NATIVE=$SOURCE_ADMIN_NATIVE; MYSQL_ENDPOINT=("--host=$SOURCE_HOST" "--port=$SOURCE_PORT"); dump) > "$WORK_ROOT/source-after.sql" || true
            (MYSQL_CNF_NATIVE=$RESTORE_ADMIN_NATIVE; MYSQL_ENDPOINT=("--host=$RESTORE_TARGET_HOST" "--port=$RESTORE_TARGET_PORT"); dump) > "$WORK_ROOT/target-after.sql" || true
        fi
        "$MYSQL_BIN" "--defaults-extra-file=$SOURCE_ADMIN_NATIVE" --protocol=TCP "--host=$SOURCE_HOST" "--port=$SOURCE_PORT" \
            --execute="DROP DATABASE IF EXISTS \`$FIXTURE_DATABASE\`; DROP USER IF EXISTS '$BACKUP_USER'@'%';" >>"$ERROR_LOG" 2>&1 || true
        "$MYSQL_BIN" "--defaults-extra-file=$RESTORE_ADMIN_NATIVE" --protocol=TCP "--host=$RESTORE_TARGET_HOST" "--port=$RESTORE_TARGET_PORT" \
            --execute="DROP DATABASE IF EXISTS \`$FIXTURE_DATABASE\`; DROP USER IF EXISTS '$BACKUP_USER'@'%';" >>"$ERROR_LOG" 2>&1 || true
    fi
    safe_cleanup
    exit "$result"
}
trap cleanup_test EXIT
query "CREATE DATABASE \`$FIXTURE_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin" > /dev/null
"$MYSQLDUMP_BIN" "--defaults-extra-file=$MYSQL_CNF_NATIVE" --protocol=TCP "${MYSQL_ENDPOINT[@]}" --no-data --no-tablespaces --set-gtid-purged=OFF \
    "$SOURCE_DATABASE" > "$WORK_DIRECTORY/schema.sql" 2>>"$ERROR_LOG"
"$MYSQL_BIN" "--defaults-extra-file=$MYSQL_CNF_NATIVE" --protocol=TCP --default-character-set=utf8mb4 "${MYSQL_ENDPOINT[@]}" "$DATABASE" \
    < "$WORK_DIRECTORY/schema.sql" >>"$ERROR_LOG" 2>&1
"$MYSQL_BIN" "--defaults-extra-file=$MYSQL_CNF_NATIVE" --protocol=TCP --default-character-set=utf8mb4 "${MYSQL_ENDPOINT[@]}" "$DATABASE" \
    < "$SCRIPT_DIRECTORY/tests/fixture.sql" >>"$ERROR_LOG" 2>&1
PASSWORD=$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')
printf "CREATE USER '%s'@'%%' IDENTIFIED BY '%s';\nGRANT SELECT,SHOW VIEW,TRIGGER,EVENT ON \`%s\`.* TO '%s'@'%%';\nGRANT SHOW_ROUTINE ON *.* TO '%s'@'%%';\n" \
    "$BACKUP_USER" "$PASSWORD" "$DATABASE" "$BACKUP_USER" "$BACKUP_USER" > "$WORK_DIRECTORY/user.sql"
"$MYSQL_BIN" "--defaults-extra-file=$MYSQL_CNF_NATIVE" --protocol=TCP "${MYSQL_ENDPOINT[@]}" < "$WORK_DIRECTORY/user.sql" >>"$ERROR_LOG" 2>&1
"$MYSQL_BIN" "--defaults-extra-file=$RESTORE_ADMIN_NATIVE" --protocol=TCP "--host=$RESTORE_TARGET_HOST" "--port=$RESTORE_TARGET_PORT" \
    < "$WORK_DIRECTORY/user.sql" >>"$ERROR_LOG" 2>&1
printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' "$SOURCE_HOST" "$SOURCE_PORT" "$BACKUP_USER" "$PASSWORD" > "$WORK_ROOT/backup.cnf"
unset PASSWORD
od -An -N32 -tx1 /dev/urandom | tr -d ' \n' > "$WORK_ROOT/passphrase.secret"
printf '\n' >> "$WORK_ROOT/passphrase.secret"
printf 'base64:%s\n' "$(head -c32 /dev/urandom | base64)" > "$WORK_ROOT/app-key.secret"
chmod 600 "$WORK_ROOT/backup.cnf" "$WORK_ROOT/passphrase.secret" "$WORK_ROOT/app-key.secret"
export BACKUP_DATABASE=$DATABASE BACKUP_MYSQL_CNF=$WORK_ROOT/backup.cnf BACKUP_DIRECTORY=$WORK_ROOT/backups
export BACKUP_PASSPHRASE_FILE=$WORK_ROOT/passphrase.secret BACKUP_APP_KEY_FILE=$WORK_ROOT/app-key.secret
export RESTORE_DIRECTORY=$WORK_ROOT/restore RESTORE_DATABASE=$DATABASE RESTORE_ALLOWED_HOST=$RESTORE_TARGET_HOST
export MYSQL_BIN MYSQLDUMP_BIN
bash "$SCRIPT_DIRECTORY/backup.sh" > "$WORK_ROOT/backup-result.json"
shopt -s nullglob
artifacts=("$WORK_ROOT/backups"/*.gpg)
[[ ${#artifacts[@]} = 1 ]] || fail "integration_backup_not_published"
ARTIFACT=${artifacts[0]}
[[ -s "$ARTIFACT" ]] || fail "integration_backup_not_published"
SOURCE_TABLES=$(query "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DATABASE' AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")
while IFS= read -r table; do
    identifier "$table"
    printf '%s\t%s\n' "$table" "$(query "SELECT COUNT(*) FROM \`$DATABASE\`.\`$table\`")" >> "$WORK_ROOT/source-row-counts.tsv"
done <<< "$SOURCE_TABLES"
expect_failure() {
    local code=$1
    shift
    if "$@" > "$WORK_ROOT/guard-output" 2> "$WORK_ROOT/guard-error"; then fail "integration_guard_did_not_reject"; fi
    grep -q "$code" "$WORK_ROOT/guard-error" || fail "integration_wrong_guard"
}
expect_failure previous_application_keys_require_separate_backup env BACKUP_PREVIOUS_KEYS_FILE="$WORK_ROOT/app-key.secret" bash "$SCRIPT_DIRECTORY/backup.sh"
expect_failure backup_manifest_mismatch env RESTORE_DATABASE=duplikat_backup_wrong bash "$SCRIPT_DIRECTORY/restore-drill.sh" "$ARTIFACT"
expect_failure restore_metadata_visibility_required env RESTORE_MYSQL_CNF="$WORK_ROOT/backup.cnf" bash "$SCRIPT_DIRECTORY/restore-drill.sh" "$ARTIFACT"
expect_failure restore_host_not_allowlisted env RESTORE_ALLOWED_HOST=wrong-host bash "$SCRIPT_DIRECTORY/restore-drill.sh" "$ARTIFACT"
expect_failure source_server_restore_forbidden env RESTORE_MYSQL_CNF="$SOURCE_MYSQL_CNF" RESTORE_TARGET_HOST="$SOURCE_HOST" \
    RESTORE_ALLOWED_HOST="$SOURCE_HOST" RESTORE_TARGET_PORT="$SOURCE_PORT" bash "$SCRIPT_DIRECTORY/restore-drill.sh" "$ARTIFACT"
cp -- "$ARTIFACT" "$WORK_ROOT/tampered.gpg"
last=$(stat -c '%s' "$WORK_ROOT/tampered.gpg")
byte=$(tail -c1 "$WORK_ROOT/tampered.gpg" | od -An -tu1 | tr -d ' ')
printf "\\$(printf '%03o' "$((byte ^ 255))")" | dd of="$WORK_ROOT/tampered.gpg" bs=1 seek="$((last-1))" conv=notrunc 2>>"$ERROR_LOG"
expect_failure encrypted_backup_invalid bash "$SCRIPT_DIRECTORY/restore-drill.sh" "$WORK_ROOT/tampered.gpg"
mkdir -- "$BACKUP_DIRECTORY/.backup.lock"
expect_failure backup_already_running_or_stale_lock bash "$SCRIPT_DIRECTORY/backup.sh"
rmdir -- "$BACKUP_DIRECTORY/.backup.lock"
bash "$SCRIPT_DIRECTORY/restore-drill.sh" "$ARTIFACT" > "$WORK_ROOT/restore-result.json"
cmp -s "$WORK_ROOT/source-row-counts.tsv" "$WORK_ROOT/restore/last-restore-row-counts.tsv" || fail "integration_row_counts_mismatch"
expect_failure restore_server_must_be_empty bash "$SCRIPT_DIRECTORY/restore-drill.sh" "$ARTIFACT"
cat > "$WORK_DIRECTORY/failing-dump" <<'DUMP'
#!/usr/bin/env bash
if [[ "$1" = --version ]]; then exec "$REAL_MYSQLDUMP_BIN" --version; fi
printf 'incomplete SQL\n'
printf 'PRIVATE_CREDENTIAL_MARKER\n' >&2
exit 7
DUMP
chmod 700 "$WORK_DIRECTORY/failing-dump"
artifacts=("$BACKUP_DIRECTORY"/*.gpg)
before=${#artifacts[@]}
if REAL_MYSQLDUMP_BIN="$MYSQLDUMP_BIN" MYSQLDUMP_BIN="$WORK_DIRECTORY/failing-dump" bash "$SCRIPT_DIRECTORY/backup.sh" > "$WORK_ROOT/failure-output" 2> "$WORK_ROOT/failure-error"; then
    fail "integration_partial_dump_was_published"
fi
artifacts=("$BACKUP_DIRECTORY"/*.gpg)
[[ ${#artifacts[@]} = "$before" ]] || fail "integration_partial_dump_was_published"
! grep -q PRIVATE_CREDENTIAL_MARKER "$WORK_ROOT/failure-error" "$WORK_ROOT/failure-output" || fail "integration_secret_in_output"
partials=("$BACKUP_DIRECTORY"/.partial.*)
[[ ${#partials[@]} = 0 ]] || fail "integration_plaintext_left_behind"
OLD_ARTIFACT=$BACKUP_DIRECTORY/duplikat-20000101T000000Z-00000000.tar.gz.gpg
cp -- "$ARTIFACT" "$OLD_ARTIFACT"
touch -t 200001010000 "$OLD_ARTIFACT"
BACKUP_KEEP_MINIMUM=1 bash "$SCRIPT_DIRECTORY/retention.sh" > "$WORK_ROOT/retention-report"
grep -q 'candidate.*duplikat-20000101T000000Z-00000000.tar.gz.gpg' "$WORK_ROOT/retention-report" || fail "integration_retention_candidate_missing"
[[ -f "$OLD_ARTIFACT" ]] || fail "integration_retention_deleted_backup"
[[ -f "$ARTIFACT" ]] || fail "integration_retention_deleted_backup"
cat "$WORK_ROOT/restore-result.json"
printf '{"integration":"passed","authenticated_corruption_rejected":true,"same_server_rejected":true,"nonempty_target_rejected":true,"host_guard_verified":true,"database_guard_verified":true,"backup_lock_verified":true,"partial_publication_rejected":true,"row_counts_verified":true,"retention_deleted_files":false}\n'
