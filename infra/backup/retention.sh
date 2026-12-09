#!/usr/bin/env bash
set -Eeuo pipefail
SCRIPT_DIRECTORY=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
source "$SCRIPT_DIRECTORY/common.sh"
: "${BACKUP_DIRECTORY:?BACKUP_DIRECTORY required}"
DAYS=${BACKUP_RETENTION_DAYS:-30}
KEEP=${BACKUP_KEEP_MINIMUM:-7}
[[ "$DAYS" =~ ^[0-9]{1,4}$ && "$DAYS" -ge 1 && "$KEEP" =~ ^[0-9]{1,3}$ && "$KEEP" -ge 1 ]] || fail "invalid_retention_policy"
ROOT=$(private_directory "$BACKUP_DIRECTORY")
printf 'Report only; no files are deleted. Keep newest %s and files newer than %s days.\n' "$KEEP" "$DAYS"
index=0
cutoff=$(($(date -u +%s) - DAYS*86400))
shopt -s nullglob
artifacts=("$ROOT"/duplikat-????????T??????Z-????????.tar.gz.gpg)
for ((position=${#artifacts[@]}-1; position>=0; position--)); do
    path=${artifacts[$position]}
    [[ -f "$path" && ! -L "$path" ]] || continue
    artifact=${path##*/}
    index=$((index+1))
    if [[ "$index" -gt "$KEEP" && $(stat -c '%Y' "$ROOT/$artifact") -lt "$cutoff" ]]; then
        printf 'candidate\t%s\n' "$artifact"
    fi
done
