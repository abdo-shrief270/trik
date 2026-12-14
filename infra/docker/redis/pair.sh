#!/bin/sh
# Production's Redis pair on this machine, with the production settings and users (#361):
#   sh infra/docker/redis/pair.sh up     start redis-queue and redis-cache, wait until healthy
#   sh infra/docker/redis/pair.sh down   stop them and delete their data
#   sh infra/docker/redis/pair.sh q|c|qa|ca <redis-cli args>   the queue / cache instance as the app (q, c) or admin (qa, ca)
#
# Takes the services from infra/production/compose.yml as they are (compose.yml here only publishes ports) and the
# users from the Ansible template, rendered with test passwords. Settings (environment):
#   REDIS_PAIR_PROJECT (trik-redis-pair), REDIS_QUEUE_PORT (6391), REDIS_CACHE_PORT (6392),
#   REDIS_PASSWORD, REDIS_CACHE_PASSWORD, REDIS_ADMIN_PASSWORD (test values by default; never real ones).
set -eu
ROOT=$(cd "$(dirname "$0")/../../.." && pwd)
PROJECT=${REDIS_PAIR_PROJECT:-trik-redis-pair}
WORK=${TMPDIR:-/tmp}/$PROJECT
export REDIS_QUEUE_PORT="${REDIS_QUEUE_PORT:-6391}" REDIS_CACHE_PORT="${REDIS_CACHE_PORT:-6392}"
QUEUE_PASSWORD=${REDIS_PASSWORD:-test-queue-secret}
CACHE_PASSWORD=${REDIS_CACHE_PASSWORD:-test-cache-secret}
ADMIN_PASSWORD=${REDIS_ADMIN_PASSWORD:-test-admin-secret}

C="docker compose -p $PROJECT --project-directory $WORK --env-file $WORK/.env -f $ROOT/infra/production/compose.yml -f $ROOT/infra/docker/redis/compose.yml"

sha256() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }
render() { # $1: role, $2: the app's password
  flushdb=-flushdb; [ "$1" = cache ] && flushdb=+flushdb   # as in infra/ansible/tasks/app.yml
  sed -e "s/{{ redis_role }}/$1/g" \
      -e "s/{{ app_flushdb_rule }}/$flushdb/g" \
      -e "s/{{ app_password_sha256 }}/$(sha256 "$2")/g" \
      -e "s/{{ admin_password_sha256 }}/$(sha256 "$ADMIN_PASSWORD")/g" \
      "$ROOT/infra/ansible/templates/redis-users.conf.j2" > "$WORK/redis/$1-users.conf"
  grep -q '{{' "$WORK/redis/$1-users.conf" && { echo "redis-users.conf.j2 uses a variable pair.sh doesn't fill" >&2; exit 1; }
  chmod 644 "$WORK/redis/$1-users.conf"  # read by uid 999 in the container (test passwords only)
}

case "${1:-}" in
  up)
    mkdir -p "$WORK/redis"
    render queue "$QUEUE_PASSWORD"
    render cache "$CACHE_PASSWORD"
    # what production's compose.yml requires; only the Redis services start
    printf '%s\n' IMAGE_REPO=x IMAGE_TAG=x POSTGRES_SUPERUSER_PASSWORD=x DB_OWNER_PASSWORD=x DB_API_PASSWORD=x \
      CENTRIFUGO_API_KEY=x CENTRIFUGO_TOKEN_HMAC_SECRET=x BACKUP_CIPHER_PASS=x > "$WORK/.env"
    : > "$WORK/app.env"
    $C up -d --wait --wait-timeout 120 redis-queue redis-cache
    ;;
  down)
    [ -d "$WORK" ] && $C down -v --remove-orphans
    rm -rf "$WORK"
    ;;
  compose) shift; $C "$@" ;;
  # plain docker exec: twice as fast as compose exec, and the drill makes many calls
  q)  shift; docker exec -i -e REDISCLI_AUTH="$QUEUE_PASSWORD" "$PROJECT-redis-queue-1" redis-cli --no-auth-warning "$@" ;;
  c)  shift; docker exec -i -e REDISCLI_AUTH="$CACHE_PASSWORD" "$PROJECT-redis-cache-1" redis-cli --no-auth-warning "$@" ;;
  qa) shift; docker exec -i -e REDISCLI_AUTH="$ADMIN_PASSWORD" "$PROJECT-redis-queue-1" redis-cli --user admin --no-auth-warning "$@" ;;
  ca) shift; docker exec -i -e REDISCLI_AUTH="$ADMIN_PASSWORD" "$PROJECT-redis-cache-1" redis-cli --user admin --no-auth-warning "$@" ;;
  *) echo "usage: pair.sh up|down|compose <args>|q|c|qa|ca <redis-cli args>" >&2; exit 2 ;;
esac
