#!/usr/bin/env bash
# Shared by test-go-services.sh and the load test (tests/load/peak): the images, and a server's settings written by the real Ansible tasks with
# made-up secrets. Sourced from the repo's root, with $work (a folder), $registry (what the images are called) and $EDGE_ADDRESS set.
# shellcheck disable=SC2154

# build_image <variable that may name an image made already> <name> <docker build arguments…>
build_image() {
  local given=${!1:-} name=$2; shift 2
  if [[ -n "$given" ]]; then docker tag "$given" "$name"; else docker build -q -t "$name" "$@" > /dev/null; fi
}
build_images() { # <tag> [another image to pull…]; side by side
  local pids=() pid from=(infra/production/compose.yml caddy:2-alpine "${@:2}")
  [[ -n "${API_IMAGE:-}" ]] || from+=(apps/api/Dockerfile)
  [[ -n "${INTAKE_IMAGE:-}" && -n "${WRITER_IMAGE:-}" && -n "${DISPATCHER_IMAGE:-}" ]] || from+=(services/Dockerfile)
  docker image inspect trik-postgres:19 > /dev/null 2>&1 || from+=(infra/production/postgres/Dockerfile)
  infra/production/test-images.sh "${from[@]}" || return 1
  build_image API_IMAGE "$registry/trik-api:$1" apps/api & pids+=($!)
  build_image INTAKE_IMAGE "$registry/trik-webhook-intake:$1" --build-arg SERVICE=webhook-intake services & pids+=($!)
  build_image WRITER_IMAGE "$registry/trik-message-writer:$1" --build-arg SERVICE=message-writer services & pids+=($!)
  build_image DISPATCHER_IMAGE "$registry/trik-dispatcher:$1" --build-arg SERVICE=dispatcher services & pids+=($!)
  edge_image "$1" infra/edge & pids+=($!)
  (docker image inspect trik-postgres:19 > /dev/null 2>&1 || docker build -q -t trik-postgres:19 infra/production/postgres > /dev/null) & pids+=($!)
  for pid in "${pids[@]}"; do wait "$pid" || { echo "an image can't be built" >&2; return 1; }; done
}
# the release's Caddyfile without the apps' pages (images.yml builds the whole edge)
edge_image() { printf 'FROM caddy:2-alpine\nCOPY Caddyfile cloudflare-ips.caddy /etc/caddy/\n' | docker build -q -t "$registry/trik-edge:$1" -f - "$2" > /dev/null; }

make_secrets() { # <where the server's files go> <certificate names…>
  local app=$1 names; shift
  names=$(printf ',DNS:%s' "$@")
  openssl req -x509 -newkey rsa:2048 -nodes -keyout "$work/key" -out "$work/pem" -days 7 -subj /CN=test -addext "subjectAltName=${names:1}" 2> /dev/null
  cp infra/ansible/vault.example.yml infra/ansible/vault.yml
  app_secret=$(openssl rand -hex 20)
  (umask 077; python3 - "$work" "$registry" "$app_secret" "$app" > "$work/vars.json") << 'PY'
import base64, json, os, secrets, sys
work, registry, app_secret, app = sys.argv[1:]
names = ["postgres_superuser_password", "db_owner_password", "db_api_password", "redis_password", "redis_cache_password", "redis_admin_password",
         "centrifugo_api_key", "centrifugo_token_hmac_secret", "backup_cipher_pass", "tombstone_key"]
json.dump({**{n: secrets.token_hex(16) for n in names}, "app_dir": app, "image_repo": registry, "meta_app_secret": app_secret,
           "origin_cert_pem": open(work + "/pem").read(), "origin_cert_key": open(work + "/key").read(), "origin_hq_cert_pem": "", "origin_hq_cert_key": "",
           "app_key": "base64:" + base64.b64encode(os.urandom(32)).decode()}, sys.stdout)
PY
}
go_secrets() { # the Go services on, with all their passwords
  python3 -c 'import json, secrets; print(json.dumps({"go_services": True, **{f"go_{n}_password": secrets.token_hex(16) for n in ["redpanda_admin", "redpanda_intake", "redpanda_writer", "redpanda_dispatcher", "redpanda_api", "db_ingest", "db_dispatch"]}}))' > "$work/go.json"
}
ansible_app() { # writes the server's files, as `ansible-playbook site.yml --tags app` does on the real one
  local app; app=$(python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["app_dir"])' "$work/vars.json")
  (cd infra/ansible && ANSIBLE_NOCOLOR=1 ansible-playbook -i 'trik,' -c local site.yml --tags app --skip-tags registry \
    -e "deploy_user=$(id -un)" -e "compose_project=$COMPOSE_PROJECT_NAME" -e "@$work/vars.json" -e "@$work/go.json" "$@") > "$work/ansible.log" 2>&1 || return 1
  sed -i "s/^TRUSTED_PROXIES=.*/TRUSTED_PROXIES=$EDGE_ADDRESS/" "$app/infra/production/app.env" # the test's own network
}
