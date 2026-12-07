"""Failover drill client (drill.sh runs it next to HAProxy): writes through :5000, reads each row back through :5001.

  lost commits  rows whose insert was acknowledged but that are missing afterwards (must be 0)
  stale reads   rows acknowledged, then not found by the read that followed (must be 0)
  write outage  the longest time without a successful write (the failover's cost)

Usage: python3 drill.py <seconds> <host>
"""
import sys
import time

import psycopg2

SECONDS = float(sys.argv[1]) if len(sys.argv) > 1 else 60
HOST = sys.argv[2] if len(sys.argv) > 2 else "haproxy"


def connect(port):
    while True:
        try:
            c = psycopg2.connect(host=HOST, port=port, user="trik", password="trik", dbname="postgres", connect_timeout=2)
            c.autocommit = True
            return c
        except Exception:
            time.sleep(0.2)


w = connect(5000)
w.cursor().execute("drop table if exists ha_drill; create table ha_drill (id bigint primary key, at timestamptz default now())")
r = connect(5001)

acked, uncertain = set(), set()
stale, replica_reads, primary_reads, write_errors, read_errors = 0, 0, 0, 0, 0
last_ok = time.monotonic()
outage = 0.0
start = time.monotonic()
i = 0
failing = False  # a round never ends in the middle of an outage: its length is always measured
while time.monotonic() - start < SECONDS or failing:
    i += 1
    try:
        w.cursor().execute("insert into ha_drill (id) values (%s)", (i,))
        acked.add(i)
        failing = False
        now = time.monotonic()
        outage = max(outage, now - last_ok)
        last_ok = now
    except Exception:
        write_errors += 1
        failing = True
        uncertain.add(i)  # the commit may or may not have happened
        try:
            w.close()
        except Exception:
            pass
        w = connect(5000)
        continue

    for _ in range(3):  # a read connection closed by HAProxy (pool change) is retried on a fresh one
        try:
            cur = r.cursor()
            cur.execute("select exists (select 1 from ha_drill where id = %s), pg_is_in_recovery()", (i,))
            found, on_replica = cur.fetchone()
            if not found:
                stale += 1
            if on_replica:
                replica_reads += 1
            else:
                primary_reads += 1
            break
        except Exception:
            read_errors += 1
            try:
                r.close()
            except Exception:
                pass
            r = connect(5001)

w = connect(5000)
cur = w.cursor()
cur.execute("select id from ha_drill")
present = {row[0] for row in cur.fetchall()}
lost = len(acked - present)
cur.execute("drop table ha_drill")

print(f"writes acknowledged {len(acked)}, uncertain {len(uncertain)} (of which committed {len(uncertain & present)})")
print(f"reads: {replica_reads} on the replica, {primary_reads} on the primary; read reconnects {read_errors}")
print(f"LOST COMMITS {lost}")
print(f"STALE READS {stale}")
print(f"longest write outage {outage:.1f} s; write errors {write_errors}")
sys.exit(1 if lost or stale else 0)
