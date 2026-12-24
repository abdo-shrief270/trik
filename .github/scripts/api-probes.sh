#!/usr/bin/env bash
# Attack probes against the app running under Octane, the way it runs in production, on a fresh database. Tests run
# without Octane and can't catch per-request container bugs. Run in apps/api, after the api-setup action.
set -euo pipefail
export APP_ENV=staging APP_DEBUG=false CACHE_STORE=redis QUEUE_CONNECTION=redis OCTANE_SERVER=swoole MAIL_MAILER=log
export FEATURE_COMMERCE=all FEATURE_RISK=all FEATURE_CAMPAIGNS=all FEATURE_BILLING=all FEATURE_COMMERCE_WOOCOMMERCE=all \
  FEATURE_COMMERCE_SHEETS=all FEATURE_COMMERCE_CUSTOM=all FEATURE_DEVELOPER_API=all FEATURE_STORE_PAGES=all
export SHOPIFY_EMBEDDED_APPS=probe-embedded:probe-embedded-secret SHOPIFY_EMBEDDED_URL=https://embed.probe.test
export SHOPIFY_CLIENT_ID=probe-client SHOPIFY_CLIENT_SECRET=probe-shopify-secret CENTRIFUGO_TOKEN_HMAC_SECRET=probe-centrifugo-secret-at-least-32-chars
export DB_DATABASE=trik_probe
psql -h "$DB_HOST" -p "$DB_PORT" -U trik -d trik_test -c "create database trik_probe"
dsn="host=$DB_HOST port=$DB_PORT user=trik password=trik"
shard=()
if [ -n "${DB_SHARD_2_DATABASE:-}" ]; then
  export DB_SHARD_2_DATABASE=trik_probe_shard2
  psql -h "$DB_HOST" -p "$DB_PORT" -U trik -d trik_test -c "create database trik_probe_shard2"
  shard=(--shard-db "$dsn dbname=trik_probe_shard2")
fi
php artisan trik:migrate --force
php artisan octane:start --server=swoole --workers=2 --port=8099 > /tmp/octane.log 2>&1 &
for _ in $(seq 1 30); do curl -fsS http://127.0.0.1:8099/healthz > /dev/null && break; sleep 1; done
pip install --quiet requests
python3 -u ../../tests/security/api_probe.py http://127.0.0.1:8099 --db "$dsn dbname=trik_probe" ${shard[@]+"${shard[@]}"} --redis 127.0.0.1:6379 \
  || { tail -50 /tmp/octane.log; grep -h -A20 '\.ERROR' storage/logs/*.log | head -80; exit 1; }
