#!/usr/bin/env bash
# The Go services on this server (ADR 0017): what runs, their database users, and who takes Meta's deliveries.
# docs/runbooks/go-services.md says when to use which. Ansible turns the services on (go_services: true).
#
#   ./go-services.sh check             what works and what doesn't, in words; changes nothing
#   ./go-services.sh roles             make their two database users, or set their passwords and rights again
#   ./go-services.sh start             start Redpanda and the services, and wait until they are ready
#   ./go-services.sh stop              stop them (not while they take deliveries)
#   ./go-services.sh receive go        Meta's deliveries go to webhook-intake
#   ./go-services.sh receive laravel   back to Laravel, once everything accepted is stored: messages keep their order
#   ./go-services.sh send laravel      wait until the dispatcher has finished what it holds (the switch: Trik HQ › Features)
#   ./go-services.sh make-room         Redpanda keeps the deliveries that are stored already for minutes, not days, until the next start
#   ./go-services.sh receive laravel --lost   back without waiting: only when Redpanda or message-writer can't be repaired
set -euo pipefail
cd "$(dirname "$0")"

HOLD_SECONDS=4 # the edge holds a delivery for 5 (infra/edge/Caddyfile)

say() { printf '%s\n' "$*"; }
stop() { printf 'STOPPED: %s\n' "$*" >&2; exit 1; }
env_value() { sed -n "s/^$1=//p" "${2:-.env}" 2> /dev/null | tail -1; }
compose() { docker compose --profile go "$@"; }

# ---- who takes the deliveries: two files the edge reads for each request
receiver() { if [[ -e switches/whatsapp-intake ]]; then cat switches/whatsapp-receiver; else echo api; fi; }
write_receiver() { printf '%s' "$1" > switches/.receiver && chmod 644 switches/.receiver && mv -f switches/.receiver switches/whatsapp-receiver; }
hold() { write_receiver 127.0.0.2; } # nobody listens there: the edge tries again until the file says somebody else

# ---- Redpanda's and the services' numbers, read inside their own network
metrics() { compose exec -T redpanda curl -fsS -m 3 "http://$1/$2"; }
running() { [[ -n "$(compose ps -q --status running "$1" 2> /dev/null)" ]]; }
# records on a topic that its group hasn't finished: `waiting <topic> <group>` (a partition the group never committed counts whole)
waiting() {
  metrics 127.0.0.1:9644 public_metrics | python3 -c '
import re, sys
topic, group = sys.argv[1:]
end, done = {}, {}
for line in sys.stdin:
    m = re.match(r"redpanda_kafka_(max_offset|consumer_group_committed_offset)\{(.*)\} (\S+)", line)
    if not m: continue
    label = dict(re.findall(r"redpanda_(\w+)=\"([^\"]*)\"", m[2]))
    if label.get("topic") != topic: continue
    if m[1] == "max_offset": end[label["partition"]] = float(m[3])
    elif label.get("group") == group: done[label["partition"]] = float(m[3])
if not end: sys.exit("the topic " + topic + " is not there")
print(int(sum(max(0, n - done.get(p, 0)) for p, n in end.items())))' "$1" "$2"
}
deliveries_waiting() {
  local messages statuses
  messages=$(waiting trik.whatsapp.deliveries message-writer) && statuses=$(waiting trik.whatsapp.statuses message-writer-statuses) && echo $((messages + statuses))
}
in_hand() { metrics webhook-intake:9100 metrics | sed -n 's/^trik_intake_memory_bytes //p'; } # memory set aside for requests: 0 is none

# A delivery with nothing in it, signed as Meta signs: 200 means the intake runs and has the API's app secret.
intake_takes() {
  local secret signature code
  secret=$(env_value META_APP_SECRET app.env)
  [[ -n "$secret" ]] || { say "META_APP_SECRET is empty in app.env (vault: meta_app_secret)"; return 1; }
  # the secret on stdin, not as an argument
  signature=$(printf '%s' "$secret" | python3 -c 'import hashlib,hmac,sys; print(hmac.new(sys.stdin.buffer.read(), b"{}", hashlib.sha256).hexdigest())')
  code=$(compose exec -T redpanda curl -s -m 5 -o /dev/null -w '%{http_code}' -H "X-Hub-Signature-256: sha256=$signature" -d '{}' \
    http://webhook-intake:8080/webhooks/whatsapp/meta_cloud) || true
  [[ "$code" == 200 ]] || { say "webhook-intake answered $code to a signed test call"; return 1; }
}

databases() { env_value GO_DATABASES | tr ' ' '\n' | sed '/^$/d'; } # host:port/database, one per shard

check() {
  local bad=0 name state n
  line() { printf '  %-7s %s\n' "$1" "$2"; [[ "$1" != NO ]] || bad=1; }
  say "Services:"
  for name in redpanda webhook-intake message-writer dispatcher; do
    state=$(docker inspect -f '{{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{end}}' "$(compose ps -aq "$name" 2> /dev/null | head -1)" 2> /dev/null || echo "not made")
    if [[ "$state" == "running healthy" ]]; then line ok "$name"; else line NO "$name is $state"; fi
  done
  if running wake; then line ok wake; else line NO "wake doesn't run: stored messages wait up to 2 minutes for whatsapp:sweep"; fi
  if ! running redpanda; then say "Redpanda doesn't run: nothing more can be checked."; return 1; fi
  say "Receiving:"
  if out=$(intake_takes); then line ok "webhook-intake takes a signed delivery"; else line NO "$out"; fi
  case "$(receiver)" in
    webhook-intake) line ok "Meta's deliveries go to webhook-intake" ;;
    api) line ok "Meta's deliveries go to Laravel (as without the Go services)" ;;
    *) line NO "deliveries are held: run ./go-services.sh receive go, or receive laravel" ;;
  esac
  say "Waiting in Redpanda (0, or a number that goes down):"
  for pair in "messages trik.whatsapp.deliveries message-writer" "statuses trik.whatsapp.statuses message-writer-statuses" "campaign batches trik.whatsapp.sends trik-dispatcher"; do
    read -r name n group <<< "$(sed 's/campaign batches/campaigns/' <<< "$pair")"
    if n=$(waiting "$n" "$group" 2>&1); then line ok "$name: $n"; else line NO "$name: $n"; fi
  done
  say "Room:"
  metrics 127.0.0.1:9644 public_metrics | awk '/^redpanda_storage_disk_free_bytes/ {free=$2} /^redpanda_storage_disk_free_space_alert/ {alert=$2} END {printf "  %-7s %d GB free on the disk\n", (alert > 0 ? "NO" : "ok"), free / 1e9; exit alert > 0}' || bad=1
  awk '/MemAvailable/ {printf "  %-7s %.1f GB of memory available\n", ($2 < 1000000 ? "NO" : "ok"), $2 / 1e6; exit $2 < 1000000}' /proc/meminfo || bad=1
  if [[ "$bad" = 0 ]]; then say "All good."; else say "Something is not right: see the lines with NO, and docs/runbooks/go-services.md."; fi
  return "$bad"
}

# The two users are made by PostgreSQL's superuser: a migration can't. Every shard's database gets their rights; running it
# again sets the vault's passwords and the rights again, and changes nothing else.
roles() {
  local database host port name sql ingest dispatch
  ingest=$(env_value INGEST_PASSWORD go/roles.env) dispatch=$(env_value DISPATCH_PASSWORD go/roles.env)
  [[ "$ingest" =~ ^[A-Za-z0-9]{20,}$ && "$dispatch" =~ ^[A-Za-z0-9]{20,}$ ]] || stop "go/roles.env has no passwords: run Ansible with go_services: true first"
  [[ -n "$(databases)" ]] || stop "GO_DATABASES is empty in .env: run Ansible first"
  while read -r -u 3 database; do
    host=${database%%:*} port=${database#*:} port=${port%%/*} name=${database##*/}
    # the passwords go in on stdin, and not into the server's log
    sql="set log_statement = 'none'; set log_min_duration_statement = -1; set log_min_error_statement = panic;
\\set ingest_password $ingest
\\set dispatch_password $dispatch
$(cat ../postgres/ingest-role.sql ../postgres/dispatch-role.sql)"
    if [[ "$host" == postgres ]]; then
      docker compose exec -T postgres psql -X -q -v ON_ERROR_STOP=1 -U postgres -d "$name" <<< "$sql" > /dev/null || stop "the roles could not be set in $database"
    else
      read -r -s -p "Password of the superuser postgres on $host: " PGPASSWORD; echo
      export PGPASSWORD
      docker compose exec -T -e PGPASSWORD postgres psql -X -q -v ON_ERROR_STOP=1 -h "$host" -p "$port" -U postgres -d "$name" <<< "$sql" > /dev/null || stop "the roles could not be set in $database"
      unset PGPASSWORD
    fi
    say "trik_ingest and trik_dispatch are ready in $name on $host"
  done 3< <(databases)
}

start() {
  [[ "$(env_value COMPOSE_PROFILES)" == go ]] || stop "the Go services are off: set go_services: true in Ansible's vars and run it (--tags app) first"
  docker compose up -d
  say "waiting for the services to be ready (up to 2 minutes)"
  for _ in $(seq 60); do
    if [[ "$(compose ps --format '{{.Service}} {{.Health}}' | grep -cE '^(redpanda|webhook-intake|message-writer|dispatcher) healthy$')" = 4 ]]; then check; return; fi
    sleep 2
  done
  check || true
  stop "not everything is ready; Meta's deliveries still go to $(receiver)"
}

stop_all() {
  [[ "$(receiver)" == api ]] || stop "webhook-intake takes Meta's deliveries: run ./go-services.sh receive laravel first"
  send_laravel
  say "stopping (the dispatcher first finishes the messages it is sending, up to 40 seconds)"
  compose stop dispatcher webhook-intake wake
  compose stop message-writer redpanda
}

# Which campaigns the dispatcher gets is decided in Trik HQ, not here. Off for everybody, it still finishes what it was given: what it
# leaves unfinished (it is killed, it is away) comes back to the workers after 5 minutes.
send_laravel() {
  local on service n='?'
  # the API may be what is broken when somebody rolls back: the workers and the scheduler have the same release
  for service in api worker scheduler; do
    on=$(docker compose exec -T "$service" php artisan whatsapp:dispatcher | tr -d '[:space:]') || true
    [[ ! "$on" =~ ^[0-9]+$ ]] || break
  done
  [[ "$on" =~ ^[0-9]+$ ]] || stop "neither the API nor a worker says who uses the dispatcher; do they run, and does PostgreSQL?"
  [[ "$on" == 0 ]] || stop "the dispatcher sends the campaigns of $on workspaces. In Trik HQ › Features turn \"Fast campaign sender\" (go_dispatcher) off for everyone, then run this again"
  if ! running redpanda; then
    say "Redpanda doesn't run, so nobody knows what the dispatcher still held: waiting 5 minutes, then the workers have all of it"
    sleep 300
    return
  fi
  for try in $(seq 72); do
    n=$(waiting trik.whatsapp.sends trik-dispatcher 2> /dev/null) || n='?'
    [[ "$n" != 0 ]] || { say "The workers send all campaigns; the dispatcher has nothing left."; return; }
    [[ "$try" != 1 ]] || say "waiting for the dispatcher to finish $n batches (up to 6 minutes)"
    sleep 5
  done
  # a send is the dispatcher's for 5 minutes at most, then it can't begin it any more: these are the workers' again
  say "The dispatcher didn't finish $n batches in 6 minutes. Their time is over: the workers send what is left of them."
}

make_room() {
  # what arrives from now on is kept for minutes only too: not while it is the way in
  [[ "$(receiver)" == api ]] || stop "webhook-intake takes Meta's deliveries: run ./go-services.sh receive laravel first"
  [[ "$(deliveries_waiting)" == 0 ]] || stop "deliveries are still waiting in Redpanda: deleting them would lose them. Repair message-writer first"
  compose run --rm --no-deps -T redpanda-setup make-room
  say "Look at the disk again in 20 minutes: ./go-services.sh check. When there is room: ./go-services.sh start (3 days again)"
}

receive_go() {
  mkdir -p switches
  [[ "$(receiver)" != webhook-intake ]] || { say "webhook-intake already takes Meta's deliveries"; return; }
  check || stop "nothing was switched: Laravel keeps taking Meta's deliveries"
  # Laravel's requests in hand end first (they take milliseconds), so nothing newer overtakes them. HUP: a lost SSH connection must not
  # leave the deliveries held
  trap 'write_receiver api; rm -f switches/whatsapp-intake; stop "interrupted: Laravel keeps taking them"' INT TERM HUP
  hold
  touch switches/whatsapp-intake
  sleep 1
  write_receiver webhook-intake
  trap - INT TERM HUP
  say "webhook-intake takes Meta's deliveries now. Watch it for a minute: ./go-services.sh check"
}

receive_laravel() {
  local lost=${1:-} until n='?' hand='?'
  [[ "$(receiver)" != api ]] || { say "Laravel already takes Meta's deliveries"; return; }
  if [[ "$lost" != --lost ]]; then
    trap 'write_receiver webhook-intake; stop "interrupted: webhook-intake keeps taking them"' INT TERM HUP
    hold
    until=$((SECONDS + HOLD_SECONDS))
    while :; do
      # nothing in the intake's hands, then nothing waiting in Redpanda: in this order
      hand=$(in_hand 2> /dev/null) || hand='?'
      if [[ "$hand" == 0 ]] && n=$(deliveries_waiting 2> /dev/null) && [[ "$n" == 0 ]]; then break; fi
      if ((SECONDS >= until)); then
        write_receiver webhook-intake
        stop "deliveries are still waiting in Redpanda (${n:-unknown}): webhook-intake keeps taking them, nothing was lost. Repair message-writer or PostgreSQL first (./go-services.sh check). Only if that can't be done: ./go-services.sh receive laravel --lost"
      fi
    done
  fi
  write_receiver api   # what the edge held goes to Laravel now
  sleep 1              # requests that already saw the mark have read the address
  rm -f switches/whatsapp-intake
  if [[ "$lost" == --lost ]]; then
    say "Laravel takes Meta's deliveries now. What still waits in Redpanda is stored when message-writer comes back, behind newer messages."
  else
    say "Laravel takes Meta's deliveries now, and everything webhook-intake accepted is stored."
  fi
}

case "${1:-} ${2:-}" in
  "check ") check ;;
  "roles ") roles ;;
  "start ") start ;;
  "stop ") stop_all ;;
  "make-room ") make_room ;;
  "send laravel") send_laravel ;;
  "receive go") receive_go ;;
  "receive laravel") receive_laravel "${3:-}" ;;
  *) sed -n '2,14p' "$0"; exit 2 ;;
esac
