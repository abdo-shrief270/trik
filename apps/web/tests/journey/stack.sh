#!/usr/bin/env bash
# A copy of Trik on this machine, for the journey test (docs/frontend/browser-tests.md, "The journey"):
#
#   tests/journey/stack.sh <command…>     starts everything, runs the command, ends everything
#
# The real API (Octane), two queue workers, the scheduler and Centrifugo, from this checkout, on an empty database of its own. Around it
# everything Trik talks to is played here: Meta and Shopify by outside.mjs, the mailbox by Mailpit. From the moment the API starts, the kernel
# lets nothing of it reach another machine (systemd's IPAddressDeny), the browser included; Centrifugo and Mailpit are containers beside it.
#
# Needs PostgreSQL and Redis (DB_PORT, always; DB_HOST, DB_USERNAME, DB_PASSWORD, REDIS_HOST, REDIS_PORT…; in CI: .github/actions/api-setup), PHP with
# Swoole, Docker, systemd, `composer install`, and the built app (`pnpm generate`).
set -euo pipefail
cd "$(dirname "$0")/../../../.." # the repository

# shellcheck source=/dev/null
[ -z "${JOURNEY_FENCED:-}" ] || { . "$JOURNEY_FENCED"; rm -f "$JOURNEY_FENCED"; } # sudo doesn't hand the environment on; read once, then gone
export JOURNEY_DIR=${JOURNEY_DIR:-/tmp/trik-journey}
export API_PORT=${API_PORT:-8080} APP_PORT=${APP_PORT:-3000} LIVE_PORT=${LIVE_PORT:-8000} OUTSIDE_PORT=${OUTSIDE_PORT:-8090} SMTP_PORT=${SMTP_PORT:-1025} MAILBOX_PORT=${MAILBOX_PORT:-8025}
export DB_CONNECTION=pgsql DB_HOST=${DB_HOST:-127.0.0.1} DB_PORT=${DB_PORT:-} DB_USERNAME=${DB_USERNAME:-trik} DB_PASSWORD=${DB_PASSWORD:-trik} DB_DATABASE=${JOURNEY_DATABASE:-trik_journey}
export PGPASSWORD=$DB_PASSWORD
db() { psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d postgres -qAt "$@"; }
say() { echo "journey: $*"; }

if [ -z "${JOURNEY_FENCED:-}" ]; then
  [ -f apps/web/.output/public/index.html ] || { say "no built app: run \`pnpm generate\` in apps/web first"; exit 1; }
  case "$DB_HOST" in 127.0.0.1|localhost) ;; *) say "the database must be on this machine, not on $DB_HOST"; exit 1 ;; esac
  # a machine may have more than one PostgreSQL, and the one at the usual port may be somebody's real data
  [ -n "$DB_PORT" ] || { say "say which PostgreSQL of this machine it may use: DB_PORT"; exit 1; }
  # it empties both, so it takes only what it made itself
  [[ "$DB_DATABASE" == trik_journey* ]] || { say "its database is called trik_journey…, not $DB_DATABASE"; exit 1; }
  [ ! -e "$JOURNEY_DIR" ] || [ -e "$JOURNEY_DIR/made-by-stack.sh" ] || { say "$JOURNEY_DIR is there already, and isn't an earlier journey's"; exit 1; }
  rm -rf "$JOURNEY_DIR"; mkdir -p "$JOURNEY_DIR"/{logs,php,storage/{app,logs,framework/{cache/data,sessions,views}}}; touch "$JOURNEY_DIR/made-by-stack.sh"

  # every secret of this run is made here, and worth nothing outside it
  secret() { openssl rand -hex 24; }
  APP_KEY="base64:$(openssl rand -base64 32)"; TOMBSTONE_KEY=$(secret); SHOPIFY_CLIENT_SECRET=$(secret); COURIERS_FAKE_SECRET=$(secret); CENTRIFUGO_API_KEY=$(secret); CENTRIFUGO_TOKEN_HMAC_SECRET=$(secret)
  export APP_KEY TOMBSTONE_KEY SHOPIFY_CLIENT_SECRET COURIERS_FAKE_SECRET CENTRIFUGO_API_KEY CENTRIFUGO_TOKEN_HMAC_SECRET

  # Shopify's calls go to https://<shop>.myshopify.com whatever the settings say: they arrive at outside.mjs, which shows this certificate
  openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj "/CN=Trik journey" -addext "subjectAltName=DNS:*.myshopify.com" \
    -keyout "$JOURNEY_DIR/outside.key" -out "$JOURNEY_DIR/outside.pem" 2> /dev/null
  printf 'curl.cainfo=%s\nopenssl.cafile=%s\nopcache.enable_cli=1\nopcache.jit=0\n' "$JOURNEY_DIR/outside.pem" "$JOURNEY_DIR/outside.pem" > "$JOURNEY_DIR/php/journey.ini"

  infra/production/test-images.sh centrifugo/centrifugo:v6 axllent/mailpit:v1.34
  gone() { docker rm -f trik-journey-centrifugo trik-journey-mailpit > /dev/null 2>&1 || true; }
  gone
  trap gone EXIT
  docker run -d --name trik-journey-centrifugo -p "127.0.0.1:$LIVE_PORT:8000" -v "$PWD/infra/docker/centrifugo/config.json:/centrifugo/config.json:ro" -e CENTRIFUGO_CLIENT_ALLOWED_ORIGINS="http://localhost:$APP_PORT" \
    -e CENTRIFUGO_HTTP_API_KEY="$CENTRIFUGO_API_KEY" -e CENTRIFUGO_CLIENT_TOKEN_HMAC_SECRET_KEY="$CENTRIFUGO_TOKEN_HMAC_SECRET" centrifugo/centrifugo:v6 centrifugo --config=/centrifugo/config.json > /dev/null
  docker run -d --name trik-journey-mailpit -p "127.0.0.1:$SMTP_PORT:1025" -p "127.0.0.1:$MAILBOX_PORT:8025" axllent/mailpit:v1.34 > /dev/null
  db -c "drop database if exists $DB_DATABASE with (force)" -c "create database $DB_DATABASE"

  sudo=; [ "$(id -u)" = 0 ] || sudo=sudo
  (umask 077; export -p > "$JOURNEY_DIR/environment")
  # everything from here on is in one unit of its own, which may talk to this machine only
  $sudo systemd-run --quiet --scope --collect --uid="$(id -u)" --gid="$(id -g)" -p IPAddressDeny=any -p IPAddressAllow=localhost env JOURNEY_FENCED="$JOURNEY_DIR/environment" "$PWD/apps/web/tests/journey/stack.sh" "$@"
  exit
fi

# 192.0.2.1 is nobody's (RFC 5737): without the fence this letter to it goes out, and is lost
if bash -c 'echo > /dev/udp/192.0.2.1/9' 2> /dev/null; then
  say "the fence doesn't hold: this machine can reach others. Nothing was started."; exit 1
fi

api=http://localhost:$API_PORT app=http://localhost:$APP_PORT
# as production runs it (cached settings and routes, Redis queues, no debug pages), with every feature on: outside production that is the default
export APP_ENV=staging APP_DEBUG=false APP_NAME=Trik APP_LOCALE=en APP_URL="$api" FRONTEND_URL="$app" CORS_ALLOWED_ORIGINS="$app" SANCTUM_STATEFUL_DOMAINS="localhost:$APP_PORT" SESSION_DRIVER=database \
  DB_URL="" DB_OWNER_URL="" DB_OWNER_USERNAME="$DB_USERNAME" DB_OWNER_PASSWORD="$DB_PASSWORD" DB_READ_HOST="" TRIK_SHARDS=1 TRIK_SHARD_PLACEMENT="" LOG_FORMAT=line \
  DB_ROLE=trik_app CACHE_STORE=redis QUEUE_CONNECTION=redis REDIS_CLIENT=phpredis REDIS_PREFIX="${JOURNEY_PREFIX:-trik-journey-}" CACHE_PREFIX="${JOURNEY_PREFIX:-trik-journey-}cache-" OCTANE_SERVER=swoole \
  LOG_CHANNEL=single LOG_LEVEL=info LOG_REDACT=true FEATURE_COMMERCE=all FEATURE_RISK=all FEATURE_CAMPAIGNS=all \
  MAIL_MAILER=smtp MAIL_HOST=127.0.0.1 MAIL_PORT="$SMTP_PORT" MAIL_FROM_ADDRESS=hello@trik.test MAIL_FROM_NAME=Trik \
  CENTRIFUGO_API_URL="http://127.0.0.1:$LIVE_PORT/api" META_GRAPH_URL="http://127.0.0.1:$OUTSIDE_PORT" SHOPIFY_CLIENT_ID=journey-app HTTPS_PROXY="http://127.0.0.1:$OUTSIDE_PORT" NO_PROXY=127.0.0.1,localhost \
  LARAVEL_STORAGE_PATH="$JOURNEY_DIR/storage" APP_CONFIG_CACHE="$JOURNEY_DIR/php/config.php" APP_ROUTES_CACHE="$JOURNEY_DIR/php/routes.php" APP_EVENTS_CACHE="$JOURNEY_DIR/php/events.php" PHP_INI_SCAN_DIR=":$JOURNEY_DIR/php"

groups=()
stop() {
  for pid in "${groups[@]}"; do kill -TERM -- "-$pid" 2> /dev/null || true; done
  for _ in $(seq 20); do pgrep -g "$(IFS=,; echo "${groups[*]}")" > /dev/null 2>&1 || break; sleep 0.2; done
  for pid in "${groups[@]}"; do kill -KILL -- "-$pid" 2> /dev/null || true; done
}
trap stop EXIT
start() { # <name> <command…>: in a process group of its own, so its children end with it
  local name=$1; shift
  setsid "$@" > "$JOURNEY_DIR/logs/$name.log" 2>&1 &
  groups+=($!)
}
answers() { # <name> <address>
  for _ in $(seq 120); do curl -fsS -o /dev/null "$2" 2> /dev/null && return 0; sleep 0.5; done
  say "$1 did not start"; tail -40 "$JOURNEY_DIR/logs/$1.log" "$JOURNEY_DIR/storage/logs/laravel.log" 2> /dev/null; exit 1
}

start outside node apps/web/tests/journey/outside.mjs
start app env PORT="$APP_PORT" NUXT_PUBLIC_API_BASE="$api/v1" NUXT_PUBLIC_CENTRIFUGO_URL="ws://localhost:$LIVE_PORT/connection/websocket" node apps/web/tests/e2e/serve.mjs
(
  cd apps/api
  # what apps/api/.env says is part of the settings too: nothing is migrated while any connection leads to another database
  # shellcheck disable=SC2016 # PHP's own variables
  php artisan config:cache && php artisan route:cache && php artisan event:cache &&
  php -r 'foreach ((require $argv[1])["database"]["connections"] as $name => $c) if ($c["driver"] === "pgsql" && ("$c[url]|$c[host]|$c[port]|$c[database]" !== $argv[2] || isset($c["read"]))) { echo "journey: the connection $name leads to another database\n"; exit(1); }' \
    "$APP_CONFIG_CACHE" "|$DB_HOST|$DB_PORT|$DB_DATABASE" && php artisan trik:migrate --force
) > "$JOURNEY_DIR/logs/migrate.log" 2>&1 || { say "the database could not be made"; tail -40 "$JOURNEY_DIR/logs/migrate.log"; exit 1; }
if php -m | grep -qix swoole; then
  start api php apps/api/artisan octane:start --server=swoole --workers=4 --host=127.0.0.1 --port="$API_PORT"
else
  say "PHP has no Swoole here: the API runs without Octane (in CI it runs with it)"
  start api env -C apps/api/public PHP_CLI_SERVER_WORKERS=6 php -S "127.0.0.1:$API_PORT" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
fi
for n in 1 2; do start "worker-$n" php -d memory_limit=384M apps/api/artisan queue:work redis --queue=default --sleep=1 --tries=3 --max-time=3600 --memory=256; done
start scheduler php apps/api/artisan schedule:work
answers outside "http://127.0.0.1:$OUTSIDE_PORT/up"
answers app "$app"
answers api "http://127.0.0.1:$API_PORT/healthz"
say "Trik runs at $app (its logs: $JOURNEY_DIR)"
"$@"
