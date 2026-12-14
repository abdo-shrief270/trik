# Failed-jobs search in time slices (PR #519, issue #504): measured on 1.5 M rows

Date 2026-12-14. Branch `perf/failed-jobs-search`, measured at 01f3214 (before) and with the row-bounded slices of this
change (after). Local throw-away database `trik_test_8` on the dev Postgres, never production.

## Machine and data

- 4 vCPU, 15 GB RAM (about 11 GB page cache), shared with other agents (load 1 to 2.5), PostgreSQL 19 in Docker,
  `shared_buffers` 128 MB, `default_toast_compression=lz4`, `work_mem` 4 MB. I did not drop the OS cache (live host):
  "cold" below means the first touch of rows nobody had read yet (shared_buffers cold, OS cache mostly cold for the
  8 GB of TOAST), "warm" means a repeat.
- **1,500,005 rows over 30 days**, table 8.1 GB (heap 0.3 GB, TOAST 7.8 GB), indexes 236 MB. About 5.3 KB per row on
  disk (payload 2.4 KB, exception 13 KB, both TOASTed and compressed; `\u0000` in the payload like production).
  Production is about 4.4 KB per row, so a row here is a little heavier.
- Pattern: 500,000 baseline rows over 30 days (about 700 per hour: 80 % `AdvanceRun`, 10 % `SendQueuedNotifications`,
  5 % lab, 5 % other), plus a **flood of 1,000,000 `AdvanceRun` rows from 2026-12-13 22:00 to 2026-12-14 01:00**
  (about 5,500 a minute), plus 5 rows of a rare class `ReconcileInvoiceLedger` (queue `billing`) on days 1, 6, 9, 13
  and 20 (the first inside the flood, at 23:30).
- Generated with `generate_series` + `INSERT ... SELECT` (about 1 minute per 250,000 rows), `VACUUM ANALYZE` after.
  Rows are physically in time order, the flood contiguous; production interleaves, so a slice there is a bit more
  scattered (not better).

## What one slice costs

`EXPLAIN (ANALYZE, BUFFERS)` of the slice query (failed_at range, `strpos(payload, ...)`, regex confirm, order by
failed_at desc, id desc, limit 26). Plan every time: `Index Scan Backward using failed_jobs_failed_at_index` (the
2026_12_14 index is used; a parallel scan or a seq scan appears only for windows of hours inside the flood, which the
slice bound now prevents). The cost is the **payload of every row in the range**: filtering by class means reading it
from TOAST (about 4 buffers per row: heap, toast index, toast chunk), whatever the time span.

| slice | rows read | buffers | time |
|---|---|---|---|
| 6 h of baseline, warm | 4,167 | 13.9 k hit + 2.9 k read | 99 ms (903 ms cold) |
| 15 min of the flood, warm | 83,462 | 278 k hit + 58 k read | 2.0 s to 2.6 s (18 s the first time) |
| 15 min of the flood, `queue = ` filter only | 83,462 | 11 | 0.2 to 1.2 ms (plan uses the queue index) |
| 6 h from 22:00 (flood), seq scan | 500,002 per worker | 3.3 M hit + 0.7 M read | 10.4 s |

So about **25 µs per row warm and 200 to 350 µs per row cold** (this box's disk), and a flood puts 80,000 rows in 15
minutes. The time-based slice of #519 (6 h, halving down to 15 min) cannot be small enough: **even its smallest slice
inside the flood is over the 1 s slice timeout**.

## Before (01f3214): rare-class search with "Keep searching", warm

`?job=ReconcileInvoiceLedger`, per_page 25, each request through `FailedJobs::list()` with the 2 s budget:

| request | wall | result |
|---|---|---|
| 1 | 2.0 s | partial, nothing searched (every slice timed out) |
| 2 | 1.0 s | partial, back to 01:47 (baseline part), slice hint 90 min |
| 3 | 2.0 s | partial, back to 01:02 (the flood's edge) |
| 4 | 2.0 s | partial, no progress, slice hint 15 min |
| 5 | 1.0 s | **503 `failed-jobs-filter-timeout`**, and it repeats: the search can never get through the flood |

Starting inside the flood (cursor 23:59), requests 1 and 2 made no progress at all (2 s each), then 15 to 30
minutes per request, and a 503 as soon as a slice of 15 minutes meets a cold or busy moment.

## After: slices bounded by rows

A search with `?job=` now reads the failed_at index first (index-only, `ORDER BY failed_at DESC OFFSET cap-1 LIMIT 1`,
**1.4 ms for 10,000 entries**) and raises the slice's lower bound to that row's time, so a slice reads at most about
`slice_rows` (default 10,000, config `trik.platform.failed_jobs_search.slice_rows`) payloads: about 0.3 s warm, whatever
the flood. The cap is halved after a timeout (down to 250), scaled after a full slice to what takes about 300 ms (at
most doubled or halved, up to 40,000) and travels in the cursor like the time size. The 503 now needs the smallest time
slice **and** the smallest row cap to time out. A queue-only search does not use it (its rows are found without
reading payloads). More than the cap in one second is handled (that second's rows, no empty slice).

| scenario (warm unless said) | before | after |
|---|---|---|
| no filter, first page | 33 ms | 30 ms (unchanged) |
| common class (`AdvanceRun`), page 1 / 2 | **1,060 ms** / 45 ms | 40 ms / 14 ms |
| common-ish class (`SendQueuedNotifications`, 3.5 % of rows), pages 1 to 4 | 1,113 / 40 / **1,030 / 1,030** ms | 48 / 17 / 19 / 20 ms |
| `?queue=notifications` | 44 / 10 / 7 ms | 42 / 9 / 7 ms (unchanged) |
| `?queue=billing&job=` rare, whole window in one request | 52 ms | 1,441 ms (66 small slices, max 63 ms) |
| rare class, from now, requests 1 to 5 | 2.0 / 1.0 / 2.0 / 2.0 s then **503** | 2.0 s each, never a 503, 7 to 19 slices per request, max slice 0.3 to 0.8 s |
| rare class, starting in the flood (23:59), requests 1 to 4: progress | 0 / 0 / 15 min / 30 min | 13 / 14 / 14 / 15 min of the flood per request |
| rare class, the whole 14 days, warm for the flood part, cold for the rest | stuck at the flood's end, 503 | **118 requests, 3 min 56 s**, found 4 of 4 (requests 43, 101, 106, 116), the last returns `next = null` |

(The first lines of "before" for the common classes lose 1 s to a first slice that times out; the row bound removes it.)
No slice exceeded the 1 s statement timeout in the "after" runs except the cold ones that the cap then halves; the one
case that got worse is the `queue + job` search of a rare queue (1.4 s instead of 52 ms in a single request: the
row-bound probes cost a request more slices over the 12 quiet days; it is still one page and well inside the budget).
`searched_back_to` progressed on every request (strictly decreasing, 10 to 15 minutes of flood or 1.5 to 14 h of
baseline per 2 s request), and the cursor with `slice` and `rows` hints was accepted back each time.

## Honest limits and recommendation

- A rare class over 14 days of **1.5 M rows with 8 GB of TOAST still takes 118 requests of 2 s**, because filtering by
  class means reading every payload: 12 k to 35 k rows/s warm, 2 k to 4 k rows/s cold on this disk. The row bound makes
  every request useful and removes the 503, it cannot make the scan itself fast. At production size (4.8 M rows, 20
  GB) expect about three times more; production's NVMe is probably faster cold than this box.
- **Follow-up worth doing (not in this PR, it needs a decision on the migration):** an expression index on the class,
  `create index concurrently failed_jobs_class_failed_at_index on failed_jobs ((substring(payload from
  '"displayName":"((?:[^"\\]|\\.)*)"')), failed_at)`. Measured here: build 58 s on 1.5 M rows (warm), **40 MB**, and the
  exact-class search of the whole window **0.12 ms** (6 buffers) instead of 118 requests. It serves an exact class
  name only; the "part of the class" search of the UI would need a trigram index (`pg_trgm`) on the same expression,
  or a "pick a class" dropdown fed by `select distinct` on that index.
- Cold numbers are first-touch on a busy shared disk, so treat them as an upper bound.

## Commands

```bash
DB_PORT=15432 REDIS_PORT=16379 DB_DATABASE=trik_test_8 php artisan trik:migrate      # in apps/api
psql ... -v lo=1 -v hi=250000 -v t0='2026-11-14 03:10:00' -v span=1296000 -v flood=0 -f load.sql   # generate_series insert
# time one request: new FailedJobs()->list($job, $queue, 25, $cursor) in a script, with DB::listen for the slice times
# plan:  explain (analyze, buffers) select ... where failed_at >= :lo and failed_at < :hi and strpos(payload, ...) > 0 ...
TRIK_TEST_SLOT=8 trik-pest apps/api/modules/Platform/tests/Feature/FailedJobsSearchTest.php
```
The dataset was dropped afterwards (the feature tests' `migrate:fresh` on slot 8 emptied `trik_test_8`, 15 MB left).
