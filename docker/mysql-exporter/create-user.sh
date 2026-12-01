#!/bin/sh
set -eu

: "${MYSQL_ROOT_PASSWORD:?MYSQL_ROOT_PASSWORD must be set}"
: "${MYSQL_EXPORTER_PASSWORD:?MYSQL_EXPORTER_PASSWORD must be set}"

case "$MYSQL_EXPORTER_PASSWORD" in
    *[!0-9a-f]*|'')
        echo "MYSQL_EXPORTER_PASSWORD must be a non-empty hex value" >&2
        exit 1
        ;;
esac

mysql --protocol=socket -uroot --password="$MYSQL_ROOT_PASSWORD" <<EOSQL
CREATE USER IF NOT EXISTS 'exporter'@'%' IDENTIFIED BY '${MYSQL_EXPORTER_PASSWORD}';
GRANT PROCESS, REPLICATION CLIENT, SELECT ON *.* TO 'exporter'@'%';
EOSQL
