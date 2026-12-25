#!/bin/sh
# First start only (docker-entrypoint-initdb.d): creates trik_owner, trik_app, trik_api and trik_ingest from
# infra/postgres/roles.sql with the passwords from the environment (without TRIK_INGEST_PASSWORD, trik_ingest can't log
# in). The superuser (postgres) stays for administration only; the apps never use it.
set -eu
: "${TRIK_OWNER_PASSWORD:?}" "${TRIK_API_PASSWORD:?}"

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname trik \
  -v owner_password="$TRIK_OWNER_PASSWORD" \
  -v api_password="$TRIK_API_PASSWORD" \
  -v ingest_password="${TRIK_INGEST_PASSWORD:-}" \
  -f /trik/roles.sql
