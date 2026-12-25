# shellcheck shell=bash
# Sourced by trik.sh and meta.sh: the load test never runs beside anything real. Not on Trik's server, and not on one where any other
# container is (Trik under another name, another product): it takes every CPU, and its clean-up must have nothing of value near it.
guard() {
  local docker=docker others
  [[ ! -e /srv/trik ]] || { echo "STOPPED: this machine runs a real Trik (/srv/trik). The load test belongs on a rented one" >&2; exit 1; }
  command -v docker > /dev/null || return 0 # nothing can run in it yet
  docker ps > /dev/null 2>&1 || docker="sudo docker"
  others=$($docker ps -a --format '{{.Label "com.docker.compose.project"}}|{{.Names}}') || { echo "STOPPED: can't see what runs in Docker here (sudo -i, then again)" >&2; exit 1; }
  others=$(grep -vE '^(trik-load\|.*|\|trik-loadtest|\|buildx_buildkit_.*|)$' <<< "$others" | sed 's/.*|//' | head -5 | xargs) || true
  [[ -z "$others" ]] || { echo "STOPPED: other containers are on this machine ($others). The load test belongs on an empty, rented one" >&2; exit 1; }
}
