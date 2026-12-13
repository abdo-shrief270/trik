#!/usr/bin/env bash
# Trik database backups (pgBackRest in the postgres container). docs/runbooks/backups.md.
#
#   ./backup.sh init        create the stanza in each repository, and a first full backup where there is none
#   ./backup.sh full|diff   back up to every configured repository (cron: full on Sunday, diff on other days)
#   ./backup.sh check       alert when WAL archiving lags, or a repository is unreachable or stale (cron: every 5 min)
#   ./backup.sh drill [N]   restore repository N (default: each one in turn) into a throwaway container, check it
#   ./backup.sh info        what each repository holds
#
# `check` and `drill` also write status/backups.json and status/drill.json (counts, times, sizes; no secrets), which
# the API reads for Trik HQ → Operations (#426). drill.json keeps each repository's latest drill.
#
# Alerts: BACKUP_ALERT_URL in .env (a dead man's switch such as healthchecks.io) gets a ping after each good check
# and `/fail` on a bad check or a failed drill, so you hear about it both when backups fail and when the checks stop
# running.
set -euo pipefail
cd "$(dirname "$0")"

MAX_ARCHIVE_LAG=300        # seconds the oldest unarchived WAL segment may wait
MAX_BACKUP_AGE=$((26 * 3600))

log() { echo "[backup $(date -u +%H:%M:%S)] $*"; }   # cron sends all output to syslog: journalctl -t trik-backup
env_value() { sed -n "s/^$1=//p" .env | tail -1; }
pg() { docker compose exec -T -u postgres postgres "$@"; }
pgb() { pg trik-pgbackrest "$@"; }
sql() { pg psql -X -At -d trik -c "$1"; }

repos() {
  echo 1
  [ -n "$(env_value BACKUP_S3_BUCKET)" ] && echo 2
  return 0
}

# Writes stdin to status/<name>.json atomically, readable by the API container (mounted read-only there). Empty
# input (whatever produced it failed) leaves the previous file in place and returns 1.
status_file() {
  mkdir -p status && chmod 755 status
  local tmp; tmp="$(mktemp "status/.$1.XXXXXX")"
  if cat > "$tmp" && [ -s "$tmp" ] && chmod 644 "$tmp" && mv -f "$tmp" "status/$1.json"; then
    return 0
  fi
  rm -f "$tmp"
  return 1
}

# status/backups.json from what `check` found: WAL archiving, and each repository's state, last full and differential
# backup. Prints it; the problems it lists name their repository. Arguments: lag, failing, then <repo>=<info JSON>.
check_status() {
  local lag=$1 failing=$2; shift 2
  PROBLEMS="$(printf '%s\n' "${problems[@]}")" MAX_BACKUP_AGE="$MAX_BACKUP_AGE" python3 - "$lag" "$failing" "$@" <<'PY'
import json, os, re, sys, time
lag, failing, *infos = sys.argv[1:]
now, max_age = int(time.time()), int(os.environ["MAX_BACKUP_AGE"])
problems = [p for p in os.environ["PROBLEMS"].split("\n") if p]
def last(backups, kinds):
    xs = [b for b in backups if b.get("type") in kinds]
    if not xs:
        return None
    b, ts, info = xs[-1], xs[-1].get("timestamp", {}), xs[-1].get("info", {})
    return {"at": ts.get("stop"), "seconds": (ts.get("stop") or 0) - (ts.get("start") or 0),
            "size_bytes": info.get("size"), "stored_bytes": info.get("repository", {}).get("delta")}
repos = []
for item in infos:
    r, raw = item.split("=", 1)
    name, mine = f"repo{r}", []
    try:
        stanza = json.loads(raw)[0]
    except (ValueError, IndexError, TypeError):
        stanza = None
    if not isinstance(stanza, dict):
        mine.append(f"{name}: pgBackRest could not read it")
        stanza = {}
    status = next((x.get("status", {}) for x in stanza.get("repo", []) if str(x.get("key")) == r), stanza.get("status", {}))
    code, message = status.get("code", 0), str(status.get("message", ""))
    backups = stanza.get("backup", [])
    if stanza and code not in (0, 2):
        # Only the error class ([HostConnectError], [FileMissingError]…): the message can name the bucket's endpoint.
        kind = re.match(r"\[(\w+)\]", message)
        mine.append(f"{name}: unreachable or unreadable ({kind.group(1) if kind else message[:60]})")
    elif stanza and not backups:
        mine.append(f"{name}: no backup yet")
    elif backups and now - (backups[-1].get("timestamp", {}).get("stop") or 0) > max_age:
        mine.append(f"{name}: the last backup is older than {max_age // 3600} hours")
    problems += mine
    repos.append({"repo": int(r), "kind": "local" if r == "1" else "offsite", "ok": not mine, "backups": len(backups),
                  "last_full": last(backups, {"full"}), "last_diff": last(backups, {"diff", "incr"})})
print(json.dumps({"checked_at": now, "ok": not problems, "problems": problems,
                  "wal_archive_lag_seconds": int(lag), "wal_archive_failing": failing != "f", "repos": repos}))
PY
}

# The URL reaches curl on stdin, as a config file, never as an argument: the check's token in it would show in `ps`.
ping_alert() {
  local url; url="$(env_value BACKUP_ALERT_URL)"
  [ -n "$url" ] || return 0
  url="$url$1"
  url="${url//\\/\\\\}"
  printf 'url = "%s"\n' "${url//\"/\\\"}" | curl -K - -fsS -m 10 --retry 3 -o /dev/null --data-raw "${2:-}" \
    || log "could not reach the alert URL"
}

# Restores repository $1 into a throwaway container and opens it; prints the counts. Never the live server: its own
# volume, no listening socket and no archiving (it must never push WAL into the repositories). It is still on the
# backend network (a repo2 drill needs the bucket). Only repository $1 is visible to it, so the restore and every WAL
# segment it replays come from that repository.
drill_repo() {
  local repo=$1 rc=0
  # Secrets the drill doesn't need, blanked: the roles' passwords (only a first start's init scripts read them) and
  # the other repository's keys (trik-pgbackrest drops those too; a blank bucket turns repo2 off altogether).
  local blank=(-e POSTGRES_PASSWORD= -e TRIK_OWNER_PASSWORD= -e TRIK_API_PASSWORD=)
  if [ "$repo" = 1 ]; then
    blank+=(-e PGBACKREST_REPO2_S3_BUCKET= -e PGBACKREST_REPO2_S3_KEY= -e PGBACKREST_REPO2_S3_KEY_SECRET=
            -e PGBACKREST_REPO2_CIPHER_PASS=)
  else
    blank+=(-e PGBACKREST_REPO1_CIPHER_PASS=)
  fi
  vol="trik-drill-$repo-$(date +%s)"
  docker volume create "$vol" >/dev/null || return 1
  log "restoring repo$repo into a throwaway container"
  docker compose run --rm --no-deps -T -u postgres -v "$vol:/var/lib/postgresql" -e TRIK_PGBACKREST_ONLY_REPO="$repo" \
    "${blank[@]}" --entrypoint sh postgres -ec '
      trik-pgbackrest restore --repo='"$repo"' --type=default --archive-mode=off --log-level-console=warn
      # Recovery refuses to start with fewer max_connections than the live server.
      postgres -D "$PGDATA" -c archive_mode=off -c listen_addresses= -c shared_buffers=256MB -c max_connections=300 \
        >/tmp/pg.log 2>&1 &
      pid=$!
      for i in $(seq 1 1800); do
        [ "$(psql -X -At -d trik -c "select pg_is_in_recovery()" 2>/dev/null)" = f ] && break
        kill -0 "$pid" 2>/dev/null || break
        sleep 1
      done
      psql -X -At -d trik -c "select pg_is_in_recovery()" | grep -qx f || { tail -20 /tmp/pg.log; exit 1; }
      echo "tables: $(psql -X -At -d trik -c "select count(*) from pg_tables where schemaname not in ('"'pg_catalog'"', '"'information_schema'"')")"
      echo "users:  $(psql -X -At -d trik -c "select count(*) from users" 2>/dev/null || echo "n/a")"
      echo "newest user: $(psql -X -At -d trik -c "select max(created_at) from users" 2>/dev/null || echo "n/a")"
      pg_ctl -D "$PGDATA" -m fast stop >/dev/null
    ' || rc=$?
  docker volume rm -f "$vol" >/dev/null 2>&1 || true
  vol=""
  return "$rc"
}

# status/drill.json: {"drills": [{"repo": 1, "at": "<ISO 8601 UTC>", "seconds": 12.3, "ok": true}, …]}, the latest
# drill of each configured repository. Arguments: <repo>:<start epoch>:<end epoch>:<1 ok|0 failed> for the drills
# just run; the other repositories keep their previous entry. Reads the flat shape older versions wrote too.
write_drills() {
  local out
  out="$(python3 - "$(repos | tr '\n' ' ')" "$@" <<'PY'
import json, sys, time
iso = lambda t: time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(t))
configured, entries = {int(r) for r in sys.argv[1].split()}, {}
try:
    old = json.load(open("status/drill.json"))
except (OSError, ValueError):
    old = None
if isinstance(old, dict) and isinstance(old.get("drills"), list):
    entries = {d["repo"]: d for d in old["drills"] if isinstance(d, dict) and isinstance(d.get("repo"), int)}
elif isinstance(old, dict) and "at" in old:   # {"at": <epoch>, "repo": N, "seconds": <int>, "ok": <bool>}
    r = old.get("repo") if isinstance(old.get("repo"), int) else 1
    entries[r] = {"repo": r, "at": iso(old["at"]) if isinstance(old["at"], int) else old["at"],
                  "seconds": old.get("seconds"), "ok": old.get("ok") is True}
for item in sys.argv[2:]:
    r, start, end, ok = item.split(":")
    entries[int(r)] = {"repo": int(r), "at": iso(float(end)), "seconds": round(float(end) - float(start), 1),
                       "ok": ok == "1"}
print(json.dumps({"drills": [entries[r] for r in sorted(entries) if r in configured]}))
PY
)" || return 1
  printf '%s\n' "$out" | status_file drill
}

backup() {
  local type=$1 failed=0
  for r in $(repos); do
    log "$type backup to repo$r"
    if pgb backup --repo="$r" --type="$type" --log-level-console=info; then
      log "repo$r: $type backup done"
    else
      log "repo$r: $type backup FAILED"; failed=1
    fi
  done
  [ "$failed" = 0 ] || { ping_alert /fail "backup $type failed"; exit 1; }
}

case "${1:-}" in
  init)
    # Idempotent: stanza-create skips a repository that already has the stanza, and a repository gets a full
    # backup only when it has none (e.g. the first run, or repo2 added later).
    pgb stanza-create --log-level-console=info
    pgb check --log-level-console=info
    for r in $(repos); do
      if [ "$(pgb info --repo="$r" --output=json | python3 -c 'import json,sys; print(len(json.load(sys.stdin)[0]["backup"]))')" = 0 ]; then
        log "repo$r has no backup yet: full backup"
        pgb backup --repo="$r" --type=full --log-level-console=info
      fi
    done
    log "ready"
    ;;

  full|diff) backup "$1" ;;

  check)
    problems=()
    lag="$(sql "select coalesce(extract(epoch from now() - min(modification))::int, 0) from pg_ls_archive_statusdir() where name like '%.ready'")" \
      || { log "PROBLEM: PostgreSQL is not answering"; ping_alert /fail "PostgreSQL is not answering"; exit 1; }
    [ "$lag" -le "$MAX_ARCHIVE_LAG" ] || problems+=("WAL archiving is ${lag}s behind")
    failing="$(sql "select coalesce(last_failed_time > coalesce(last_archived_time, 'epoch'), false) from pg_stat_archiver")"
    [ "$failing" = f ] || problems+=("the last WAL archive attempt failed")
    # Each repository on its own: one that can't be reached is a problem named after it, not the end of the check.
    infos=()
    for r in $(repos); do infos+=("$r=$(pgb info --repo="$r" --output=json 2>/dev/null | tr -d '\n' || true)"); done
    if status="$(check_status "$lag" "$failing" "${infos[@]}")"; then
      echo "$status" | status_file backups || log "could not write status/backups.json"
      mapfile -t problems < <(echo "$status" | python3 -c 'import json,sys; print("\n".join(json.load(sys.stdin)["problems"]))' | sed '/^$/d')
    else
      problems+=("could not read the repositories' state")
    fi
    if [ ${#problems[@]} -gt 0 ]; then
      log "PROBLEM: ${problems[*]}"; ping_alert /fail "${problems[*]}"; exit 1
    fi
    ping_alert "" "ok"
    ;;

  drill)
    if [ -n "${2:-}" ]; then
      # The number reaches a shell inside the drill container: digits only (grep would read a newline as a second
      # pattern), and a configured repository.
      if ! [[ $2 =~ ^[0-9]{1,3}$ ]] || ! grep -qxF -- "$2" <<< "$(repos)"; then
        log "repo$2 is not configured"; exit 2
      fi
      targets=("$2")
    else
      mapfile -t targets < <(repos)
    fi
    results=() current="" vol=""
    # On any exit (an interrupted drill counts as failed): drop the throwaway volume and record each repository's
    # drill in status/drill.json.
    finish_drill() {
      [ -z "$vol" ] || docker volume rm -f "$vol" >/dev/null 2>&1 || true
      [ -z "$current" ] || results+=("$current:$(date +%s.%N):0")
      write_drills "${results[@]}" || log "could not write status/drill.json"
    }
    trap finish_drill EXIT
    failed=()
    for r in "${targets[@]}"; do
      start=$(date +%s.%N) current="$r:$start"
      if drill_repo "$r"; then
        log "drill OK: repo$r restored and opened in $(( $(date +%s) - ${start%.*} ))s"
        results+=("$current:$(date +%s.%N):1")
      else
        log "drill FAILED: repo$r"
        results+=("$current:$(date +%s.%N):0"); failed+=("repo$r")
      fi
      current=""
    done
    if [ ${#failed[@]} -gt 0 ]; then
      ping_alert /fail "restore drill failed: ${failed[*]}"; exit 1
    fi
    ;;

  info) pgb info ;;

  *) sed -n '2,15p' "$0"; exit 2 ;;
esac
