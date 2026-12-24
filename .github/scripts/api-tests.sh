#!/usr/bin/env bash
# The API's suite on one of several machines, on all its cores: api-tests.sh <machine> <machines>
# The suite is cut into machines x PROCESSES groups of about the same length (tests/.pest/shards.json has each class's
# time; a class it doesn't know yet is spread over the groups: `vendor/bin/pest --update-shards` writes it again).
# The first groups hold the longest classes, so they go one to each machine in turn.
# Each group is a process of its own with its own copy of the files, databases, Redis databases and temporary folder, so
# groups never see each other. Every group prints how many tests it ran; the workflow's last job adds them up.
set -uo pipefail
machine=$1 machines=$2
processes=${PROCESSES:-4}
total=$((machines * processes))
work=$(mktemp -d)
root=$PWD
admin() { psql -v ON_ERROR_STOP=1 -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d trik_test -qAtc "$1"; }

# roles belong to the server, not to a database: made once here, not by two migrations at the same moment
admin "create role trik_app nologin nosuperuser nobypassrls" && admin "grant trik_app to current_user" || exit 1
for p in $(seq 1 "$processes"); do
  # one after the other: two copies of the same template at once refuse each other. <db>_shard2: tests/Helpers.php
  admin "create database trik_test_$p" && admin "create database trik_test_${p}_shard2" || exit 1
done

pids=()
for p in $(seq 1 "$processes"); do
  group=$(((p - 1) * machines + machine))
  (
    mkdir -p "$work/$p/tmp" && cp -a "$root" "$work/$p/repo" && cd "$work/$p/repo/apps/api" || exit 1
    export TMPDIR=$work/$p/tmp DB_DATABASE=trik_test_$p
    export REDIS_DB=$((p * 3 - 3)) REDIS_CACHE_DB=$((p * 3 - 2)) REDIS_DURABLE_DB=$((p * 3 - 1))
    [ -n "${DB_SHARD_2_DATABASE:-}" ] && export DB_SHARD_2_DATABASE=trik_test_${p}_shard2
    exec vendor/bin/pest --shard="$group/$total"
  ) > "$work/$p.log" 2>&1 &
  pids+=($!)
done

failed=0
mkdir -p "$root/api-tests-result"
for p in $(seq 1 "$processes"); do
  group=$(((p - 1) * machines + machine))
  wait "${pids[$((p - 1))]}"; code=$?
  plain=$(sed 's/\x1b\[[0-9;]*m//g' "$work/$p.log")
  echo "::group::Group $group of $total: $(grep -E '^ *Tests: ' <<< "$plain" | tail -1 | xargs), $(grep -E '^ *Duration: ' <<< "$plain" | tail -1 | xargs)"
  cat "$work/$p.log"; echo "::endgroup::"
  ran=$(grep -E '^ *Tests: ' <<< "$plain" | tail -1 | grep -oE '[0-9]+ (passed|skipped|failed|todo|risky|warning|incomplete|deprecated|notice)[a-z]*' | awk '{n += $1} END {print n + 0}')
  echo "$ran" > "$root/api-tests-result/$group"
  if [ "$code" != 0 ] || [ "$ran" = 0 ]; then
    failed=1
    echo "::error::Group $group of $total failed (exit $code, $ran tests)"
    grep -nE '⨯|FAILED' <<< "$plain" | head -40
  fi
done
exit "$failed"
