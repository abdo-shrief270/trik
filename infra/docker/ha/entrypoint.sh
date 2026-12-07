#!/bin/sh
# Patroni runs PostgreSQL; the read check (port 8009) runs beside it. The container runs with an init process
# (`init: true`), which reaps both.
set -eu
python3 /trik/readcheck.py &
exec patroni /trik/patroni.yml
