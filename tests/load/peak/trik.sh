#!/usr/bin/env bash
# The load test, machine A: Trik as it runs in production (its compose.yml, its Ansible settings, its scripts), filled with made-up
# sellers, against a Meta that is played by machine B (meta.sh). docs/runbooks/load-test.md says what to rent and what to expect.
#
#   tests/load/peak/trik.sh <address of B> <token B printed> first    3,000 deliveries a second for 10 minutes
#   tests/load/peak/trik.sh <address of B> <token B printed> peak     15,000 events a second for 10 minutes, in and out
#   tests/load/peak/trik.sh down                                      removes all of it from this machine
#   tests/load/peak/trik.sh mutate                                    after a run: does the check see each thing it should? (CI)
#
# WAY=laravel does the same without the Go services: Laravel receives and sends, as with go_services: false. The way can change from run to run.
# REACTIONS=yes: each customer's message sets something off (a developer's webhook, which is written down and never sent), and the check counts them.
# Every number can be set:  SENDS=750 CUSTOMERS=750 SECONDS_LONG=600 (a second, and how long)  KILLS=no (kill nothing)  WORKERS=8
# ANSWER_MS=1500 (how long Meta takes to answer a campaign's message)  HANG=500 (of 100,000: Meta takes it and never answers)
# The second run uses what the first one built. It refuses on a machine that has a real Trik, or anything else in Docker.
# Ends with 0 (passed), 1 (something was lost or wrong), 2 (wrong arguments) or 3 (nothing lost, but not fast enough). GOALS=no: 3 only when it didn't finish.
set -euo pipefail
cd "$(dirname "$0")/../../.."
base=${LOAD_DIR:-$HOME/trik-load}
export COMPOSE_PROJECT_NAME=trik-load BACKEND_SUBNET=172.31.78.0/24 EDGE_ADDRESS=172.31.78.250 EDGE_BIND=${EDGE_BIND:-0.0.0.0} EDGE_PORT=${EDGE_PORT:-443}
export API_DOMAIN=api.load.test APP_DOMAIN=app.load.test LANDING_DOMAIN=load.test ADMIN_DOMAIN=hq.load.test EMBED_DOMAIN=embed.load.test
# shellcheck disable=SC2034 # test-lib.sh reads them
registry=trik-load work=$base/settings app=$base/srv
live=$app/infra/production
say() { printf '[%s] %s\n' "$(date +%H:%M:%S)" "$*"; }
die() { say "STOPPED: $*" >&2; exit 1; }
compose() { (cd "$live" && docker compose --profile go "$@"); }

if [[ "${1:-}" == down ]]; then
  [[ -e "$base/.load-test" ]] || die "$base isn't the load test's folder: nothing removed"
  [[ ! -d "$live" ]] || compose --profile tools down -v --timeout 5
  sudo rm -rf "$base"
  docker images --format '{{.Repository}}:{{.Tag}}' | grep '^trik-load/' | xargs -r docker rmi > /dev/null || true
  exit 0
fi
# shellcheck source=tests/load/peak/guard.sh
source tests/load/peak/guard.sh
guard
if [[ "${1:-}" == mutate ]]; then
  here=$PWD; cd "$live"
  exec python3 "$here/tests/load/peak/mutate.py" "$(find "$base/results" -mindepth 1 -maxdepth 1 -type d | sort | tail -1)"
fi
[[ $# -ge 2 ]] || { sed -n '2,16p' "$0"; exit 2; }
meta=$1 token=$2 size=${3:-first}
[[ "$meta" =~ ^[0-9.]+$ ]] || die "machine B is given by its IP address"
[[ ! -e "$base" || -e "$base/.load-test" || -z "$(ls -A "$base")" ]] || die "$base has something else in it"
case "$size" in
  first) : "${SENDS:=750}" "${CUSTOMERS:=750}" ;;     # 750 × 3 receipts + 750 messages = 3,000 deliveries
  peak) : "${SENDS:=3560}" "${CUSTOMERS:=760}" ;;     # 3,560 sent + 10,680 receipts + 760 messages = 15,000 events
  *) die "first or peak" ;;
esac
: "${SECONDS_LONG:=600}" "${WAY:=go}"
[[ "$WAY" == go || "$WAY" == laravel ]] || die "WAY is go or laravel"
: "${KILLS:=yes}" "${REACTIONS:=no}"
cores=$(nproc) memory=$(awk '/MemTotal/ {print int($2 / 1048576)}' /proc/meminfo) # GB
export WORKER_REPLICAS=${WORKERS:-$cores}
# a quarter of the memory for PostgreSQL's cache, half as its limit; the Go services as in production unless there is plenty
export PG_SHARED_BUFFERS=${PG_SHARED_BUFFERS:-$((memory * 256))MB} PG_EFFECTIVE_CACHE_SIZE=${PG_EFFECTIVE_CACHE_SIZE:-$((memory * 512))MB} PG_MEMORY=${PG_MEMORY:-$((memory * 512))m}
# the API has little to do beside the Go services; receiving itself, it gets what it has in production, or more: a worker per CPU
if [[ "$WAY" == go ]]; then export API_MEMORY=${API_MEMORY:-1g}; else export API_MEMORY=${API_MEMORY:-$((memory >= 28 ? 4 : 2))g}; fi
export EDGE_MEMORY=${EDGE_MEMORY:-1g} REDPANDA_MIN_FREE_BYTES=${REDPANDA_MIN_FREE_BYTES:-5368709120}
if ((memory >= 28)); then
  export EDGE_MEMORY=4g REDPANDA_MEMORY=5g REDPANDA_RAM=4G REDPANDA_SMP=2 REDIS_QUEUE_MAXMEMORY=3gb REDIS_QUEUE_MEMORY=4g INTAKE_MEMORY=1g WRITER_MEMORY=1g DISPATCHER_MEMORY=2g
fi
numbers=$((SENDS > 0 ? (SENDS + 75) / 76 : 10)) # an ordinary number sends 76 a second (95% of Meta's 80)
each=$((SENDS > 0 ? 76 * SECONDS_LONG : 0))
((SENDS == 0 || SENDS >= 76)) || each=$((SENDS * SECONDS_LONG))
run=$(date +%m%d%H%M)
results=$base/results/$run
mkdir -p "$work" "$results"
touch "$base/.load-test" # what "down" may remove
ask() { curl -fsSk --retry 5 --retry-all-errors --max-time 300 -H "Authorization: Bearer $token" "https://$meta:${META_PORT:-8443}$1" "${@:2}"; }

# ---------------------------------------------------------------- Docker, Ansible, the images: the first time only
if ! docker compose version > /dev/null 2>&1 || ! command -v ansible-playbook > /dev/null; then
  say "installing Docker and Ansible"
  sudo apt-get update -q > /dev/null && sudo DEBIAN_FRONTEND=noninteractive apt-get install -yq docker.io docker-compose-v2 docker-buildx ansible openssl > /dev/null
fi
docker info > /dev/null 2>&1 || die "Docker needs root here: run this as root (sudo -i), or add yourself to the group docker"
ask /ca.pem > "$results/ca.pem" || die "machine B doesn't answer at $meta: is meta.sh running, and may this machine reach its port ${META_PORT:-8443}?"
# shellcheck source=infra/production/test-lib.sh
source infra/production/test-lib.sh
if [[ ! -d "$live" || -n "${REBUILD:-}" ]]; then
  say "building Trik's images (about 10 minutes the first time)"
  build_images test
  if [[ ! -e "$work/vars.json" ]]; then
    [[ ! -e infra/ansible/vault.yml ]] || die "infra/ansible/vault.yml exists: this is not a fresh copy of the repository"
    trap 'rm -f infra/ansible/vault.yml' EXIT # made here; left behind it would stop the next try
    make_secrets "$app" '*.load.test' load.test
    go_secrets
    sudo mkdir -p "$live" && sudo chown -R "$(id -un):$(id -gn)" "$app"
    echo 'IMAGE_TAG=test' > "$live/.env"
  fi
  ansible_app || { tail -30 "$work/ansible.log"; rm -f infra/ansible/vault.yml; die "the settings could not be written"; }
  rm -f infra/ansible/vault.yml
fi
[[ -d "$live/go" ]] || die "$base is half made: $0 down, then again"
app_secret=$(sed -n 's/^META_APP_SECRET=//p' "$live/app.env")
dispatcher=all go=true
[[ "$WAY" == go ]] || dispatcher=none go=false
sed -i "s/^GO_SERVICES=.*/GO_SERVICES=$go/" "$live/app.env"
sed -i '/^LOAD_TEST=\|^REACTIONS=\|^FEATURE_DEVELOPER_API=\|^FEATURE_GO_DISPATCHER=\|^META_GRAPH_URL=\|^D360_BASE_URL=/d; s#https://\(api\|app\|embed\)\.trik\.chat#https://\1.load.test#g; s#\.trik\.chat#.load.test#g; s#^MAIL_MAILER=.*#MAIL_MAILER=array#' "$live/app.env"
printf 'LOAD_TEST=yes\nREACTIONS=%s\nFEATURE_DEVELOPER_API=%s\nFEATURE_GO_DISPATCHER=%s\nMETA_GRAPH_URL=https://graph.load.test:%s\nD360_BASE_URL=https://graph.load.test:1\n' "$REACTIONS" "$([[ "$REACTIONS" == yes ]] && echo all || echo none)" "$dispatcher" "${META_PORT:-8443}" >> "$live/app.env"
cp "$results/ca.pem" "$live/graph-ca.pem"
cat > "$live/compose.override.yml" << YML
services:
  api:
    volumes: ["$PWD/tests/load/peak:/load:ro"]
    extra_hosts: ["graph.load.test:$meta"]
  worker:
    # the played Meta's certificate is the only one PHP trusts here
    volumes: ["./graph-ca.pem:/etc/ssl/certs/ca-certificates.crt:ro"]
    extra_hosts: ["graph.load.test:$meta"]
  dispatcher:
    environment: { META_GRAPH_URL: "https://graph.load.test:${META_PORT:-8443}", D360_BASE_URL: "https://graph.load.test:1", SSL_CERT_FILE: /graph-ca.pem }
    volumes: ["./graph-ca.pem:/graph-ca.pem:ro"]
    extra_hosts: ["graph.load.test:$meta"]
YML

# ---------------------------------------------------------------- start Trik, empty
say "starting Trik, the way of $WAY ($cores CPUs, $memory GB, $WORKER_REPLICAS workers)"
compose down --timeout 5 -v > /dev/null 2>&1 || true # a run starts from nothing: an old one's rows would be counted
rm -f "$live"/switches/*
start_laravel() {
  (cd "$live" && COMPOSE_PROFILES='' docker compose up -d) || return 1
  # not --wait: Ubuntu 24.04's Compose gives up on a container that has no health check, as the workers
  for _ in $(seq 90); do
    [[ "$(compose ps --format '{{.Health}}' api)" != healthy ]] || return 0
    sleep 2
  done
  return 1
}
# PostgreSQL counts its statements, for the table "What one event costs PostgreSQL": the same on every machine, however fast it is
count_statements() {
  sql "alter system set shared_preload_libraries = 'pg_stat_statements'" && sql "alter system set pg_stat_statements.track_planning = on" \
    && compose restart postgres && compose up -d --wait postgres && sql 'create extension if not exists pg_stat_statements'
}
sql() { compose exec -T postgres psql -U postgres -d trik -XqAtc "$1"; }
start_go() { (cd "$live" && ./go-services.sh roles && ./go-services.sh start && ./go-services.sh receive go); }
# each step by &&: bash doesn't stop at an error in front of ||
{
  compose up -d postgres redis-queue redis-cache && compose run --rm -T migrate && count_statements && "start_$WAY"
} > "$results/start.log" 2>&1 || { tail -40 "$results/start.log"; die "Trik doesn't start: $results/start.log"; }

if [[ "$REACTIONS" == yes ]]; then # nothing is called: they are never due
  compose exec -T postgres psql -U postgres -d trik -Xqc "create function load_never_due() returns trigger language plpgsql as 'begin new.next_attempt_at := now() + interval ''1 year''; return new; end'; create trigger load_never_due before insert on developer_webhook_deliveries for each row execute function load_never_due()"
fi
say "making $numbers numbers and $((numbers * each)) campaign messages"
compose exec -T api php /load/seed.php make "$numbers" "$each" "$run" > "$results/numbers.json" 2> "$results/seed.log" || { tail -20 "$results/seed.log" "$results/numbers.json"; die "the test's data could not be made"; }
compose exec -T postgres psql -U postgres -d trik -Xqc 'vacuum analyze' > /dev/null
mine=${EDGE_BIND}; [[ "$mine" != 0.0.0.0 ]] || mine=$(ip -4 route get "$meta" | sed -n 's/.* src \([0-9.]*\).*/\1/p')
python3 - "$run" "$mine:$EDGE_PORT" "$app_secret" "$SECONDS_LONG" "$CUSTOMERS" "$SENDS" "$((numbers * each))" "$results/numbers.json" "${CONTACTS:-$((CUSTOMERS * 20 / numbers + 10))}" "${FAULTS:-yes}" "${ANSWER_MS:-150}" "${HANG:-0}" > "$results/plan.json" << 'PY'
import json, sys
run, target, secret, seconds, customers, sends, messages, numbers, contacts, faults, answer, hang = sys.argv[1:]
json.dump({"run": run, "target": target, "secret": secret, "seconds": int(seconds), "customers_per_second": int(customers), "sends_per_second": int(sends), "campaign_messages": int(messages), "contacts": int(contacts), "numbers": json.load(open(numbers)),
           # Meta answers in 75 to 225 ms, one in a hundred five times as slowly; the receipts come 1, 2 and 4 seconds later
           "answer_ms": int(answer), "receipts_ms": [1000, 2000, 4000],
           # one in twenty reports before its own answer is there
           "early": 5000,
           # one delivery in two hundred comes a second time, after its 200
           "again": 500,
           # of 100,000: a throttle pauses the whole number for seconds, so there are few
           "faults": ({"throttled": 5, "refused": 500, "busy": 200, "gateway": 50, "no_answer": 20} if faults == "yes" else {}) | {"hang": int(hang)}}, sys.stdout)
PY
ask /plan --data-binary "@$results/plan.json" > /dev/null

# ---------------------------------------------------------------- the load
victims=""
if [[ "$KILLS" == yes && "$WAY" == go ]]; then victims=${VICTIMS:-dispatcher,webhook-intake,message-writer,redpanda,postgres}; fi
if [[ "$KILLS" == yes && "$WAY" == laravel ]]; then victims=${VICTIMS:-api,worker,postgres}; fi
gap=$(python3 -c "print(max(6, $SECONDS_LONG / 6.5))")
say "go: $SENDS campaign messages, $((3 * SENDS)) receipts and $CUSTOMERS customers' messages a second for $SECONDS_LONG seconds; to be killed on the way: ${victims:-nothing}"
sql 'select pg_stat_statements_reset()' > /dev/null
started=$(date +%s.%N)
ask /start -X POST > /dev/null || die "machine B doesn't answer any more"
(cd "$live" && exec python3 "$OLDPWD/tests/load/peak/watch.py" "$results/watch.jsonl" --way "$WAY" --kill "$victims" --every "$gap" --first "$gap") & watcher=$!
trap 'kill "$watcher" 2> /dev/null || true' EXIT
[[ "$SENDS" == 0 ]] || compose exec -T api php /load/seed.php start "$run"
drained="" limit=$(($(date +%s) + SECONDS_LONG + ${PATIENCE:-1800})) woken=$SECONDS stood=0
while (($(date +%s) < limit)); do
  sleep 5
  if ((SENDS > 0 && SECONDS - woken >= 60)); then # as the campaigns' tick does every minute: a broadcast whose job died goes on
    woken=$SECONDS
    # for Laravel only one that stood still, as the tick has it: each start is 8 more workers sending at once, and fewer for the customers
    compose exec -T api php /load/seed.php "$([[ "$WAY" == go ]] && echo start || echo tick)" "$run" > /dev/null 2>&1 || true
  fi
  line=$(ask /state | python3 -c '
import json, sys
s, last = json.load(sys.stdin), [json.loads(l) for l in open(sys.argv[1])][-8:]
l = next((x for x in reversed(last) if "waiting" in x and "drain" in x), None)
second = int(s["elapsed"])
now = lambda series: sum(series[max(0, second - 6):max(0, second - 1)]) // 5
waiting = sum(l["waiting"].values()) if l else -1
drain = sum(l["drain"].values()) if l else -1
over = s["elapsed"] > int(sys.argv[2]) + 6 and s["waiting"] + s["coming"] + s["overdue"] == 0 and l and waiting + drain + l.get("queued", 0) == 0
e = s["elapsed"]
print(("over" if over else "on") + f" {e:.0f} s: {now(s["customers"]["per_second"])} messages, {now(s["receipts"]["per_second"])} receipts, {now(s["sends_per_second"])} sent a second; waiting: {s["waiting"]} at Meta, {waiting} in Redpanda, {drain} in PostgreSQL, {(l or {}).get("queued", "?")} to send")
' "$results/watch.jsonl" "$SECONDS_LONG" 2> /dev/null) || continue
  say "${line#* }"
  # Campaign messages a killed process had taken wait for their lease (5 minutes, DrainBroadcast::LEASE_SECONDS), and nothing else is left to do: that is the
  # design and not a slow machine, so up to 3 minutes of standing still don't count. While anything moves or waits elsewhere, the time runs.
  if [[ -n "$victims" && "$line" == "on "*" 0 messages, 0 receipts, 0 sent a second; waiting: 0 at Meta, 0 in Redpanda, 0 in PostgreSQL, "* ]] && ((stood < 180)); then
    stood=$((stood + 5)) limit=$((limit + 5))
  fi
  if [[ "$line" == over* ]]; then
    [[ -z "$drained" ]] || break # twice in a row: the first look can be from before the last receipts
    drained=$(date +%s.%N)
  else
    drained=""
  fi
done
on_time=yes
if [[ -z "$drained" ]]; then
  # what is there can only be compared once it stands still
  say "not everything was processed in time: this is more than the machine carries. Meta stops, Trik finishes what it has taken"
  drained=$(date +%s.%N) on_time=no stopped=""
  ask /stop -X POST > /dev/null || die "machine B doesn't answer any more: what Meta did can't be compared. Start meta.sh and this again"
  # campaigns too: a message sent while the two are compared is in one of them only. Trik's own cancel: what is at Meta still gets its
  # outcome, within the 20 s a call may take (the dispatcher: 40)
  for _ in 1 2 3 4 5; do
    ! compose exec -T api php /load/seed.php stop "$run" > "$results/stop.log" 2>&1 || { stopped=$(date +%s); break; }
    sleep 10
  done
  [[ -n "$stopped" ]] || { tail -5 "$results/stop.log"; die "the campaigns can't be stopped: what Meta did can't be compared"; }
  sleep 45
  for _ in $(seq 60); do
    still=$(tail -8 "$results/watch.jsonl" | python3 -c '
import json, sys
# two looks since then that found nothing; one that PostgreSQL did not answer says nothing
looks = [l for l in map(json.loads, sys.stdin) if l["at"] > float(sys.argv[1]) + 30 and "waiting" in l and "drain" in l][-2:]
print("no" if len(looks) == 2 and not any(sum(l["waiting"][k] for k in ("messages", "statuses")) + sum(l["drain"].values()) for l in looks) else "yes")' "$stopped")
    [[ "$still" != no ]] || break
    sleep 5
  done
fi
kill "$watcher" 2> /dev/null || true; wait "$watcher" 2> /dev/null || true

# ---------------------------------------------------------------- the check and the table
say "comparing what Meta did with what Trik has"
quiet=$(python3 - "$results/watch.jsonl" "$started" << 'PY'
import json, sys
print(",".join(f"{int(l['at'] - float(sys.argv[2])) - 1}-{int(l['at'] - float(sys.argv[2])) + 20}" for l in map(json.loads, open(sys.argv[1])) if "killed" in l))
PY
)
ask "/state?without=$quiet" > "$results/state.json"
ask /truth > "$results/truth.gz" || die "machine B doesn't answer any more: what Meta did can't be compared. Start meta.sh and this again"
early_jobs=$(compose logs --no-log-prefix worker 2> /dev/null | grep -c 'ApplyEarlyStatuses.*DONE' || true)
disk=""
[[ "$WAY" != go ]] || disk="Redpanda $(compose exec -T redpanda du -sm /var/lib/redpanda/data | cut -f1) MB, "
disk+="PostgreSQL $(compose exec -T postgres du -sm /var/lib/postgresql | cut -f1) MB"
python3 -c 'import json, sys; json.dump({"started": float(sys.argv[1]), "drained": float(sys.argv[2]), "machine": sys.argv[3], "disk": sys.argv[4], "early_jobs": sys.argv[5], "on_time": sys.argv[7] == "yes", "victims": sys.argv[8], "goals": sys.argv[9] == "yes", "way": sys.argv[10], "reactions": sys.argv[11] == "yes",
  "restarts": {s: sum(int(n) for t, n in map(str.split, sys.argv[6].splitlines()) if t == s) for s in {l.split()[0] for l in sys.argv[6].splitlines()}}}, sys.stdout)' \
  "$started" "$drained" "$cores CPUs, $memory GB, $WORKER_REPLICAS workers" "$disk" "$early_jobs" \
  "$(compose ps -aq | xargs docker inspect -f '{{index .Config.Labels "com.docker.compose.service"}} {{.RestartCount}}')" "$on_time" "$victims" "${GOALS:-yes}" "$WAY" "$REACTIONS" > "$results/times.json"
code=0
(cd "$live" && python3 "$OLDPWD/tests/load/peak/check.py" "$results") | tee "$results/result.md" || code=$?
say "the table is in $results/result.md"
exit "$code"
