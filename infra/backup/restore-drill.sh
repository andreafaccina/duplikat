#!/usr/bin/env bash
set -Eeuo pipefail
SCRIPT_DIRECTORY=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
source "$SCRIPT_DIRECTORY/common.sh"
[[ $# = 1 ]] || fail "one_encrypted_artifact_required"
: "${RESTORE_MYSQL_CNF:?RESTORE_MYSQL_CNF required}" "${RESTORE_DATABASE:?RESTORE_DATABASE required}"
: "${RESTORE_TARGET_HOST:?RESTORE_TARGET_HOST required}" "${RESTORE_ALLOWED_HOST:?RESTORE_ALLOWED_HOST required}"
: "${RESTORE_TARGET_PORT:?RESTORE_TARGET_PORT required}" "${RESTORE_DIRECTORY:?RESTORE_DIRECTORY required}"
: "${BACKUP_PASSPHRASE_FILE:?BACKUP_PASSPHRASE_FILE required}"
[[ "$RESTORE_TARGET_HOST" = "$RESTORE_ALLOWED_HOST" && "$RESTORE_TARGET_HOST" != *[[:space:]]* && "$RESTORE_TARGET_HOST" != -* ]] || fail "restore_host_not_allowlisted"
[[ "$RESTORE_TARGET_PORT" =~ ^[0-9]{1,5}$ && "$RESTORE_TARGET_PORT" -ge 1 && "$RESTORE_TARGET_PORT" -le 65535 ]] || fail "invalid_restore_port"
DATABASE=$RESTORE_DATABASE
identifier "$DATABASE"
reject_system_database
ARTIFACT=$1
private_file "$ARTIFACT"
WORK_ROOT=$(private_directory "$RESTORE_DIRECTORY")
initialize_work_directory
ERROR_LOG=$WORK_DIRECTORY/client-errors.log
trap safe_cleanup EXIT
trap 'exit 143' TERM
trap 'exit 130' INT
initialize_crypto
gpg "${GPG_ARGUMENTS[@]}" --decrypt "$ARTIFACT" > "$WORK_DIRECTORY/bundle.tar.gz" 2>>"$ERROR_LOG" || fail "encrypted_backup_invalid"
tar -tzf "$WORK_DIRECTORY/bundle.tar.gz" 2>>"$ERROR_LOG" | tr -d '\r' > "$WORK_DIRECTORY/entries" || fail "backup_bundle_invalid"
awk '$0!="app-key.secret" && $0!="database.sql" && $0!="manifest.tsv" { invalid=1 }
    { seen[$0]++ } END { exit invalid || NR!=3 || seen["app-key.secret"]!=1 || seen["database.sql"]!=1 || seen["manifest.tsv"]!=1 }' \
    "$WORK_DIRECTORY/entries" || fail "unexpected_backup_entries"
for entry in database.sql manifest.tsv app-key.secret; do
    tar -xOzf "$WORK_DIRECTORY/bundle.tar.gz" "$entry" > "$WORK_DIRECTORY/$entry" 2>>"$ERROR_LOG" || fail "backup_bundle_invalid"
done
[[ $(manifest_value format_version) = 1 && $(manifest_value source_database) = "$DATABASE" && $(manifest_value exports_included) = false ]] || fail "backup_manifest_mismatch"
SOURCE_UUID=$(manifest_value source_server_uuid)
[[ "$SOURCE_UUID" =~ ^[a-fA-F0-9-]{36}$ ]] || fail "invalid_source_server_identity"
[[ $(hash_file "$WORK_DIRECTORY/database.sql") = "$(manifest_value dump_sha256)" && $(hash_file "$WORK_DIRECTORY/app-key.secret") = "$(manifest_value app_key_sha256)" ]] || fail "backup_content_hash_mismatch"
CHARACTER_SET=$(manifest_value character_set)
COLLATION=$(manifest_value collation)
identifier "$CHARACTER_SET"
identifier "$COLLATION"
MYSQL_CNF=$RESTORE_MYSQL_CNF
MYSQL_ENDPOINT=("--host=$RESTORE_TARGET_HOST" "--port=$RESTORE_TARGET_PORT")
initialize_clients
query 'SHOW GRANTS FOR CURRENT_USER' | awk '/^GRANT .* ON \*\.\* TO / {
    line=$0; sub(/^GRANT /, "", line); sub(/ ON \*\.\* TO .*/, "", line);
    count=split(line, privileges, ", "); for (i=1;i<=count;i++) { granted[privileges[i]]=1 }
    } END { exit !(granted["ALL PRIVILEGES"] || (granted["SELECT"] && granted["TRIGGER"] && granted["EVENT"])) }' \
    || fail "restore_metadata_visibility_required"
[[ $(query 'SELECT @@server_uuid') != "$SOURCE_UUID" ]] || fail "source_server_restore_forbidden"
[[ $(query 'SELECT @@event_scheduler') = OFF || $(query 'SELECT @@event_scheduler') = DISABLED ]] || fail "restore_events_must_be_disabled"
OBJECTS=$(query "SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA NOT IN ('mysql','sys','information_schema','performance_schema'))+(SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA NOT IN ('mysql','sys','information_schema','performance_schema'))+(SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA NOT IN ('mysql','sys','information_schema','performance_schema'))")
[[ "$OBJECTS" = 0 ]] || fail "restore_server_must_be_empty"
query "CREATE DATABASE IF NOT EXISTS \`$DATABASE\` CHARACTER SET $CHARACTER_SET COLLATE $COLLATION" > /dev/null
"$MYSQL_BIN" "--defaults-extra-file=$MYSQL_CNF_NATIVE" --protocol=TCP --binary-mode --local-infile=0 "${MYSQL_ENDPOINT[@]}" "--database=$DATABASE" \
    < "$WORK_DIRECTORY/database.sql" > "$WORK_DIRECTORY/import-output" 2>>"$ERROR_LOG" || fail "restore_sql_failed"
[[ $(fingerprint) = "$(manifest_value schema_sha256)" ]] || fail "restored_schema_hash_mismatch"
dump > "$WORK_DIRECTORY/restored.sql"
[[ $(snapshot_data_hash "$WORK_DIRECTORY/restored.sql") = "$(manifest_value data_sha256)" ]] || fail "restored_snapshot_hash_mismatch"
"$MYSQL_BIN" "--defaults-extra-file=$MYSQL_CNF_NATIVE" --protocol=TCP --batch --skip-column-names --raw --local-infile=0 "${MYSQL_ENDPOINT[@]}" "--database=$DATABASE" \
    < "$SCRIPT_DIRECTORY/verify-ledger.sql" > "$WORK_DIRECTORY/core-checks" 2>>"$ERROR_LOG" || fail "restored_core_checks_failed"
awk 'NF != 2 || $2 != 0 { invalid=1 } END { exit invalid || NR<7 }' "$WORK_DIRECTORY/core-checks" || fail "restored_core_checks_failed"
TABLES=$(query "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DATABASE' AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")
TABLE_COUNT=0
ROW_COUNT=0
while IFS= read -r table; do
    identifier "$table"
    rows=$(query "SELECT COUNT(*) FROM \`$DATABASE\`.\`$table\`")
    [[ "$rows" =~ ^[0-9]+$ ]] || fail "restored_row_count_failed"
    printf '%s\t%s\n' "$table" "$rows" >> "$WORK_DIRECTORY/row-counts.tsv"
    TABLE_COUNT=$((TABLE_COUNT+1))
    ROW_COUNT=$((ROW_COUNT+rows))
done <<< "$TABLES"
REPORT=$(mktemp "$WORK_ROOT/.report.XXXXXXXX")
printf '{"status":"verified","mysql_version":"%s","schema_hash_verified":true,"snapshot_hash_verified":true,"core_checks":7,"tables":%s,"rows":%s,"app_key_verified":true,"exports_included":false,"verified_at":"%s"}\n' \
    "$MYSQL_VERSION" "$TABLE_COUNT" "$ROW_COUNT" "$(date -u +%FT%TZ)" > "$REPORT"
chmod 600 "$REPORT"
mv -f -- "$REPORT" "$WORK_ROOT/last-restore-report.json"
cp -- "$WORK_DIRECTORY/row-counts.tsv" "$WORK_ROOT/last-restore-row-counts.tsv"
chmod 600 "$WORK_ROOT/last-restore-row-counts.tsv"
cat "$WORK_ROOT/last-restore-report.json"
