#!/usr/bin/env bash
# The load test, machine B: plays Meta. Start it first and leave it open; it prints what to type on machine A.
# docs/runbooks/load-test.md. Needs a fresh Ubuntu 24.04 (it installs Docker) and nothing else.
set -euo pipefail
cd "$(dirname "$0")/../../.."
# shellcheck source=tests/load/peak/guard.sh
source tests/load/peak/guard.sh
guard
port=${META_PORT:-8443}
command -v docker > /dev/null || { sudo apt-get update -q && sudo apt-get install -yq docker.io > /dev/null; }
docker=docker; docker info > /dev/null 2>&1 || docker="sudo docker"
echo "Building…"
infra/production/test-images.sh services/Dockerfile
$docker build -q --build-arg SERVICE=loadtest -t trik-loadtest services > /dev/null
$docker rm -f trik-loadtest > /dev/null 2>&1 || true
token=${LOAD_TOKEN:-$(openssl rand -hex 16)}
trap '$docker rm -f trik-loadtest > /dev/null 2>&1' EXIT
# many connections at once, and no detour through Docker's own network
$docker run -d --name trik-loadtest --network host --ulimit nofile=1000000:1000000 -e LOAD_TOKEN="$token" -e LISTEN=":$port" trik-loadtest > /dev/null
address=$(ip -4 route get 1.1.1.1 | sed -n 's/.* src \([0-9.]*\).*/\1/p')
cat << TEXT

Ready. Now on machine A (Trik), in the folder trik:

  tests/load/peak/trik.sh $address $token first

If both machines are in one private network, use this machine's private address instead of $address.
Leave this window open. Ctrl+C ends it.
TEXT
$docker logs -f trik-loadtest
