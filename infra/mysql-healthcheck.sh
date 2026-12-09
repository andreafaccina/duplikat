#!/bin/sh
set -eu
MYSQL_PWD="$(cat /run/secrets/db_runtime_password)" \
    mysql --protocol=tcp -h 127.0.0.1 -u duplikat_runtime --database="$MYSQL_DATABASE" --batch --skip-column-names -e 'SELECT 1' >/dev/null 2>&1
