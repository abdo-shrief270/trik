#!/usr/bin/env bash
# Ships one release: ./deploy.sh <image-tag>   (run by .github/workflows/deploy.yml through the CI key's forced
# command, or by hand; to roll back: ./deploy.sh "$(cat .previous_tag)").
#
# pull → migrate (owner role) → switch → wait for the API's health → check readiness. If anything after the
# switch fails, the last release that passed these checks (.live_tag) comes back. Migrations are forward-only,
# so every migration must keep the previous release working (expand first, contract in a later release).
#
# Every outcome is appended to status/release.json (the last 30 deploys, with the migrations each ran), which the
# API reads for Trik HQ → Operations (#426).
set -euo pipefail
cd "$(dirname "$0")"

tag="${1:?usage: deploy.sh <image-tag>}"
[[ "$tag" =~ ^[A-Za-z0-9._-]{1,128}$ ]] || { echo "invalid tag: $tag" >&2; exit 2; }

live="$(cat .live_tag 2>/dev/null || true)"
set_tag() { sed -i "s/^IMAGE_TAG=.*/IMAGE_TAG=$1/" .env; }
log() { printf '[deploy %s] %s\n' "$(date -u +%H:%M:%S)" "$*"; }
started=$(date +%s)
migrations_log="$(mktemp)"
trap 'rm -f "$migrations_log"' EXIT

# record <outcome>: live | rolled_back | not_rolled_back | pull_failed | migration_failed. Never fails the deploy.
record() {
  mkdir -p status && chmod 755 status
  python3 - "$tag" "${live:-}" "$1" "$started" "$migrations_log" "$(cat .live_tag 2>/dev/null || true)" "$(cat .previous_tag 2>/dev/null || true)" <<'PY' || log "could not write status/release.json"
import json, os, re, sys, tempfile, time
tag, from_tag, outcome, started, mig_log, live, previous = sys.argv[1:]
path = "status/release.json"
try:
    history = json.load(open(path)).get("history", [])
except (OSError, ValueError):
    history = []
migrations = re.findall(r"^\s*(\d{4}_\d{2}_\d{2}_\d{6}_\w+)\s.*DONE", open(mig_log).read(), re.M)
history = ([{"tag": tag, "from": from_tag or None, "outcome": outcome, "at": int(time.time()),
             "seconds": int(time.time()) - int(started), "migrations": migrations}] + history)[:30]
fd, tmp = tempfile.mkstemp(dir="status", prefix=".release.")
with os.fdopen(fd, "w") as f:
    json.dump({"live": live or None, "previous": previous or None, "updated_at": int(time.time()), "history": history}, f)
os.chmod(tmp, 0o644)
os.replace(tmp, path)
PY
}

fail() {
  log "FAILED: $1"
  if [[ -n "$live" ]]; then
    log "going back to ${live}"
    set_tag "$live"
    docker compose up -d --remove-orphans
    record rolled_back
  else
    log "no earlier good release to go back to; the stack is left as it is for debugging"
    record not_rolled_back
  fi
  exit 1
}

log "deploying ${tag} (live: ${live:-none})"

# Redis roles (#361): this compose.yml replaced the single `redis` with redis-queue (on the same volume) and
# redis-cache. Two Redis servers must never run on one volume: while the old container exists, the cutover in
# docs/runbooks/deploy.md hasn't been done, and nothing ships.
if [[ -n "$(docker ps -aq --filter label=com.docker.compose.project=trik --filter label=com.docker.compose.service=redis)" ]]; then
  log "the single redis container still exists: do the Redis roles cutover first (docs/runbooks/deploy.md); nothing changed"
  exit 1
fi
for role in queue cache; do
  [[ -s "redis/${role}-users.conf" ]] || { log "redis/${role}-users.conf is missing: run Ansible (--tags app) first; nothing changed"; exit 1; }
done

set_tag "$tag"

if ! docker compose pull --quiet --ignore-buildable; then
  set_tag "${live:-$tag}"
  log "pull failed; nothing changed"
  record pull_failed
  exit 1
fi

docker compose up -d postgres redis-queue redis-cache
if ! docker compose run --rm -T migrate 2>&1 | tee "$migrations_log"; then
  set_tag "${live:-$tag}"
  log "migration failed; the running release was not touched"
  record migration_failed
  exit 1
fi

docker compose up -d --remove-orphans

log "waiting for the API to be healthy"
api="$(docker compose ps -q api)"
status=starting
for _ in $(seq 1 45); do
  status="$(docker inspect -f '{{.State.Health.Status}}' "$api" 2>/dev/null || echo starting)"
  [[ "$status" == healthy ]] && break
  sleep 2
done
[[ "$status" == healthy ]] || fail "the API did not become healthy (last status: ${status})"

# Readiness: database reachable, running as the restricted role (RLS), cache read-back.
docker compose exec -T api php -r '
  $ctx = stream_context_create(["http" => ["ignore_errors" => true, "timeout" => 5]]);
  @file_get_contents("http://127.0.0.1:8080/readyz", false, $ctx);
  exit(str_contains((string) ($http_response_header[0] ?? ""), " 200") ? 0 : 1);' \
  || fail "readiness check failed (see /readyz)"

if [[ -n "$live" && "$live" != "$tag" ]]; then echo "$live" > .previous_tag; fi
echo "$tag" > .live_tag
record live
log "live: ${tag}"
