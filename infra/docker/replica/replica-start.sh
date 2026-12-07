#!/bin/sh
# Copies the primary (pg_basebackup) the first time, then runs as a hot standby named trik_replica: the name the
# primary's synchronous_standby_names waits for.
set -eu

until pg_isready -h primary -U trik -d trik_test > /dev/null 2>&1; do sleep 1; done

if [ ! -s "$PGDATA/PG_VERSION" ]; then
    pg_basebackup -d "host=primary user=trik application_name=trik_replica" -D "$PGDATA" -X stream -R -C -S trik_replica
    # pg_basebackup may write its own application_name: the last setting wins, so name the standby explicitly
    echo "primary_conninfo = 'host=primary user=trik password=trik application_name=trik_replica'" >> "$PGDATA/postgresql.auto.conf"
    chmod 700 "$PGDATA"
fi

exec postgres -c hot_standby=on -c hot_standby_feedback=on
