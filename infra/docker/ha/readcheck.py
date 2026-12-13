"""Read check for HAProxy (port 8009): 200 only when this node may serve reads without any chance of a stale result.

Runs next to Patroni on every node. On the primary it also commits a heartbeat (`trik_ha_heartbeat`, database
`postgres`) every second; with synchronous_commit = remote_apply each heartbeat returns only once the synchronous
replica has applied it.

A replica is readable when all of these hold:
  1. Patroni says it is the synchronous standby (every commit waits for it to apply it);
  2. it is in recovery and its WAL receiver is streaming;
  3. it has applied a heartbeat committed within TRIK_READ_FRESH_SECONDS (default 4).

(3) is what makes a cut-off replica leave the read pool in time: once it stops applying, the heartbeat ages, and after
4 s the check fails (HAProxy checks every 0.5 s and closes its open connections). The primary keeps waiting for it,
holding every commit, for wal_sender_timeout (6 s) before it is dropped from the synchronous set: so no commit can
return while it is still serving reads.

The primary answers 503: HAProxy sends reads to the primary only when no replica is readable (its own backend).

On the primary, the sync guard (sync_guard) keeps a replica whose replay is stuck from holding every commit forever.
"""
import http.server
import os
import threading
import time
import urllib.request

import psycopg2

FRESH = float(os.environ.get("TRIK_READ_FRESH_SECONDS", "4"))
DSN = dict(host="/var/run/postgresql", user="postgres", dbname="postgres", connect_timeout=1)


def connect():
    c = psycopg2.connect(**DSN)
    c.autocommit = True
    return c


def heartbeat():
    """On the primary: commit the time every second (blocks while the synchronous replica doesn't apply: by design)."""
    conn = None
    while True:
        try:
            if conn is None or conn.closed:
                conn = connect()
            with conn.cursor() as cur:
                cur.execute("select pg_is_in_recovery()")
                if not cur.fetchone()[0]:
                    cur.execute("create table if not exists trik_ha_heartbeat (id int primary key, at timestamptz not null)")
                    cur.execute("insert into trik_ha_heartbeat values (1, now()) on conflict (id) do update set at = excluded.at")
        except Exception:
            conn = None
        time.sleep(1)


PATRONI = "http://127.0.0.1:8008"
STUCK = float(os.environ.get("TRIK_SYNC_STUCK_SECONDS", "10"))
CAUGHT_UP_BYTES = int(os.environ.get("TRIK_SYNC_CAUGHT_UP_BYTES", str(1024 * 1024)))


def patroni(method, path, body=None):
    """Patroni's REST API on this node (with restapi.authentication in production: PATRONI_RESTAPI_USERNAME/PASSWORD)."""
    import base64
    import json

    req = urllib.request.Request(PATRONI + path, method=method, data=json.dumps(body).encode() if body is not None else None,
                                 headers={"Content-Type": "application/json"})
    user, password = os.environ.get("PATRONI_RESTAPI_USERNAME"), os.environ.get("PATRONI_RESTAPI_PASSWORD")
    if user and password:
        req.add_header("Authorization", "Basic " + base64.b64encode(f"{user}:{password}".encode()).decode())
    with urllib.request.urlopen(req, timeout=2) as r:
        return json.loads(r.read() or b"null")


def sync_guard():
    """On the primary: a synchronous replica whose replay is stuck (connected, so Patroni keeps it) would hold every
    commit forever (remote_apply). After TRIK_SYNC_STUCK_SECONDS without replay progress while behind, switch
    Patroni's synchronous mode off; switch it back on once a replica replays again and has caught up. Synchronous mode
    belongs to this guard: any primary turns it back on when it is off and a replica is caught up (Trik never runs
    without it). The stuck replica has been out of the read pool since its heartbeat aged past TRIK_READ_FRESH_SECONDS
    (which must stay well below TRIK_SYNC_STUCK_SECONDS, clock skew between the servers included)."""
    conn, last_lsn, since, stuck_at = None, None, time.monotonic(), None
    while True:
        time.sleep(1)
        try:
            if conn is None or conn.closed:
                conn = connect()
            with conn.cursor() as cur:
                cur.execute("select pg_is_in_recovery()")
                if cur.fetchone()[0]:
                    last_lsn, since = None, time.monotonic()
                    continue
                cur.execute("""
                    select r.replay_lsn::text, pg_wal_lsn_diff(pg_current_wal_lsn(), r.replay_lsn)::bigint
                    from pg_stat_replication r where r.state = 'streaming' order by r.sync_state = 'sync' desc limit 1
                """)
                row = cur.fetchone()
            sync_on = bool(patroni("GET", "/config").get("synchronous_mode"))
            if row is None:
                last_lsn, since = None, time.monotonic()
                continue
            replay, behind = row
            if sync_on and behind > 0 and replay == last_lsn and time.monotonic() - since >= STUCK:
                patroni("PATCH", "/config", {"synchronous_mode": False})
                stuck_at = replay
                print(f"sync guard: replica replay stuck at {replay} for {STUCK:.0f} s: synchronous mode suspended", flush=True)
            # any primary restores it (also one promoted meanwhile): replaying again, past where it got stuck, caught up
            elif not sync_on and replay != stuck_at and behind <= CAUGHT_UP_BYTES:
                patroni("PATCH", "/config", {"synchronous_mode": True})
                stuck_at = None
                print("sync guard: replica caught up: synchronous mode restored", flush=True)
            if replay != last_lsn or behind == 0:
                last_lsn, since = replay, time.monotonic()
        except Exception:
            conn = None


_conn = None


def fresh_replica() -> bool:
    global _conn
    for _ in range(2):
        try:
            if _conn is None or _conn.closed:
                _conn = connect()
            with _conn.cursor() as cur:
                cur.execute("""
                    select pg_is_in_recovery()
                       and exists (select 1 from pg_stat_wal_receiver where status = 'streaming')
                       and to_regclass('trik_ha_heartbeat') is not null
                """)
                if not cur.fetchone()[0]:
                    return False
                cur.execute("select at > now() - make_interval(secs => %s) from trik_ha_heartbeat where id = 1", (FRESH,))
                row = cur.fetchone()
                return bool(row and row[0])
        except Exception:
            _conn = None
    return False


def synchronous() -> bool:
    try:
        with urllib.request.urlopen("http://127.0.0.1:8008/sync", timeout=1) as r:
            return r.status == 200
    except Exception:
        return False


class Handler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):  # noqa: N802 (http.server's name)
        ok = synchronous() and fresh_replica()
        body = b"readable\n" if ok else b"not readable\n"
        self.send_response(200 if ok else 503)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    do_OPTIONS = do_GET

    def log_message(self, *args):  # quiet: HAProxy checks twice a second
        pass


class Server(http.server.HTTPServer):
    def handle_error(self, request, client_address):
        pass  # HAProxy closes the connection as soon as it has the status line


if __name__ == "__main__":
    threading.Thread(target=heartbeat, daemon=True).start()
    threading.Thread(target=sync_guard, daemon=True).start()
    # one thread for checks: serialised, and the database connection is reused
    Server(("0.0.0.0", 8009), Handler).serve_forever()
