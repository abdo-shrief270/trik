#!/bin/sh
# Waits until the HA stack serves writes on the primary and reads on a synchronous replica (make ha-up, CI).
set -eu
W=${HA_WRITE_PORT:-5452}
R=${HA_READ_PORT:-5453}
export PGPASSWORD=trik PGCONNECT_TIMEOUT=2
for i in $(seq 1 90); do
  if psql -h 127.0.0.1 -p "$W" -U trik -d trik_test -Atc "select not pg_is_in_recovery() and exists (select 1 from pg_stat_replication where sync_state in ('sync', 'quorum'))" 2>/dev/null | grep -qx t \
    && psql -h 127.0.0.1 -p "$R" -U trik -d trik_test -Atc "select pg_is_in_recovery()" 2>/dev/null | grep -qx t; then
    echo "HA ready: writes on :$W (primary), reads on :$R (synchronous replica)"
    exit 0
  fi
  sleep 2
done
echo "HA stack not ready after 180 s" >&2
exit 1
