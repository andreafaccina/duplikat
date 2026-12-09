#!/usr/bin/env bash
# Shared by the offline backup tools; never enable shell tracing here.
set -Eeuo pipefail
umask 077

fail() { printf 'duplikat-backup: %s\n' "$1" >&2; exit 1; }
require() { command -v "$1" >/dev/null 2>&1 || fail "required_tool_unavailable"; }
identifier() { [[ "$1" =~ ^[A-Za-z][A-Za-z0-9_]{0,63}$ ]] || fail "invalid_database_identifier"; }
private_file() {
    [[ -f "$1" && ! -L "$1" && -r "$1" ]] || fail "private_input_unavailable"
    case "$(uname -s)" in
        MSYS*|MINGW*) return ;; # Windows ACLs are the host operator's responsibility.
    esac
    local mode
    mode=$(stat -c '%a' "$1")
    (( (8#$mode & 077) == 0 )) || fail "private_input_permissions"
}
private_directory() {
    [[ "$1" = /* && ! -L "$1" ]] || fail "private_directory_requires_absolute_path"
    mkdir -p -- "$1"
    chmod 700 -- "$1"
    (cd -- "$1" && pwd -P)
}
initialize_work_directory() {
    WORK_PARENT=$(cd -- "${TMPDIR:-/tmp}" && pwd -P)
    WORK_DIRECTORY=$(mktemp -d "$WORK_PARENT/duplikat-backup.XXXXXXXX")
}
client_option_path() {
    case "$(uname -s)" in MSYS*|MINGW*) cygpath -w "$1" ;; *) printf '%s\n' "$1" ;; esac
}
query() {
    "$MYSQL_BIN" "--defaults-extra-file=$MYSQL_CNF_NATIVE" --protocol=TCP --batch --skip-column-names --raw \
        --connect-timeout=5 --local-infile=0 "${MYSQL_ENDPOINT[@]}" --execute="$1" 2>>"$ERROR_LOG" | tr -d '\r'
}
dump() {
    "$MYSQLDUMP_BIN" "--defaults-extra-file=$MYSQL_CNF_NATIVE" --protocol=TCP --single-transaction --quick \
        --routines --events --triggers --hex-blob --no-tablespaces --set-gtid-purged=OFF --column-statistics=0 \
        --order-by-primary --skip-comments --skip-dump-date --skip-add-locks --skip-disable-keys \
        --default-character-set=utf8mb4 "${MYSQL_ENDPOINT[@]}" "$DATABASE" 2>>"$ERROR_LOG"
}
fingerprint() {
    "$MYSQL_BIN" "--defaults-extra-file=$MYSQL_CNF_NATIVE" --protocol=TCP --batch --skip-column-names --raw \
        --connect-timeout=5 --local-infile=0 "${MYSQL_ENDPOINT[@]}" "--database=$DATABASE" \
        < "$SCRIPT_DIRECTORY/fingerprint.sql" 2>>"$ERROR_LOG" | tr -d '\r' | sha256sum | cut -d ' ' -f 1
}
hash_file() { sha256sum -- "$1" | cut -d ' ' -f 1; }
snapshot_data_hash() {
    awk 'BEGIN { delimiter=";" } /^DELIMITER / { delimiter=$2; sub(/\r$/, "", delimiter); next }
        delimiter==";" && /^INSERT INTO `/ { sub(/\r$/, ""); print }' "$1" | sha256sum | cut -d ' ' -f 1
}
initialize_clients() {
    MYSQL_BIN=${MYSQL_BIN:-mysql}
    MYSQLDUMP_BIN=${MYSQLDUMP_BIN:-mysqldump}
    for tool in "$MYSQL_BIN" "$MYSQLDUMP_BIN" gpg gpgconf tar gzip sha256sum stat mktemp; do require "$tool"; done
    private_file "$MYSQL_CNF"
    MYSQL_CNF_NATIVE=$(client_option_path "$MYSQL_CNF")
    local version
    version=$(query 'SELECT VERSION()')
    [[ "$version" =~ ^8\.4\.[0-9]+([.-].*)?$ ]] || fail "mysql_84_required"
    "$MYSQLDUMP_BIN" --version 2>>"$ERROR_LOG" | grep -Eq 'Ver 8\.4\.' || fail "mysqldump_84_required"
    MYSQL_VERSION=$version
}
initialize_crypto() {
    private_file "$BACKUP_PASSPHRASE_FILE"
    awk 'END { exit NR != 1 }' "$BACKUP_PASSPHRASE_FILE" || fail "invalid_backup_passphrase_file"
    [[ $(LC_ALL=C grep -Ec '^[A-Za-z0-9_-]{32,256}$' "$BACKUP_PASSPHRASE_FILE") = 1 ]] || fail "invalid_backup_passphrase_file"
    CRYPTO_PARENT=$(cd -- "${TMPDIR:-/tmp}" && pwd -P)
    GPG_HOME=$(mktemp -d "$CRYPTO_PARENT/dkg.XXXXXXXX")
    chmod 700 -- "$GPG_HOME"
    GPG_ARGUMENTS=(--no-options --batch --yes --no-tty --pinentry-mode loopback --no-symkey-cache --homedir "$GPG_HOME" \
        --passphrase-file "$BACKUP_PASSPHRASE_FILE")
}
safe_cleanup() {
    if [[ -n ${GPG_HOME:-} && -n ${CRYPTO_PARENT:-} && "$GPG_HOME" = "$CRYPTO_PARENT"/dkg.* && -d "$GPG_HOME" && ! -L "$GPG_HOME" ]]; then
        gpgconf --homedir "$GPG_HOME" --kill gpg-agent >/dev/null 2>&1 || true
        rm -rf -- "$GPG_HOME"
    fi
    if [[ -n ${WORK_DIRECTORY:-} && -n ${WORK_PARENT:-} && "$WORK_DIRECTORY" = "$WORK_PARENT"/duplikat-backup.* && -d "$WORK_DIRECTORY" && ! -L "$WORK_DIRECTORY" ]]; then
        rm -rf -- "$WORK_DIRECTORY"
    fi
    if [[ -n ${ENCRYPTED_STAGE:-} && -n ${WORK_ROOT:-} && "$ENCRYPTED_STAGE" = "$WORK_ROOT"/.partial.* && -f "$ENCRYPTED_STAGE" && ! -L "$ENCRYPTED_STAGE" ]]; then
        rm -f -- "$ENCRYPTED_STAGE"
    fi
    if [[ ${LOCK_OWNED:-0} = 1 ]]; then rmdir -- "$WORK_ROOT/.backup.lock" 2>/dev/null || true; fi
}
durable_sync() {
    case "$(uname -s)" in MSYS*|MINGW*) return ;; esac
    sync -f "$1"
}
manifest_value() {
    local key=$1
    [[ $(grep -c "^${key}=" "$WORK_DIRECTORY/manifest.tsv") = 1 ]] || fail "invalid_backup_manifest"
    sed -n "s/^${key}=//p" "$WORK_DIRECTORY/manifest.tsv"
}
reject_system_database() {
    case "$DATABASE" in mysql|sys|information_schema|performance_schema) fail "system_database_forbidden" ;; esac
}
