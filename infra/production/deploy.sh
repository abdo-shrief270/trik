#!/usr/bin/env bash
# Ships one release: ./deploy.sh <image-tag>   (run by .github/workflows/deploy.yml through the CI key's forced
# command, or by hand; to roll back: ./deploy.sh "$(cat .previous_tag)").
#
# pull → migrate (owner role) → switch → wait for the API's health → check readiness. If anything after the
# switch fails, the last release that passed these checks (.live_tag) comes back. Migrations are forward-only,
# so every migration must keep the previous release working (expand first, contract in a later release).
#
# The Go services (ADR 0017; off unless Ansible set GO_SERVICES=true) ship with the same tag, after the rest is up. A release
# without them (v1.9.2 and before) is refused while a workspace has the fast campaign sender (it doesn't know a message the
# dispatcher has begun), and Meta's deliveries go back to Laravel first, once everything accepted is stored: with both receiving,
# it would order messages wrongly (it stores whole seconds). If that can't be done, nothing changes; when Redpanda or
# message-writer can't be repaired, `GO_LOST=1 ./deploy.sh <tag>` doesn't wait for them.
#
# Every outcome is appended to status/release.json (the last 30 deploys, with the migrations each ran), which the
# API reads for Trik HQ → Operations (#426).
set -euo pipefail
cd "$(dirname "$0")"

tag="${1:?usage: deploy.sh <image-tag>}"
[[ "$tag" =~ ^[A-Za-z0-9._-]{1,128}$ ]] || { echo "invalid tag: $tag" >&2; exit 2; }

live="$(cat .live_tag 2>/dev/null || true)"
set_tag() { sed -i "s/^IMAGE_TAG=.*/IMAGE_TAG=$1/" .env; }
env_value() { sed -n "s/^$1=//p" .env | tail -1; }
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

# ---- the Go services: `go` is their compose profile now, empty when they are off or the release has none
go="" go_before="$(env_value COMPOSE_PROFILES)"
set_go() { go="$1"; sed -i "s/^COMPOSE_PROFILES=.*/COMPOSE_PROFILES=$1/" .env; }
go_healthy() { docker compose --profile go ps --format '{{.Service}} {{.Health}}' | sed -n 's/^\(redpanda\|webhook-intake\|message-writer\|dispatcher\) healthy$/\1/p' | sort; }
# The rest of the stack starts on its own, so nothing of the Go services can keep the API or the edge from coming up.
up() {
  COMPOSE_PROFILES='' docker compose up -d --remove-orphans || return 1
  [[ -z "$go" ]] || docker compose --profile go up -d || log "the Go services did not all start"
}

fail() {
  log "FAILED: $1"
  if [[ -n "$live" ]]; then
    log "going back to ${live}"
    set_tag "$live"
    [[ "$go" == "$go_before" ]] || set_go "$go_before"
    if up; then
      record rolled_back
    else
      log "${live} did not start either: look at 'docker compose ps -a' (docs/runbooks/edge-proxy.md when the edge is down)"
      record not_rolled_back
    fi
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

# Docker Hub (Redis, Centrifugo, Redpanda) answers 5xx for a moment now and then: three tries before a release is given up
pull() {
  local pause
  for pause in 5 15 0; do
    if docker compose "$@" pull --quiet --ignore-buildable; then return 0; fi
    ((pause == 0)) || { log "an image could not be pulled, again in ${pause} s"; sleep "$pause"; }
  done
  return 1
}

if ! COMPOSE_PROFILES='' pull; then
  set_tag "${live:-$tag}"
  log "pull failed; nothing changed"
  record pull_failed
  exit 1
fi

if [[ "$(env_value GO_SERVICES)" == true ]]; then
  healthy_before="$(go_healthy)"
  # a release has the Go services when its API has the command that wakes the drain for them
  without=0
  docker run --rm --network none --entrypoint test "$(env_value IMAGE_REPO)/trik-api:${tag}" -e /app/modules/WhatsApp/src/Infrastructure/Console/WakeCommand.php || without=$?
  if ((without > 1)); then # Docker's own failure, not an answer
    set_tag "${live:-$tag}"
    log "can't look whether ${tag} has the Go services; nothing changed"
    record pull_failed
    exit 1
  elif ((without == 0)); then
    if ! pull --profile go; then
      set_tag "${live:-$tag}"
      log "the Go services' images could not be pulled; nothing changed"
      record pull_failed
      exit 1
    fi
    set_go go
    [[ -n "$go_before" ]] || log "this release has the Go services again: they start; Laravel takes Meta's deliveries until ./go-services.sh receive go"
  elif [[ -n "$go_before" ]] && ! ./go-services.sh send laravel; then
    set_tag "${live:-$tag}"
    log "${tag} has no Go services and can't take over campaigns the dispatcher sends; nothing changed"
    record rolled_back
    exit 1
  fi
fi

docker compose up -d postgres redis-queue redis-cache || fail "PostgreSQL or Redis did not start"
if ! docker compose run --rm -T migrate 2>&1 | tee "$migrations_log"; then
  set_tag "${live:-$tag}"
  [[ "$go" == "$go_before" ]] || sed -i "s/^COMPOSE_PROFILES=.*/COMPOSE_PROFILES=${go_before}/" .env
  log "migration failed; the running release was not touched"
  record migration_failed
  exit 1
fi

if [[ -n "$go_before" && -z "$go" ]]; then
  log "${tag} has no Go services: Meta's deliveries go back to Laravel first"
  if ! ./go-services.sh receive laravel; then
    if [[ -z "${GO_LOST:-}" ]]; then
      set_tag "${live:-$tag}"
      log "nothing was switched. Repair what is named above, or go on without waiting: GO_LOST=1 ./deploy.sh ${tag}"
      record rolled_back
      exit 1
    fi
    ./go-services.sh receive laravel --lost || fail "Meta's deliveries could not go back to Laravel"
  fi
  sleep 1 # what the old release stores gets a whole second as its time: not the one of the last message stored before it
  docker compose --profile go stop dispatcher webhook-intake wake || fail "the Go services could not be stopped"
  # message-writer stays when something may still wait for it
  [[ -n "${GO_LOST:-}" ]] || docker compose --profile go stop message-writer redpanda || fail "message-writer or Redpanda could not be stopped"
  set_go ""
fi

up || fail "the containers did not start"

log "waiting for the API to be healthy"
api="$(docker compose ps -q api)" || fail "the API has no container"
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

# The Go services that worked before must work now. One that didn't (nobody made its database user yet) holds nothing up.
if [[ -n "$go" && -n "$healthy_before" ]]; then
  log "waiting for the Go services"
  for _ in $(seq $((${GO_WAIT:-90} / 2))); do
    missing="$(comm -23 <(printf '%s\n' "$healthy_before") <(go_healthy) | tr '\n' ' ')"
    [[ -n "${missing// /}" ]] || break
    sleep 2
  done
  [[ -z "${missing// /}" ]] || fail "these don't work any more: ${missing}"
fi

if [[ -n "$live" && "$live" != "$tag" ]]; then echo "$live" > .previous_tag; fi
echo "$tag" > .live_tag
record live
log "live: ${tag}"
