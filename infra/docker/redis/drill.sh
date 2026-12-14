#!/bin/sh
# Redis roles drill (make redis-drill, #361): production's redis-queue and redis-cache (pair.sh), with no workers.
#   1. settings and users: the policies production asks for; the app can't FLUSHALL/CONFIG/DEBUG/ACL/KEYS/SWAPDB/MIGRATE/
#      RESTORE, nor FLUSHDB on the queue instance; it may run INFO
#   2. 1,000 queued jobs (+ delayed jobs, a session, a lock, a rate limit, an idempotency response) survive a clean
#      restart, a SIGKILL one second after the last write, and an AOF rewrite followed by a restart
#   3. a full queue instance refuses writes (noeviction) and drops nothing
#   4. the app may flush the cache instance; filled past its maxmemory it evicts and keeps accepting writes; restarted,
#      it comes back empty; the queue instance notices none of it
# Fails (exit 1) on the first broken expectation. Starts and removes its own pair (project trik-redis-drill).
set -eu
cd "$(dirname "$0")"
export REDIS_PAIR_PROJECT=trik-redis-drill
export REDIS_QUEUE_PORT=0 REDIS_CACHE_PORT=0   # any free port: the drill goes through docker exec
P="sh ./pair.sh"
PREFIX=trik-database-   # Laravel's prefix for APP_NAME=Trik (config/database.php)
Q=${PREFIX}queues:default

trap '$P down >/dev/null 2>&1 || true' EXIT
$P down >/dev/null 2>&1 || true
$P up >/dev/null 2>&1

ok() { printf '   ok   %s\n' "$*"; }
fail() { printf '   FAIL %s\n' "$*" >&2; exit 1; }
expect() { # $1: what, $2: expected, $3: actual
  [ "$2" = "$3" ] && ok "$1: $3" || fail "$1: expected '$2', got '$3'"
}
info() { # $1: q|c (admin), $2: field
  $P "$1a" info all | tr -d '\r' | sed -n "s/^$2://p"
}
wait_healthy() { # $1: service
  for _ in $(seq 1 60); do
    s=$(docker inspect -f '{{.State.Health.Status}}' "$REDIS_PAIR_PROJECT-$1-1" 2>/dev/null || echo none)
    [ "$s" = healthy ] && return 0
    sleep 1
  done
  fail "$1 not healthy after 60 s"
}
restart() { # $1: service; restarts it and waits (the healthcheck runs every 10 s, so poll PING instead)
  t0=$(date +%s)
  $P compose restart "$1" >/dev/null 2>&1
  until $P "$(echo "$1" | cut -c7)a" ping 2>/dev/null | grep -q PONG; do sleep 0.2; done
  echo $(( $(date +%s) - t0 ))
}
loaded() { # how long redis-queue's last start took to load its data, from its log
  docker logs --tail 50 "$REDIS_PAIR_PROJECT-redis-queue-1" 2>&1 | grep -o 'DB loaded from [a-z ]*: [0-9.]* seconds' | tail -1
}
snapshot() { # what must never be lost, on the queue instance
  printf 'jobs=%s delayed=%s session=%s lock=%s limiter=%s idempotency=%s' \
    "$($P q llen "$Q")" "$($P q zcard "$Q:delayed")" "$($P q exists "${PREFIX}session:drill")" \
    "$($P q exists "${PREFIX}lock:drill")" "$($P q exists "${PREFIX}limiter:drill")" \
    "$($P q exists "${PREFIX}idempotency:drill")" | tr -d '\r'
}
push_jobs() { # $1: how many, $2: first id; Laravel-shaped payloads (RedisQueue::push)
  $P q eval "
    for i = tonumber(ARGV[1]), tonumber(ARGV[1]) + tonumber(ARGV[2]) - 1 do
      redis.call('rpush', KEYS[1], cjson.encode({uuid = 'drill-' .. i, displayName = 'App\\\\Jobs\\\\Drill',
        job = 'Illuminate\\\\Queue\\\\CallQueuedHandler@call', maxTries = 3, attempts = 0, id = 'drill-' .. i,
        data = {commandName = 'App\\\\Jobs\\\\Drill', command = string.rep('x', 400)}}))
    end
    return redis.call('llen', KEYS[1])" 1 "$Q" "$2" "$1" >/dev/null
}

echo "== 1. settings and users"
expect "queue policy" noeviction "$($P qa config get maxmemory-policy | tail -1 | tr -d '\r')"
expect "queue AOF" yes "$($P qa config get appendonly | tail -1 | tr -d '\r')"
expect "queue fsync" everysec "$($P qa config get appendfsync | tail -1 | tr -d '\r')"
expect "queue maxmemory" 805306368 "$($P qa config get maxmemory | tail -1 | tr -d '\r')"
expect "cache policy" allkeys-lru "$($P ca config get maxmemory-policy | tail -1 | tr -d '\r')"
expect "cache AOF" no "$($P ca config get appendonly | tail -1 | tr -d '\r')"
expect "cache RDB saves" "" "$($P ca config get save | tail -1 | tr -d '\r')"
expect "cache maxmemory" 402653184 "$($P ca config get maxmemory | tail -1 | tr -d '\r')"
for s in queue cache; do
  $P compose exec -T "redis-$s" redis-cli ping | grep -q NOAUTH && ok "$s: no password, no access" || fail "$s answers without a password"
  $P compose exec -T "redis-$s" redis-cli --user health --pass x --no-auth-warning get k | grep -q NOPERM \
    && ok "$s: the health user can only PING" || fail "$s: the health user can do more than PING"
  denied="flushall"; [ "$s" = queue ] && denied="flushall flushdb"
  # the dangerous commands the app never sends (no glob characters: $cmd is split by the shell)
  for cmd in $denied "config get maxmemory" "acl setuser default +@all" "debug object x" bgsave shutdown "replicaof 10.0.0.1 6379" \
    "keys k" "swapdb 0 1" "migrate 127.0.0.1 1 k 0 1" "restore k 0 x" "sort k"; do
    # shellcheck disable=SC2086
    out=$($P "$(echo $s | cut -c1)" $cmd 2>&1 | head -1)
    case "$out" in *NOPERM*|*"not allowed"*) ;; *) fail "$s: the app may run '$cmd' ($out)" ;; esac
  done
  ok "$s: the app can't $(echo "$denied" | tr a-z A-Z | sed 's/ /, /'), CONFIG, ACL, DEBUG, BGSAVE, SHUTDOWN, REPLICAOF, KEYS, SWAPDB, MIGRATE, RESTORE, SORT"
  $P "$(echo $s | cut -c1)" info server | grep -q '^redis_version:' && ok "$s: the app may run INFO (Trik HQ → Health)" || fail "$s: the app can't run INFO"
done
# the cache password doesn't open the queue instance, and the other way round
$P compose exec -T -e REDISCLI_AUTH="${REDIS_CACHE_PASSWORD:-test-cache-secret}" redis-queue redis-cli --no-auth-warning ping 2>&1 \
  | grep -q WRONGPASS && ok "the cache password doesn't open the queue instance" || fail "the passwords are shared"

echo "== 2. 1,000 queued jobs, no workers"
push_jobs 1000 1
for i in $(seq 1 100); do echo "ZADD $Q:delayed $(( $(date +%s) + 3600 )) delayed-$i"; done | $P q >/dev/null
$P q setex "${PREFIX}session:drill" 7200 "a seller's session" >/dev/null
$P q set "${PREFIX}lock:drill" owner NX PX 600000 >/dev/null
$P q setex "${PREFIX}limiter:drill" 3600 7 >/dev/null
$P q setex "${PREFIX}idempotency:drill" 86400 '{"status":201}' >/dev/null
before=$(snapshot)
expect "before" "jobs=1000 delayed=100 session=1 lock=1 limiter=1 idempotency=1" "$before"

secs=$(restart redis-queue)
expect "after a clean restart (${secs} s with Docker; $(loaded))" "$before" "$(snapshot)"

push_jobs 1000 1001
sleep 2   # appendfsync everysec: anything older than ~1 s is on disk
$P compose kill -s SIGKILL redis-queue >/dev/null 2>&1
$P compose up -d redis-queue >/dev/null 2>&1
wait_healthy redis-queue
expect "after SIGKILL 2 s after the last write ($(loaded))" \
  "jobs=2000 delayed=100 session=1 lock=1 limiter=1 idempotency=1" "$(snapshot)"
expect "AOF writes" ok "$(info q aof_last_write_status)"

$P qa bgrewriteaof >/dev/null
for _ in $(seq 1 60); do [ "$(info q aof_rewrite_in_progress)" = 0 ] && [ "$(info q aof_rewrite_scheduled)" = 0 ] && break; sleep 0.5; done
expect "AOF rewrite" ok "$(info q aof_last_bgrewrite_status)"
restart redis-queue >/dev/null
expect "after an AOF rewrite and a restart" "jobs=2000 delayed=100 session=1 lock=1 limiter=1 idempotency=1" "$(snapshot)"

echo "== 3. a full queue instance refuses writes and drops nothing"
used=$(info q used_memory)
$P qa config set maxmemory $(( used + 4 * 1024 * 1024 )) >/dev/null
refused=""
for i in $(seq 1 40); do   # 1 MB values, written server-side (a 1 MB argument is too long for a command line)
  out=$($P q eval "return redis.call('set', KEYS[1], string.rep('x', 1048576))" 1 "${PREFIX}filler:$i" 2>&1 | head -1)
  case "$out" in *OOM*) refused=$i; break ;; esac
done
[ -n "$refused" ] && ok "write refused with OOM after $((refused - 1)) filler values" || fail "a full queue instance accepted every write"
expect "evicted keys" 0 "$(info q evicted_keys)"
expect "everything still there" "jobs=2000 delayed=100 session=1 lock=1 limiter=1 idempotency=1" "$(snapshot)"
$P qa config set maxmemory 768mb >/dev/null
$P q eval "for i = 1, 40 do redis.call('del', KEYS[1] .. i) end return 1" 1 "${PREFIX}filler:" >/dev/null

echo "== 4. the cache instance: flush, fill past maxmemory, then restart"
$P c set trik-cache-flushme 1 >/dev/null
expect "the app may empty the cache (Cache::flush)" OK "$($P c flushdb | tr -d '\r')"
expect "queue instance after the cache flush" "jobs=2000 delayed=100 session=1 lock=1 limiter=1 idempotency=1" "$(snapshot)"
errors=0
for batch in $(seq 1 50); do   # 50 × 10 MB = 500 MB into a 384 MB instance
  out=$($P c eval "for i = 1, 10 do redis.call('set', 'trik-cache-fill:' .. ARGV[1] .. ':' .. i, string.rep('x', 1048576)) end return 1" 0 "$batch" 2>&1)
  [ "$out" = 1 ] || errors=$((errors + 1))
done
expect "cache writes refused" 0 "$errors"
evicted=$(info c evicted_keys)
[ "$evicted" -gt 0 ] && ok "cache evicted $evicted keys" || fail "the cache didn't evict"
used=$(info c used_memory); max=$(info c maxmemory)
[ "$used" -le "$max" ] && ok "cache memory $((used / 1048576)) MB of $((max / 1048576)) MB" || fail "cache over maxmemory: $used > $max"
$P c setex "trik-cache-after" 60 still-writable | grep -q OK && ok "cache still takes writes" || fail "cache refuses writes"
expect "queue instance meanwhile" "jobs=2000 delayed=100 session=1 lock=1 limiter=1 idempotency=1" "$(snapshot)"
secs=$(restart redis-cache)
expect "cache keys after its restart (${secs} s; not persisted)" 0 "$($P c dbsize | tr -d '\r')"
expect "queue instance after the cache restart" "jobs=2000 delayed=100 session=1 lock=1 limiter=1 idempotency=1" "$(snapshot)"

echo "DRILL PASSED"
