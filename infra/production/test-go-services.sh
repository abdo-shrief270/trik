#!/usr/bin/env bash
# Production's own files with the Go services (ADR 0017), from a server that has never heard of them to one that uses them and
# back: Ansible, deploy.sh, go-services.sh, the edge, Redpanda with its users, and Meta writing all the time. What must hold:
# nothing changes while they are off; a half-filled setup is refused; no switch fails a request, breaks a customer's order, stores a
# message twice or touches the other site behind the edge; a release without them, and a broken one, are survived.
#
#   test-go-services.sh [switches|releases]   one half of it (CI runs them side by side); without: all
#
# Its own compose project, network and port on 127.0.0.1, about 3 GB of memory, removed at the end. Needs Docker, Ansible,
# Python and openssl. Used by CI (infra.yml).   API_IMAGE, INTAKE_IMAGE, WRITER_IMAGE, DISPATCHER_IMAGE: images made already
set -euo pipefail
cd "$(dirname "$0")/../.."
part=${1:-all}
[[ "$part" =~ ^(all|switches|releases)$ ]] || { sed -n '2,12p' "$0"; exit 2; }
root=$PWD
export COMPOSE_PROJECT_NAME=${TEST_PROJECT:-trik-go-test} BACKEND_SUBNET=172.31.77.0/24 EDGE_ADDRESS=172.31.77.250 EDGE_BIND=127.0.0.1 EDGE_PORT=${EDGE_PORT:-18443}
export PG_SHARED_BUFFERS=256MB PG_EFFECTIVE_CACHE_SIZE=512MB PG_MEMORY=1g API_MEMORY=1g WORKER_REPLICAS=1 REDPANDA_MEMORY=1g REDPANDA_RAM=700M REDPANDA_MIN_FREE_BYTES=1073741824 GO_WAIT=40
# names that exist nowhere: whatever goes wrong here, nothing can reach the real Trik
export API_DOMAIN=api.go.test APP_DOMAIN=app.go.test LANDING_DOMAIN=go.test ADMIN_DOMAIN=hq.go.test EMBED_DOMAIN=embed.go.test
[[ "$COMPOSE_PROJECT_NAME" != trik ]] || { echo "not on production's own project" >&2; exit 2; }
registry=127.0.0.1:${REGISTRY_PORT:-15999}
work=$(mktemp -d)
app=$work/srv; live=$app/infra/production
step() { printf '\n=== %s\n' "$*"; }
die() { printf 'FAILED: %s\n' "$*" >&2; exit 1; }
finish() {
  code=$?
  if [[ -n "${meta:-}" ]]; then kill -9 "$meta" 2> /dev/null; wait "$meta" 2> /dev/null; fi || true
  if [[ "$code" != 0 && -d "$live" ]]; then (cd "$live" && docker compose --profile go ps -a && docker compose --profile go logs --tail 25 --no-color 2>&1 | grep -v 'postgres-1.*pgbackrest' | tail -150) || true; fi
  [[ ! -d "$live" ]] || (cd "$live" && docker compose --profile go --profile tools down -v --timeout 1 > /dev/null 2>&1) || true
  docker rm -f "$COMPOSE_PROJECT_NAME-registry" > /dev/null 2>&1 || true
  rm -f "$root/infra/ansible/vault.yml"
  sudo -n rm -rf "$work" 2> /dev/null || rm -rf "$work" || true
  exit "$code"
}
[[ ! -e infra/ansible/vault.yml ]] || { echo "infra/ansible/vault.yml exists: this test writes one of its own" >&2; exit 2; }
trap finish EXIT
# shellcheck source=infra/production/test-lib.sh
source infra/production/test-lib.sh

# ---------------------------------------------------------------- images: v2 has the Go services, v1 has none, v3's writer is broken
step "images"
docker rm -f "$COMPOSE_PROJECT_NAME-registry" > /dev/null 2>&1 || true
build_images v2 registry:3
docker run -d --name "$COMPOSE_PROJECT_NAME-registry" -p "$registry:5000" registry:3 > /dev/null
# v1: an API without the command that wakes the drain, an edge that knows no switch
printf 'FROM %s\nUSER root\nRUN rm modules/WhatsApp/src/Infrastructure/Console/WakeCommand.php \\\n && sed -i "s/, WakeCommand::class//" modules/WhatsApp/src/WhatsAppServiceProvider.php\nUSER www-data\n' "$registry/trik-api:v2" | docker build -q -t "$registry/trik-api:v1" - > /dev/null
mkdir "$work/edge1"
python3 - "$work/edge1" << 'PY'
import re, sys
text = open("infra/edge/Caddyfile").read()
old, n = re.subn(r"\t# Meta's deliveries at Trik's own address.*?\n\thandle @meta_deliveries \{.*?\n\t\}\n", "", text, flags=re.S)
assert n == 1 and "meta_deliveries" not in old
open(sys.argv[1] + "/Caddyfile", "w").write(old)
PY
cp infra/edge/cloudflare-ips.caddy "$work/edge1/"
edge_image v1 "$work/edge1"
for name in trik-api trik-edge trik-webhook-intake trik-dispatcher; do docker tag "$registry/$name:v2" "$registry/$name:v3"; done
printf 'FROM %s\nENV WRITER_LANES=nonsense\n' "$registry/trik-message-writer:v2" | docker build -q -t "$registry/trik-message-writer:v3" - > /dev/null
for image in $(docker images --format '{{.Repository}}:{{.Tag}}' | grep "^$registry/"); do docker push -q "$image" > /dev/null; done

# ---------------------------------------------------------------- the server's settings, written by the real Ansible tasks
make_secrets "$app" '*.go.test' go.test neighbour.test
echo '{}' > "$work/go.json"
sql() { (cd "$live" && docker compose exec -T postgres psql -X -qAt -v ON_ERROR_STOP=1 -U postgres -d trik -c "$1"); }
services() { (cd "$live" && docker compose --profile go ps --format '{{.Service}}' | sort | xargs); }
go() { (cd "$live" && ./go-services.sh "$@"); }
deploy() { (cd "$live" && ./deploy.sh "$1"); }

step "a server without the Go services: Ansible with nothing new, and a release"
mkdir -p "$app"
ansible_app || { tail -40 "$work/ansible.log"; die "Ansible with the defaults"; }
mkdir -p "$live/sites"
printf 'neighbour.test {\n\ttls /certs/origin.pem /certs/origin.key\n\trespond "the other product"\n}\n' > "$live/sites/neighbour.caddy"
deploy v2
without="api centrifugo edge lab-worker postgres redis-cache redis-queue scheduler worker"
[[ "$(services)" == "$without" ]] || die "other containers than before: $(services)"
[[ -z "$(docker volume ls -q --filter "name=${COMPOSE_PROJECT_NAME}_redpanda")" && -z "$(ls "$live/go" 2> /dev/null)" ]] || die "something of the Go services is there"

step "an edge that can't have its address: the deploy says that nothing came back, and the next one repairs it" # production, 2026-12-25
taken="$(cd "$live" && docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$(docker compose ps -q centrifugo)")"
if EDGE_ADDRESS="$taken" deploy v1 > "$work/taken.log" 2>&1; then die "a release without an edge counts as live"; fi
grep -E 'Address already in use|^\[deploy' "$work/taken.log" || true
grep -q 'Address already in use' "$work/taken.log" || { tail -20 "$work/taken.log"; die "it failed for another reason"; }
[[ "$(jq -r '.history[0].outcome' "$live/status/release.json")" == not_rolled_back ]] || { tail -20 "$work/taken.log"; die "it doesn't record that the sites are down"; }
deploy v2
[[ "$(services)" == "$without" ]] || die "not repaired: $(services)"
[[ "$(sql "select rolcanlogin from pg_roles where rolname = 'trik_ingest'")" == f ]] || die "trik_ingest can log in"
# a new database's log never holds what a query was given: customers' numbers and messages (roles.sql)
(cd "$live" && docker compose exec -T postgres psql -X -q -U postgres -d trik) <<< "set log_min_duration_statement = 0; select \$1::text \\bind 'value-of-a-customer' \\g /dev/null"
(cd "$live" && docker compose exec -T postgres psql -X -q -U postgres -d trik) <<< "create temp table once (phone text primary key); insert into once values (\$1) \\bind 'value-of-a-customer' \\g
insert into once values (\$1) \\bind 'value-of-a-customer' \\g" 2> /dev/null
sleep 1
(cd "$live" && docker compose logs --no-log-prefix postgres) > "$work/postgres.log" 2>&1
grep -q 'select \$1::text' "$work/postgres.log" || die "the test's statement isn't in PostgreSQL's log"
grep -q 'duplicate key value violates unique constraint "once_pkey"' "$work/postgres.log" || die "the test's error isn't in PostgreSQL's log"
! grep -q 'value-of-a-customer' "$work/postgres.log" || die "PostgreSQL's log holds what a query was given"

new_number() { number=$(printf '9%05d%05d' $RANDOM $RANDOM); }
ws=$(cat /proc/sys/kernel/random/uuid); new_number
sql "insert into workspaces_organizations (id, name) values ('$ws', 'Test'); insert into workspaces (id, organization_id, name, slug) values ('$ws', '$ws', 'Test', 'test-$ws');
  insert into whatsapp_numbers (id, workspace_id, provider, external_id, credentials, created_at) values (gen_random_uuid(), '$ws', 'meta_cloud', '$number', '', now())"

for _ in $(seq 30); do curl -sk --resolve "neighbour.test:$EDGE_PORT:127.0.0.1" -o /dev/null "https://neighbour.test:$EDGE_PORT/" && break; sleep 1; done

# ---- Meta writes from here on. `calls <what> strict`: since the last look every call got its 200, and so did the other site's;
# `loose`: a release may break a call, not the count or the order
python3 infra/production/test-go-services.py "$EDGE_PORT" "$work/calls" "$number" "$app_secret" & meta=$!
calls() { # stop Meta, look, and start it again with a new number
  touch "$work/calls.stop"; wait "$meta"
  python3 - "$work/calls" "$1" "$2" << 'PY'
import json, sys
c, what, strict = json.load(open(sys.argv[1])), sys.argv[2], sys.argv[3] == "strict"
print(f"{what}: {sum(c['taken'].values())} messages taken, {len(c['failed'])} calls failed {sorted(set(c['failed']))}, the other site {c['neighbour']}; {c['slow']} calls took over a second, the slowest {c['slowest']} s")
if strict and (c["failed"] or c["neighbour"]["failed"]): sys.exit("a call failed")
PY
  # every message is in the inbox once, and each customer's in the order they were sent
  local problem=""
  for _ in $(seq 120); do
    problem=$(sql "select provider_message_id from whatsapp_messages where workspace_id = '$ws' and provider_message_id like 'wamid.$number.%' order by id" | python3 -c '
import json, sys
stored = {}
for line in sys.stdin:
    _, _, who, n = line.strip().split(".")
    stored.setdefault(int(who), []).append(int(n))
for phone, n in sorted(json.load(open(sys.argv[1]))["taken"].items()):
    got = stored.get(int(phone[-3:]), [])
    if got != list(range(1, n + 1)): print(f"{phone}: sent 1 to {n}, stored {got[:400]}")' "$work/calls")
    [[ -n "$problem" ]] || break
    sleep 1
  done
  [[ -z "$problem" ]] || { echo "$problem"; die "$1: not every message once and in order"; }
  rm -f "$work/calls" "$work/calls.stop"
  new_number
  sql "update whatsapp_numbers set external_id = '$number' where workspace_id = '$ws'"
  sleep 6 # message-writer forgets the old number
  python3 infra/production/test-go-services.py "$EDGE_PORT" "$work/calls" "$number" "$app_secret" & meta=$!
}
if [[ "$part" != releases ]]; then
sleep 5
calls "without the Go services" strict

step "Ansible refuses a half-filled setup and changes nothing"
sum() { find "$live" -type f \( -name '*.env' -o -name .env \) -exec sha256sum {} + | sort | sha256sum; }
before=$(sum)
echo '{"go_services": true, "go_redpanda_admin_password": "'"$(openssl rand -hex 20)"'"}' > "$work/go.json"
if ansible_app; then die "a half-filled vault was accepted"; fi
grep -q 'go_db_ingest_password' "$work/ansible.log" || { tail -20 "$work/ansible.log"; die "it doesn't name what is missing"; }
[[ "$(sum)" == "$before" ]] || die "a refused run changed the settings"
fi

step "Ansible turns them on; the database users; start"
go_secrets
ansible_app || { tail -40 "$work/ansible.log"; die "Ansible with the Go services"; }
[[ "$(services)" == "$without" ]] || die "Ansible started something"
if go receive go > /dev/null; then die "it switched to an intake that doesn't run"; fi
go roles; go roles
go start
[[ "$(sql "select has_table_privilege('trik_ingest', 'whatsapp_numbers', 'select') or has_table_privilege('trik_dispatch', 'whatsapp_numbers', 'select')")" == f ]] || die "a service's user reads a table"
calls "while they started" loose

if [[ "$part" != releases ]]; then
step "each Redpanda user does its own work only, and no password is in a log, a command line or Redpanda's settings"
password() { python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["go_redpanda_" + sys.argv[2] + "_password"])' "$work/go.json" "$1"; }
as() { local who=$1; shift; (cd "$live" && docker compose --profile go exec -T -e RPK_BROKERS=redpanda:9092 -e RPK_SASL_MECHANISM=SCRAM-SHA-512 -e "RPK_USER=$who" -e "RPK_PASS=$(password "$who")" redpanda timeout 10 "$@" 2>&1) || true; }
refused() { grep -qi 'authoriz' <<< "$1" || die "$2: $1"; }
refused "$(as intake rpk topic consume trik.whatsapp.deliveries -n 1 -o start)" "the intake reads messages"
refused "$(as dispatcher rpk topic consume trik.whatsapp.deliveries -n 1 -o start)" "the dispatcher reads messages"
refused "$(as api rpk topic consume trik.whatsapp.sends -n 1 -o start)" "the API reads campaigns"
refused "$(as api sh -c 'echo x | rpk topic produce trik.whatsapp.deliveries')" "the API writes messages"
refused "$(as writer sh -c 'echo x | rpk topic produce trik.whatsapp.deliveries')" "the writer writes messages"
code=$(cd "$live" && docker compose --profile go exec -T redpanda curl -s -o /dev/null -w '%{http_code}' http://redpanda:9644/v1/security/users)
[[ "$code" == 40[13] ]] || die "Redpanda's admin API answers $code to nobody"
(cd "$live" && docker compose --profile go logs --no-color; docker compose --profile go top; docker inspect "$(docker compose --profile go ps -q redpanda)" "$(docker compose --profile go ps -aq redpanda-setup)") > "$work/seen" 2>&1
python3 - "$work" << 'PY'
import json, sys
work = sys.argv[1]
seen = open(work + "/seen", errors="replace").read()
assert "Redpanda is ready" in seen and '"Config"' in seen, "nothing was looked at"
secrets = {**json.load(open(work + "/go.json")), "meta_app_secret": json.load(open(work + "/vars.json"))["meta_app_secret"]}
found = [name for name, value in secrets.items() if isinstance(value, str) and value in seen]
if found: sys.exit("in a log, a command line or docker inspect: " + ", ".join(found))
PY
fi

if [[ "$part" != releases ]]; then
step "Meta's deliveries go to the intake, back, and there again"
go receive go; sleep 3
go receive laravel; sleep 2
go receive go; sleep 3
if go make-room; then die "it shortened the way in"; fi
calls "three switches" strict

step "nothing goes back to Laravel while the writer is away"
(cd "$live" && docker compose --profile go stop message-writer > /dev/null 2>&1)
sleep 2
if go receive laravel; then die "it switched with deliveries still in Redpanda"; fi
[[ -e "$live/switches/whatsapp-intake" && "$(cat "$live/switches/whatsapp-receiver")" == webhook-intake ]] || die "the intake doesn't take them any more"
sleep 1
# the SSH connection is lost while the edge holds the deliveries
(cd "$live" && exec ./go-services.sh receive laravel) & lost=$!
for _ in $(seq 100); do [[ "$(cat "$live/switches/whatsapp-receiver")" != 127.0.0.2 ]] || break; sleep 0.05; done
kill -HUP "$lost"; if wait "$lost"; then die "it switched with deliveries still in Redpanda"; fi
[[ "$(cat "$live/switches/whatsapp-receiver")" == webhook-intake ]] || die "a lost connection left the deliveries held"
(cd "$live" && docker compose --profile go start message-writer > /dev/null 2>&1)
calls "the writer away for a while" strict

step "without the intake a delivery waits, then fails; Laravel never takes it"
touch "$work/calls.stop"; wait "$meta"; rm -f "$work/calls.stop"
(cd "$live" && docker compose --profile go stop webhook-intake > /dev/null 2>&1)
rows=$(sql "select count(*) from whatsapp_webhook_events")
code=$(curl -sk --resolve "api.go.test:$EDGE_PORT:127.0.0.1" -o /dev/null -w '%{http_code} %{time_total}' -d '{}' "https://api.go.test:$EDGE_PORT/webhooks/whatsapp/meta_cloud")
echo "the edge said $code"
[[ "$code" == 502\ [56]* ]] || die "expected a 502 after 5 seconds"
[[ "$(sql "select count(*) from whatsapp_webhook_events")" == "$rows" ]] || die "Laravel took it"
(cd "$live" && docker compose --profile go start webhook-intake > /dev/null 2>&1)
new_number; sql "update whatsapp_numbers set external_id = '$number' where workspace_id = '$ws'"; sleep 6
python3 infra/production/test-go-services.py "$EDGE_PORT" "$work/calls" "$number" "$app_secret" & meta=$!

step "Redpanda's data is lost: the runbook's way to an empty one"
sleep 3
go receive laravel --lost
(cd "$live" && docker compose --profile go stop redpanda webhook-intake message-writer dispatcher && docker compose --profile go rm -f redpanda redpanda-setup) > /dev/null 2>&1
docker volume rm "${COMPOSE_PROJECT_NAME}_redpanda_data" > /dev/null
go start > /dev/null
go receive go; sleep 3
calls "with a new Redpanda" strict
else
  go receive go
fi

if [[ "$part" != switches ]]; then
step "a release whose writer is broken goes back by itself"
if deploy v3; then die "a broken writer went live"; fi
[[ "$(cat "$live/.live_tag")" == v2 && "$(sed -n 's/^IMAGE_TAG=//p' "$live/.env")" == v2 ]] || die "v2 is not back"
go start > /dev/null
calls "through a failed release" loose

step "a release without them is refused while campaigns use the dispatcher"
forget() { (cd "$live" && docker compose exec -T -e XDG_CONFIG_HOME=/tmp api php artisan tinker --execute="App\\Support\\Features\\Features::invalidate('$ws');" > /dev/null); } # as HQ does with a change
sql "insert into workspace_features (workspace_id, feature, enabled, reason) values ('$ws', 'go_dispatcher', true, 'test')"; forget
if deploy v1; then die "it went back with the dispatcher on"; fi
[[ "$(sed -n 's/^IMAGE_TAG=//p' "$live/.env")" == v2 && "$(cat "$live/switches/whatsapp-receiver")" == webhook-intake ]] || die "the refused rollback changed something"
if go stop; then die "it stopped services in use"; fi
sql "delete from workspace_features where workspace_id = '$ws'"; forget

step "a release without the Go services, then one with them"
deploy v1
[[ "$(services)" == "$without" && ! -e "$live/switches/whatsapp-intake" ]] || die "the Go services still run: $(services)"
calls "through a rollback to a release without them" loose
deploy v2
go start > /dev/null
go receive go
calls "with them again" loose
fi

step "off again"
go receive laravel
go make-room
echo '{"go_services": false}' > "$work/go.json"
if ansible_app; then die "Ansible turned off what still runs"; fi
grep -q 'the Go services run' "$work/ansible.log" || { tail -20 "$work/ansible.log"; die "it doesn't say why"; }
go stop
ansible_app || { tail -40 "$work/ansible.log"; die "Ansible after they were stopped"; }
(cd "$live" && docker compose up -d > /dev/null 2>&1)
grep -qx 'EDGE_ADDRESS=172.30.0.250' "$live/.env" || die "the edge would go back to an address somebody else may have"
[[ "$(services)" == "$without" ]] || die "still running: $(services)"
calls "after turning them off" loose
step "all of it held"
