#!/usr/bin/env bash
# The receiving path as a whole (ADR 0017): Laravel's migrations, a real Redpanda and PostgreSQL, the Go integration tests,
# then the built services with Laravel's own wake-up and drain behind them. Needs PHP with the API's packages, PostgreSQL
# and Redis in the environment, as the api-setup action leaves them (layout: shards), and Go. Used by CI (services.yml).
#
#   BIN=dir     take webhook-intake, message-writer and writer.test from there instead of building them
set -euo pipefail
cd "$(dirname "$0")/../.."
root=$PWD
work=$(mktemp -d)
bin=${BIN:-$work}
redpanda=${REDPANDA_CONTAINER:-trik-receiving-redpanda}
port=${REDPANDA_PORT:-19192}
owner=${DB_OWNER_USERNAME:-$DB_USERNAME} owner_password=${DB_OWNER_PASSWORD:-$DB_PASSWORD}
ingest_password=${INGEST_PASSWORD:-ingest-test}
pids=()
finish() {
  code=$?
  [ ${#pids[@]} = 0 ] || kill "${pids[@]}" 2> /dev/null || true
  wait || true
  docker rm -f "$redpanda" > /dev/null 2>&1 || true
  if [ "$code" != 0 ]; then tail -n 40 "$work"/*.log || true; fi
  rm -rf "$work"
  exit "$code"
}
trap finish EXIT
sql() { PGPASSWORD=$owner_password psql -v ON_ERROR_STOP=1 -h "$DB_HOST" -p "$DB_PORT" -U "$owner" -d "$1" -qAtc "$2"; }

if [ -z "${BIN:-}" ]; then
  (cd services && go build -o "$work" ./webhook-intake ./message-writer && go test -c -race -tags integration -o "$work/writer.test" ./internal/writer) &
  building=$!
fi
image=$(sed -n 's/^ *image: \(redpandadata\/redpanda:.*\)$/\1/p' docker-compose.yml)
docker run -d --name "$redpanda" --memory 1g -p "127.0.0.1:$port:19092" "$image" redpanda start --mode dev-container --smp 1 --memory 512M \
  --kafka-addr internal://0.0.0.0:9092,external://0.0.0.0:19092 --advertise-kafka-addr "internal://127.0.0.1:9092,external://127.0.0.1:$port" > /dev/null
[ -n "$(sql "$DB_DATABASE" "select 1 from pg_database where datname = '$DB_SHARD_2_DATABASE'")" ] || sql "$DB_DATABASE" "create database $DB_SHARD_2_DATABASE"
(cd apps/api && php artisan trik:migrate --force) > "$work/migrate.log"
[ "${INGEST_CAN_LOG_IN:-}" = yes ] || sql "$DB_DATABASE" "alter role trik_ingest login password '$ingest_password'"
for _ in $(seq 60); do docker exec "$redpanda" rpk cluster health 2> /dev/null | grep -Eq 'Healthy:.+true' && break; sleep 0.5; done
docker exec -i "$redpanda" sh -s < services/topics.sh > "$work/topics.log"
[ -z "${building:-}" ] || wait "$building"

urls() { for db in "$DB_DATABASE" "$DB_SHARD_2_DATABASE"; do echo "postgres://$1:$2@$DB_HOST:$DB_PORT/$db"; done | xargs; }
export TEST_BROKERS=127.0.0.1:$port TEST_REDPANDA_CONTAINER=$redpanda
TEST_INGEST_URLS=$(urls trik_ingest "$ingest_password") TEST_OWNER_URLS=$(urls "$owner" "$owner_password")
export TEST_INGEST_URLS TEST_OWNER_URLS
echo "--- Go against Redpanda and PostgreSQL"
"$bin/writer.test" -test.v -test.timeout 5m > "$work/go.log" 2>&1 || { grep -E '^ +[a-z_]+\.go:|^--- |^panic|DATA RACE' "$work/go.log"; exit 1; }
grep -E '^--- |rows;' "$work/go.log"

echo "--- From Meta's request to the message in the seller's inbox"
secret=test-app-secret
REDPANDA_BROKERS=$TEST_BROKERS META_APP_SECRET=$secret HTTP_ADDR=127.0.0.1:18080 OPS_ADDR=127.0.0.1:19101 "$bin/webhook-intake" > "$work/intake.log" 2>&1 & pids+=($!)
REDPANDA_BROKERS=$TEST_BROKERS DATABASE_URLS=$TEST_INGEST_URLS OPS_ADDR=127.0.0.1:19102 "$bin/message-writer" > "$work/writer.log" 2>&1 & pids+=($!)
cd apps/api
export QUEUE_CONNECTION=redis CACHE_STORE=redis WHATSAPP_QUEUE=receiving-test
php artisan whatsapp:wake > "$work/wake.log" 2>&1 & pids+=($!)
php artisan queue:work redis --queue=receiving-test --sleep=0.1 > "$work/queue.log" 2>&1 & pids+=($!)
for ops in 19101 19102; do
  for _ in $(seq 40); do curl -fs "http://127.0.0.1:$ops/readyz" > /dev/null && break; sleep 0.25; done
  curl -fsS "http://127.0.0.1:$ops/readyz"
done
ws=$(cat /proc/sys/kernel/random/uuid) number=e2e-$RANDOM$RANDOM
shard=${TRIK_SHARD_PLACEMENT:-1}
home=$DB_DATABASE; [ "$shard" = 2 ] && home=$DB_SHARD_2_DATABASE
for db in $(printf '%s\n' "$DB_DATABASE" "$home" | sort -u); do
  sql "$db" "insert into workspaces_organizations (id, name) values ('$ws', 'E2E'); insert into workspaces (id, organization_id, name, slug, shard) values ('$ws', '$ws', 'E2E', 'e2e-$ws', $shard)"
done
sql "$home" "insert into whatsapp_numbers (id, workspace_id, provider, external_id, credentials, created_at) values (gen_random_uuid(), '$ws', 'meta_cloud', '$number', '', now())"
sleep 4 # whatsapp:wake has done its first round, and the writer is in its group: what follows is woken by the insert
for n in 1 2 3 4; do
  body='{"object":"whatsapp_business_account","entry":[{"id":"1","changes":[{"field":"messages","value":{"messaging_product":"whatsapp","metadata":{"phone_number_id":"'$number'"},"contacts":[{"profile":{"name":"Mona"},"wa_id":"201000000001"}],"messages":[{"from":"201000000001","id":"wamid.'$number-$n'","timestamp":"'$(date +%s)'","type":"text","text":{"body":"'$n'"}}]}}]}]}'
  signature=$(printf %s "$body" | openssl dgst -sha256 -hmac "$secret" -r | cut -d' ' -f1)
  code=$(curl -s -o /dev/null -w '%{http_code}' -H "X-Hub-Signature-256: sha256=$signature" -d "$body" http://127.0.0.1:18080/webhooks/whatsapp/meta_cloud)
  [ "$code" = 200 ] || { echo "the intake answered $code"; exit 1; }
done
started=$(date +%s%N)
for _ in $(seq 100); do
  got=$(sql "$home" "select string_agg(body->>'text', ' ' order by id) from whatsapp_messages where workspace_id = '$ws'")
  [ "$got" = "1 2 3 4" ] && break
  sleep 0.1
done
[ "$got" = "1 2 3 4" ] || { echo "the inbox has: $got"; exit 1; }
took=$((($(date +%s%N) - started) / 1000000))
echo "1 2 3 4 are in the inbox after $took ms"
[ "$took" -lt 5000 ] || { echo "whatsapp:sweep would have been as fast: nothing woke the drain"; exit 1; }
curl -fsS http://127.0.0.1:19101/metrics | grep -E '^trik_intake_(answers|records)_total'
curl -fsS http://127.0.0.1:19102/metrics | grep -E '^trik_writer_deliveries_total'
# asked to stop, both end by themselves and without an error
for i in 0 1; do kill -TERM "${pids[$i]}"; wait "${pids[$i]}"; done
