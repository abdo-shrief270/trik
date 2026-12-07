#!/bin/sh
# Failover drill (make ha-drill), on the running HA stack (make ha-up). Two rounds, each under constant write + read load:
#   1. kill the primary: Patroni promotes the synchronous replica, HAProxy moves writes to it
#   2. kill the (new) replica: the primary stops waiting for it, reads fall back to the primary
#   3. freeze replay on the replica (alive and connected, not applying): it leaves the read pool, the sync guard
#      suspends synchronous mode so commits go on, and restores it once the replica has caught up
# Each round fails if any acknowledged commit is lost or any read misses a row already acknowledged.
set -eu
cd "$(dirname "$0")"
C="docker compose -f compose.yml"
NET=trik-ha_default

members() { $C exec -T pg1 patronictl -c /trik/patroni.yml list -f json 2>/dev/null \
  || $C exec -T pg2 patronictl -c /trik/patroni.yml list -f json; }
leader() { members | python3 -c 'import json,sys; print(next(m["Member"] for m in json.load(sys.stdin) if m["Role"] == "Leader"))'; }

stuck_round() { # the replica stays up and connected but its replay hangs for 25 s (SIGSTOP on the startup process)
  L=$(leader); R=$([ "$L" = pg1 ] && echo pg2 || echo pg1)
  echo "== round: freeze replay on the replica ($R) for 25 s, 45 s of load"
  docker run --rm --network "$NET" -v "$PWD/drill.py:/drill.py:ro" --entrypoint python3 trik-patroni:local /drill.py 45 haproxy &
  CLIENT=$!
  sleep 8
  PID=$($C exec -T "$R" sh -c "ps -o pid,args | grep '[s]tartup' | awk '{print \$1}'")
  $C exec -T "$R" kill -STOP "$PID"
  echo "   froze replay on $R (pid $PID) at $(date +%T)"
  sleep 25
  $C exec -T "$R" kill -CONT "$PID"
  echo "   unfroze at $(date +%T)"
  wait "$CLIENT" || FAILED=1
  sh ./wait.sh >/dev/null
  echo "   $R is a readable synchronous replica again"
}

round() { # $1: what to kill (leader|replica), $2: seconds
  L=$(leader)
  if [ "$1" = leader ]; then VICTIM=$L; else VICTIM=$([ "$L" = pg1 ] && echo pg2 || echo pg1); fi
  echo "== round: kill the $1 ($VICTIM) after 8 s, $2 s of load"
  docker run --rm --network "$NET" -v "$PWD/drill.py:/drill.py:ro" --entrypoint python3 trik-patroni:local /drill.py "$2" haproxy &
  CLIENT=$!
  sleep 8
  $C kill "$VICTIM" >/dev/null 2>&1
  echo "   killed $VICTIM at $(date +%T)"
  wait "$CLIENT" || FAILED=1
  $C start "$VICTIM" >/dev/null 2>&1
  sh ./wait.sh >/dev/null
  echo "   $VICTIM is back as a synchronous replica"
}

FAILED=0
sh ./wait.sh
round leader 60
round replica 60
stuck_round
[ "$FAILED" = 0 ] && echo "DRILL PASSED" || { echo "DRILL FAILED" >&2; exit 1; }
