# Failed-jobs watch (PR #500): indexes, queries and the deploy migrate step

Date: 2026-12-13/14. Measured on branch `feat/failed-jobs-alert` at **c04dba5** (the branch moved to b6fed7f while the
tests ran; the later change that matters, the `?job=` rewrite, is measured separately below). Local only, in a throw-away
database (`trik_perf`, dropped afterwards), never production.

## Machine and honesty about it

- 1 vCPU (AMD EPYC 9354P, shared), 3.9 GB RAM, 4 GB free disk, PostgreSQL 19.0 in Docker (`trik-postgres-1`,
  `shared_buffers` 128 MB, `max_wal_size` 1 GB, `default_toast_compression=lz4`).
- **The box was never quiet: load average 10 to 26 on one core** (other agents and containers). Every wall time below is
  inflated by roughly 5 to 20 times against an idle core (`php artisan platform:watch` used 0.4 s of CPU and took 7 to 18 s of
  wall). Read the numbers as upper bounds; the ratios before/after and the plans are reliable, the absolute P95s are not.
- **The data is smaller than production.** 5,000,000 rows at the real ~4.4 KB per row (about 22 GB) cannot fit in 4 GB of
  disk. What was built instead, 1,160,000 rows over 14 days, 1.8 GB table (1.28 GB heap + 0.55 GB TOAST) + 0.29 GB indexes:
  - the **last 24 h are realistic** (120,000 rows: payload 2.6 KB and exception 12.7 KB of text, TOASTed with lz4, about 4.4 KB
    per row on disk, the same as the 4.8 M rows / 20 GB of production);
  - the other **13 days are 1,000,000 light rows** (~630 B each, inline, no TOAST), so the index builds and count queries see
    the production row count's order of magnitude (about a quarter of it) but not its heap size;
  - mix: 90 % `AdvanceRun`, 5 % `SendQueuedNotifications`, 3 % lab queue, 2 % other; payloads hold `\u0000` (serialized
    private properties) so `::jsonb` fails exactly like production's; workspace ids and uuids random.
  - Extrapolations to 4.8 M rows are marked as estimates.

## Data and commands

```bash
createdb trik_perf   # DB_DATABASE=trik_perf in the worktree's apps/api/.env (not committed), then:
php artisan migrate --database=owner --force            # branch migrations, then both new indexes dropped to time them
# generator: /tmp/perf/gen.py (templates -> table tpl), load.sql = insert .. select .. from generate_series joined to tpl
psql -v lo=1 -v hi=200000 -v t0=... -v t1=... -v sfx=L -f load.sql      # 5 chunks of light rows
psql -v lo=1000001 -v hi=1105600 ... -v sfx= -f load.sql                  # last 24 h, realistic (+ 1h and 5 min tails)
# concurrent inserts: pgbench -n -f ins.sql -R 50 -c 1 -T 1500 -l   (ins.sql: one realistic row, 5 % mail, failed_at = now())
# index SQL (identical to the migrations, run through psql to read pg_stat_get_backend_wal):
create index concurrently if not exists failed_jobs_failed_at_index on failed_jobs (failed_at) include (queue);
create index concurrently if not exists failed_jobs_mail_failed_at_index on failed_jobs (failed_at)
  where strpos(payload, '"commandName":"Illuminate\\Notifications\\SendQueuedNotifications"') > 0;
# app-level timings: a PHP script that boots the app and times the same closures N times (P50/P95 printed)
```

## 1. The two concurrent index migrations

| | build time | WAL (this backend) | index size |
|---|---|---|---|
| `failed_jobs_failed_at_index` (failed_at, include queue) | **71 s** (cold cache, load 20) | 32.6 MB | 35 MB (43 MB after more inserts) |
| `failed_jobs_mail_failed_at_index` (partial) | **59 s** cold, **22 s** warm | 1.2 MB | 1.2 MB (5 % of rows match) |

`php artisan migrate` ran both migrations; running them again is a no-op (94 ms). The existing
`failed_jobs_connection_queue_failed_at_index` is 104 MB, the pkey 50 MB, `uuid` 89 MB, so the two new indexes add about
15 % to the table's indexes.

**Inserts kept flowing.** A pgbench client sent realistic inserts (target 50/s, one client) during both builds. Service time
per insert (latency minus pgbench's schedule lag; the lag is the box, not the index):

| window | inserts/s achieved | service P50 | P95 | max |
|---|---|---|---|---|
| before the build (box busy) | 24 to 54 | 13 to 35 ms | 52 to 94 ms | 0.6 s |
| during the failed_at build (71 s) | 8 to 18 | 45 to 100 ms | 115 to 430 ms | **1.3 s** |
| during the mail build (22 s) | 36 to 40 | 22 ms | 64 ms | 0.2 s |
| after | 50 to 210 (catching up) | 4 to 11 ms | 12 to 38 ms | 0.28 s |

No insert stalled for more than 1.4 s (a blocking build would stall them for the whole 71 s). The inserts did slow down
while the build competed for the one core.

## 2. The watch's queries

Plans (after the indexes, 30,000 rows in the last 5 minutes), `EXPLAIN (ANALYZE, BUFFERS)` in `docs/perf` data dir
`explain_after.txt`: rate 5 min = `Index Only Scan using failed_jobs_failed_at_index`, 35 ms; sample 1,000 = `Index Scan
Backward`, 0.1 to 0.7 s (it detoasts and regexes 1,000 payloads, 100 to 700 microseconds each, bounded by the limit whatever the
flood); total stats (pg_class) 3 ms; newest error 0.56 ms.

App-level timings (`bench.php`, 15 runs, wall ms, box at load 10 to 25):

| query | before the new indexes (3 runs) | after (15 runs) P50 / P95 |
|---|---|---|
| rate 5 min, by queue | 1.1 / 47 | 20 / 186 |
| sample 1,000 | 52 / 73 (window then held 321 rows) | 395 / 2,015 (30,000 rows in window) |
| newest error (24 h window) | **12,464 / 13,520** (69 s cold) | **3.6 / 42** |
| `measure()` total | 61 / 139 | 400 / 622 |

"Before" cannot be compared one to one: the 5-minute window held 321 rows and the table was in a different cache state. The
real finding is `latest_error`: without the new index it sorted every exception of the last 24 h (detoasting 120,000 rows).

**Flood, wall ms P50 / P95 while inserting** (pgbench `-R`; the box could not keep the requested rates):

| flood | rate achieved | rate 5 min | sample 1,000 | `measure()` | health 24 h capped |
|---|---|---|---|---|---|
| 4/s requested | 3.8/s | 32 / 456 | 2,457 / 6,620 | 1,417 / 2,748 | 315 / 3,373 |
| 200/s requested, realistic rows | 37/s | 84 / 2,051 | 2,583 / 26,425 | 2,627 / 4,669 | 253 / 4,027 |
| 200/s requested, light rows | 85/s | 51 / 442 | 6,342 / 18,320 | 1,693 / 5,934 | 367 / 2,911 |

These are CPU-starvation numbers (the same queries run alone in 117 ms for the sample, 60 ms for the rate): with 4 pgbench
clients and 10 to 25 other processes on one core, anything is 5 to 50 times slower. They show the queries stay bounded
(none scans the table), not their production latency. I could not reach 200 inserts/s on this box, so **a real 200/s flood
is not proven here**; it needs an idle box (or the Hostinger VPS, off-peak) to settle.

**`php artisan platform:watch` end to end** (6 runs): wall 6.7 to 18.5 s, **CPU 0.4 s** (user+sys); it reports rate and total
from a table holding 1.16 M rows. At 0.4 s CPU a minute it is under 1 % of a core. Under idle conditions it should finish
in about 0.5 s.

## 3. Health, status page, HQ list

| endpoint part | query | 1.16 M rows, P50 / P95 ms |
|---|---|---|
| `/v1/admin/health` queues[].failed | new, 24 h capped at 100,001 | 24 / 65 (before the index: 86 / 418 warm, 26 s first run cold) |
| same | old `group by queue` over the table | 457 / 1,172 (772 before the index); **grows with the table**: about 2 to 5 s at 4.8 M |
| `/v1/status` email signal | new, partial index | 0.9 / 31 (EXPLAIN: 1.2 ms, `Index Only Scan` on the mail index, 0 heap fetches) |
| same | old `payload::jsonb` | **errors**: `SQLSTATE[22P05] unsupported Unicode escape sequence` on the first row with `\u0000` (a 500) |
| HQ list, no filter, 50 rows | new | 18 / 60 (before the index 2,446 / 3,316) |
| HQ list, `?queue=lab` | new | 70 / 2,182 |
| HQ list, `?job=` (the version at c04dba5, regex over the table) | new | **> 170 s** (one run, `Parallel Seq Scan` + sort, cancelled); old: errors on `\u0000` |

### `?job=` misses the target, and the rewrite at b6fed7f only half fixes it

At c04dba5 the filter is a regex on every payload: a full table scan whatever the match rate (> 170 s here, minutes on 4.8 M).
b6fed7f adds a 14-day window, `strpos()` first and a 5 s timeout (503). Measured with that exact SQL on this data (60 s
`statement_timeout`):

- `?job=AdvanceRun` (90 % of rows): **16 ms**;
- `?job=SendQueuedNotifications` (5 % of rows) and an unknown class: **cancelled at 60 s each**, plan `Parallel Seq Scan` + `Sort`
  (the planner does not know the match rate, so it does not walk `failed_jobs_failed_at_index` backwards and stop at 51).

So a rare or mistyped class returns the 503 after 5 s (target for HQ pages: 2 s) instead of an answer. Suggested fix (not applied):
page through the window in time slices newest first (for example 6 h per query, each `failed_at` range answered from the index,
stop at 51 matches or when a 2 s budget is used), so a rare class returns what it found and a missing one "nothing in the last N
hours" quickly; or default the filter to the last 24 h with an explicit wider `?since=`.

## 4. `queue:prune-failed --hours=336`

- Before the index: 3.8 s wall (905 rows older than 14 days, found with the old `(connection, queue, failed_at)` index, PostgreSQL 19's
  skip scan) and `EXPLAIN` of a 300 h delete (115,758 rows): 11.3 s.
- After the index: the planner **still uses the old index** (117,219 rows, 6.9 s, 6.5 s wall for the real command). The new index
  does not change the prune, which was already index-driven. The cost is the delete itself (index maintenance on 5 indexes, now
  6, and WAL), about 55 microseconds a row here, so 340,000 rows a day (4.8 M / 14) is roughly 20 s on this box.

## 5. Postgres load

- WAL for the two builds: 33 MB (failed_at) and 1 MB (mail). The cluster-wide counter was useless (other databases wrote 12 MB/s).
- Sizes at 1.16 M rows: heap 1.28 GB, table with TOAST 1.83 GB, indexes 0.29 GB (new: 43 MB + 1.4 MB).
- The same indexes at 4.8 M rows: failed_at about 150 MB (and about 140 MB of WAL), the partial index a few MB.

## Targets

| target | result |
|---|---|
| API P95 < 200 ms on core endpoints | health (65 ms), status email signal (31 ms), list 50 rows (60 ms): met on a loaded box. `?queue=` P95 2.2 s was one contended outlier of 15. |
| HQ pages < 2 s | **missed**: `?job=` with a rare or unknown class (503 after 5 s; > 60 s without the timeout). Fix above. |
| the watch: no growth of the load it watches | one pass is bounded: 3 indexed reads, sample capped at 1,000 rows, 0.4 s CPU. 200/s flood not reproduced (see above). |

## The production deploy's migrate step (4.8 M rows, about 20 GB)

Estimates from the measurements above (index build speed was about 25 MB/s of table read on a contended core, two passes,
the mail index also decompresses every payload) and not run on the VPS:

- **failed_jobs not cleared:** the two `create index concurrently` read the whole 20 GB table, and the mail index also reads
  every payload's TOAST. Expect **10 to 30 minutes in total** (failed_at index 5 to 15 min, mail index 5 to 15 min), longer if
  the VPS disk is slow or autovacuum or a long transaction is running (a concurrent build waits for older transactions). It is
  safe for traffic (inserts continued during the builds, nothing blocks) but the deploy job holds that long, and an
  interrupted build leaves an INVALID index that the migration drops and rebuilds next time. Disk needed: about 150 MB for the
  index plus the same in WAL, plus the build's sort files.
- **cleared first:** seconds (each migration took 94 ms against an existing index; on an empty table a build is milliseconds).
  Clear it with `TRUNCATE failed_jobs` (instant, gives the 20 GB back). `php artisan queue:flush` does a `DELETE`: the heap stays
  20 GB of dead tuples until a vacuum shrinks it, and an index build still reads every page. Prefer `TRUNCATE`, after
  deciding that nothing in it is worth `queue:retry` (it holds the AdvanceRun flood; HQ can export what is needed first).
- Cheaper than either: build the two indexes once by hand on the server before releasing (the same two statements, outside the
  deploy, from `psql` as the owner role); the deploy's migrations are then no-ops (`if not exists`).

## Fix recommendations

1. `?job=`: slice the window by time (above), or restrict to 24 h by default. Own PR, with the rare-class case in the test.
2. Keep the migrations before the code in a release (they are): without the failed_at index `latest_error` took 12 to 69 s.
3. Re-run the 200/s flood and `platform:watch` timing on an idle machine before announcing numbers to Abdo.
