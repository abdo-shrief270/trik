#!/bin/sh
# Runs once, when the primary's data folder is created. The synchronous settings go through ALTER SYSTEM: they take
# effect when the real server starts. Set on the command line instead, they would also apply to the image's temporary
# init server, and its first commit would wait forever for a replica that doesn't exist yet.
set -eu

echo "host replication trik all scram-sha-256" >> "$PGDATA/pg_hba.conf"

psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" <<'SQL'
ALTER SYSTEM SET synchronous_commit = 'remote_apply';
ALTER SYSTEM SET synchronous_standby_names = 'ANY 1 (trik_replica)';
SQL
