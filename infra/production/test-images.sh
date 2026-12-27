#!/usr/bin/env bash
# Pulls images before a test needs them, side by side: Docker Hub sometimes answers 5xx for a minute, and one refused pull in the middle of a
# test used to fail all of it. Each image gets five tries, 10, 20, 30 and 40 seconds apart. One that is here already isn't asked for.
#
#   test-images.sh <image or file>…   a file: every image that a Dockerfile's FROM, COPY --from and ARG …_IMAGE, or a compose file's `image:`, names
set -euo pipefail
docker=docker; docker info > /dev/null 2>&1 || docker="sudo docker"

named() { # the images in this file; not its own stages, nor one with a variable in its name
  grep -oE '^ *(FROM|image:) +(&[a-z-]+ +)?[^ *]+|--from=[^ ]+|^ARG [A-Z_]+_IMAGE=[^ ]+' "$1" | sed -E 's/^ *(FROM|image:) +(&[a-z-]+ +)?//; s/^(--from|ARG [A-Z_]+)=//' | grep -E '^[^$]+[:/][^$]+$' || true
}
pull() {
  local try
  for try in 1 2 3 4 5; do
    if $docker image inspect "$1" > /dev/null 2>&1 || $docker pull -q "$1" > /dev/null; then return 0; fi
    [[ "$try" == 5 ]] || { echo "$1: try $try failed, again in $((try * ${PULL_PAUSE:-10})) s" >&2; sleep $((try * ${PULL_PAUSE:-10})); }
  done
  echo "$1 can't be pulled" >&2
  return 1
}

pids=()
for image in $(for what in "$@"; do if [[ -f "$what" ]]; then named "$what"; else echo "$what"; fi; done | grep -v '^trik-' | sort -u); do
  pull "$image" & pids+=($!)
done
failed=0
for pid in "${pids[@]}"; do wait "$pid" || failed=1; done
exit "$failed"
