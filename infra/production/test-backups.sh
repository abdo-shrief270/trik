#!/usr/bin/env bash
# Smoke test for the backups (CI: .github/workflows/infra.yml; also safe to run on any machine with Docker).
# Builds the postgres image, starts it alone from a copy of infra/ with throwaway secrets, then: init, check,
# a differential, and a restore drill that must find every committed row, archived WAL included.
#
#   ./test-backups.sh       repo1 only: production as it runs without a bucket
#   ./test-backups.sh s3    repo1 plus an S3 repo2 (Garage behind a self-signed TLS terminator, standing in for R2):
#                           both repositories restore every row, and an unreachable repo2 fails `check` and `drill`
set -euo pipefail
mode="${1:-local}"
case "$mode" in local|s3) ;; *) echo "usage: $0 [s3]"; exit 2 ;; esac
here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d)"
project="trikbackuptest$$"
listener=""
cleanup() {
  [ -z "$listener" ] || kill "$listener" 2>/dev/null || true
  docker compose -p "$project" --project-directory "$work/infra/production" down -v --remove-orphans >/dev/null 2>&1 || true
  rm -rf "$work"
}
trap cleanup EXIT

cp -R "$here/.." "$work/infra"
cd "$work/infra/production"

# BACKUP_ALERT_URL: a listener that records each ping (path and body), like healthchecks.io would.
python3 -I -c '
import http.server, sys
class Ping(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0)).decode()
        with open(sys.argv[1], "a") as f:
            f.write(f"{self.path} {body}\n")
        self.send_response(200)
        self.end_headers()
    def log_message(self, *args):
        pass
server = http.server.HTTPServer(("127.0.0.1", 0), Ping)
with open(sys.argv[2], "w") as f:
    f.write(str(server.server_port))
server.serve_forever()
' "$work/pings" "$work/port" &
listener=$!
for _ in $(seq 1 50); do [ -s "$work/port" ] && break; sleep 0.1; done
touch "$work/pings"

cat > .env <<EOF
COMPOSE_PROJECT_NAME=$project
IMAGE_REPO=unused
IMAGE_TAG=unused
POSTGRES_SUPERUSER_PASSWORD=$(openssl rand -hex 16)
DB_OWNER_PASSWORD=$(openssl rand -hex 16)
DB_API_PASSWORD=$(openssl rand -hex 16)
REDIS_PASSWORD=unused
CENTRIFUGO_API_KEY=unused
CENTRIFUGO_TOKEN_HMAC_SECRET=unused
PG_SHARED_BUFFERS=128MB
PG_EFFECTIVE_CACHE_SIZE=512MB
PG_MEMORY=1g
BACKUP_CIPHER_PASS=$(openssl rand -hex 32)
BACKUP_ALERT_URL=http://127.0.0.1:$(cat "$work/port")/ping
EOF
touch app.env

q() { docker compose exec -T -u postgres postgres psql -X -At -d trik -c "$1"; }
step() { echo "== $*"; }
fail() { echo "FAIL: $*"; exit 1; }
# json <file> <python expression over d>: asserts it, and prints the file when it doesn't hold
json() { python3 -I -c 'import json, sys; d = json.load(open(sys.argv[1])); assert eval(sys.argv[2]), d' "$1" "$2"; }

step "without Docker: which repository a drill sees"
mkdir -p "$work/bin"
# stand-ins: docker records that it was called; pgbackrest prints the settings it was given
printf '#!/bin/sh\necho "$*" >> "%s/docker-calls"\nexit 1\n' "$work" > "$work/bin/docker"
printf '#!/bin/sh\nenv | sed -n "s/^\\(PGBACKREST_[A-Z0-9_]*\\)=.*/\\1/p" | sort\n' > "$work/bin/pgbackrest"
chmod +x "$work/bin/docker" "$work/bin/pgbackrest"
# The repository number reaches a shell inside the drill container: only a configured number, digits only (grep
# reads a newline as a second pattern, so `2<newline>1` once got past a literal match on `1`).
for arg in . '[0-9]' '1\|x; id #' 12 01 -1 ' 1' '1 ' $'1\nx' $'2\n1' $'1\n' $'x\n1'; do
  rc=0; PATH="$work/bin:$PATH" ./backup.sh drill "$arg" >/dev/null 2>&1 || rc=$?
  [ "$rc" = 2 ] && [ ! -e "$work/docker-calls" ] || fail "drill accepted the repository '${arg//$'\n'/\\n}'"
done
mkdir -p status
good='{"drills": [{"repo": 1, "at": "2026-12-01T04:15:00Z", "seconds": 9.0, "ok": true}]}'
echo "$good" > status/drill.json
# A failed drill.json write (python dies) keeps the previous file whole: it once left it empty.
mkdir -p "$work/nopy" && printf '#!/bin/sh\nexit 1\n' > "$work/nopy/python3" && chmod +x "$work/nopy/python3"
rc=0; PATH="$work/nopy:$work/bin:$PATH" ./backup.sh drill 1 >/dev/null 2>&1 || rc=$?
[ "$rc" = 1 ] || fail "a failed drill exited $rc"
[ "$(cat status/drill.json)" = "$good" ] || fail "a failed status write replaced drill.json: '$(cat status/drill.json)'"
[ -z "$(find status -name '.drill.*')" ] || fail "a failed status write left a temporary file"
# The drill container gets blanks for the secrets it doesn't need (a docker that succeeds and records its arguments).
printf '#!/bin/sh\necho "$*" >> "%s/docker-ok"\n' "$work" > "$work/nopy/docker" && rm "$work/nopy/python3"
chmod +x "$work/nopy/docker"
PATH="$work/nopy:$work/bin:$PATH" ./backup.sh drill 1 >/dev/null 2>&1 || fail "a stubbed drill 1 failed"
run="$(grep '^compose run ' "$work/docker-ok")"
for v in POSTGRES_PASSWORD TRIK_OWNER_PASSWORD TRIK_API_PASSWORD PGBACKREST_REPO2_S3_BUCKET PGBACKREST_REPO2_S3_KEY \
  PGBACKREST_REPO2_S3_KEY_SECRET PGBACKREST_REPO2_CIPHER_PASS; do
  grep -q -- "-e $v= " <<< "$run" || fail "the repo1 drill container keeps $v"
done
grep -q -- '-e PGBACKREST_REPO1_CIPHER_PASS= ' <<< "$run" && fail "the repo1 drill blanks its own passphrase"
grep -q '^volume rm -f trik-drill-1-' "$work/docker-ok" || fail "the drill did not remove its volume"
json status/drill.json "[(x['repo'], x['ok']) for x in d['drills']] == [(1, True)]"
rm -rf "$work/nopy" status
: > "$work/pings"
wrapper() {
  env -i PATH="$work/bin:/usr/bin:/bin" PGBACKREST_STANZA=trik PGBACKREST_REPO1_PATH=/var/lib/pgbackrest \
    PGBACKREST_REPO1_CIPHER_PASS=x PGBACKREST_REPO2_S3_BUCKET=b PGBACKREST_REPO2_S3_KEY_SECRET=x \
    PGBACKREST_REPO2_CIPHER_PASS=x PGBACKREST_REPO10_PATH=/x "$@" sh postgres/trik-pgbackrest | tr '\n' ' '
}
[ "$(wrapper TRIK_PGBACKREST_ONLY_REPO=2)" = "PGBACKREST_REPO2_CIPHER_PASS PGBACKREST_REPO2_S3_BUCKET PGBACKREST_REPO2_S3_KEY_SECRET PGBACKREST_STANZA " ] \
  || fail "a repo2 drill sees another repository's settings: $(wrapper TRIK_PGBACKREST_ONLY_REPO=2)"
[ "$(wrapper TRIK_PGBACKREST_ONLY_REPO=1)" = "PGBACKREST_REPO1_CIPHER_PASS PGBACKREST_REPO1_PATH PGBACKREST_STANZA " ] \
  || fail "a repo1 drill sees another repository's settings: $(wrapper TRIK_PGBACKREST_ONLY_REPO=1)"
echo "OK: a drill takes only a configured repository, and sees only that one"

if [ "$mode" = s3 ]; then
  step "an S3 stand-in: Garage behind a self-signed TLS terminator (pgBackRest only speaks HTTPS to S3)"
  mkdir -p test-s3/tls
  openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=s3 -keyout test-s3/tls/key.pem -out test-s3/tls/cert.pem 2>/dev/null
  chmod 644 test-s3/tls/key.pem
  cat > test-s3/garage.toml <<EOF
metadata_dir = "/var/lib/garage/meta"
data_dir = "/var/lib/garage/data"
db_engine = "sqlite"
replication_factor = 1
rpc_bind_addr = "[::]:3901"
rpc_public_addr = "127.0.0.1:3901"
rpc_secret = "$(openssl rand -hex 32)"
[s3_api]
s3_region = "auto"
api_bind_addr = "[::]:3900"
EOF
  cat > test-s3/nginx.conf <<'EOF'
events {}
stream {
  server {
    listen 443 ssl;
    ssl_certificate /tls/cert.pem;
    ssl_certificate_key /tls/key.pem;
    proxy_pass garage:3900;
  }
}
EOF
  # Loaded on top of compose.yml by every `docker compose` call here, backup.sh's included. compose.yml itself is
  # what production runs.
  cat > compose.override.yml <<'EOF'
services:
  garage:
    image: dxflrs/garage:v2.1.0
    volumes: ["./test-s3/garage.toml:/etc/garage.toml:ro"]
    networks: [backend]
  s3:
    image: nginx:1-alpine
    depends_on: [garage]
    volumes: ["./test-s3/nginx.conf:/etc/nginx/nginx.conf:ro", "./test-s3/tls:/tls:ro"]
    networks: [backend]
  postgres:
    environment:
      # the stand-in's certificate is self-signed; production verifies R2's
      PGBACKREST_REPO2_STORAGE_VERIFY_TLS: "n"
EOF
  key_id="GK$(openssl rand -hex 12)" key_secret="$(openssl rand -hex 32)"
  cat >> .env <<EOF
BACKUP_S3_BUCKET=trik-backups
BACKUP_S3_ENDPOINT=s3
BACKUP_S3_REGION=auto
BACKUP_S3_KEY=$key_id
BACKUP_S3_KEY_SECRET=$key_secret
EOF
  docker compose up -d garage s3
  garage() { docker compose exec -T garage /garage "$@" 2>/dev/null; }
  for _ in $(seq 1 30); do garage status >/dev/null && break; sleep 1; done
  garage layout assign -z dc1 -c 1G "$(garage node id -q | cut -d@ -f1)" >/dev/null
  garage layout apply --version 1 >/dev/null
  garage bucket create trik-backups >/dev/null
  garage key import --yes -n trik "$key_id" "$key_secret" >/dev/null
  garage bucket allow --read --write --owner trik-backups --key trik >/dev/null
  echo "OK: bucket trik-backups"
  repos=2
else
  repos=1
fi

step "build and start"
docker compose build -q postgres
docker compose up -d --wait postgres
q "create table users (id serial primary key, created_at timestamptz default now())" >/dev/null
q "insert into users default values" >/dev/null

step "init, check, differential"
./backup.sh init
./backup.sh check
# what Trik HQ → Operations reads (#426)
json status/backups.json "d['ok'] and len(d['repos']) == $repos and all(r['ok'] and r['last_full']['at'] for r in d['repos'])"
[ "$mode" = local ] || json status/backups.json "[r['kind'] for r in d['repos']] == ['local', 'offsite']"
echo "OK: status/backups.json ($repos repositories)"
if [ "$mode" = s3 ]; then
  # The real pgBackRest in the image, as a drill runs it: given one repository's settings, it sees only that one
  # (repo1's default path, /var/lib/pgbackrest, is mounted in the drill container too).
  for r in 1 2; do
    seen="$(docker compose run --rm --no-deps -T -u postgres -e TRIK_PGBACKREST_ONLY_REPO=$r --entrypoint trik-pgbackrest \
      postgres info --output=json | python3 -I -c 'import json, sys; print(*[x["key"] for x in json.load(sys.stdin)[0]["repo"]])')"
    [ "$seen" = "$r" ] || fail "a repo$r drill's pgBackRest sees repositories '$seen'"
  done
  echo "OK: a drill's pgBackRest sees only the repository being drilled"
fi
grep -qx '/ping ok' "$work/pings" || fail "a good check did not ping BACKUP_ALERT_URL"
q "insert into users default values" >/dev/null
./backup.sh diff

step "a commit after the last backup, shipped only as WAL"
q "insert into users default values" >/dev/null
q "select pg_switch_wal()" >/dev/null
wal="$(q "select pg_walfile_name(pg_current_wal_lsn() - 1)")"
for _ in $(seq 1 60); do
  [ "$(q "select coalesce(last_archived_wal, '') >= '$wal' from pg_stat_archiver")" = t ] && break
  sleep 2
done
expected="$(q "select count(*) from users")"

# drill.json as backup.sh wrote it before each repository had its own entry: still read, and converted
echo '{"at": 1700000000, "repo": 1, "seconds": 9, "ok": true}' > status/drill.json
if [ "$mode" = s3 ]; then
  step "drill 2 (repo2 alone: its backup and its WAL)"
  out="$(./backup.sh drill 2)"
  echo "$out"
  grep -qx "users: *$expected" <<< "$out" || fail "the repo2 restore does not have all $expected rows"
  json status/drill.json "[(x['repo'], x['ok']) for x in d['drills']] == [(1, True), (2, True)] and d['drills'][0]['at'] == '2023-11-14T22:13:20Z'"
  echo "OK: repo2 has all $expected rows; the old drill.json entry for repo1 was kept"
fi

step "drill (every repository)"
out="$(./backup.sh drill)"
echo "$out"
got="$(echo "$out" | grep -cx "users: *$expected" || true)"
[ "$got" = "$repos" ] || fail "$got of $repos restores have all $expected rows"
echo "OK: each restore has all $expected rows"
json status/drill.json "len(d['drills']) == $repos and all(x['ok'] is True and x['at'] > '2026' and x['seconds'] > 0 for x in d['drills'])"
echo "OK: status/drill.json"

if [ "$mode" = s3 ]; then
  step "repo2 unreachable"
  docker compose stop s3
  : > "$work/pings"
  if ./backup.sh check; then fail "check passed with repo2 down"; fi
  json status/backups.json "not d['ok'] and [(r['repo'], r['ok']) for r in d['repos']] == [(1, True), (2, False)]"
  json status/backups.json "any(p.startswith('repo2: unreachable') for p in d['problems'])"
  grep -q '^/ping/fail .*repo2: unreachable' "$work/pings" || fail "check did not ping /fail naming repo2"
  echo "OK: check names repo2 and fails"

  : > "$work/pings"
  if ./backup.sh drill 2; then fail "drill 2 passed with repo2 down"; fi
  json status/drill.json "[(x['repo'], x['ok']) for x in d['drills']] == [(1, True), (2, False)]"
  grep -q '^/ping/fail restore drill failed: repo2' "$work/pings" || fail "the failed drill did not ping /fail"
  echo "OK: the failed repo2 drill is recorded and alerted; repo1's stays"
fi
echo "PASS ($mode)"
