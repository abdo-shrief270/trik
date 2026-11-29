# 2026-11-29: first load runs, on the development box

**Not production numbers.** The box: 1 vCPU, PHP's built-in server (`artisan serve`, 8 workers), Postgres 19 and Redis 8 on the same box. Two queue workers on `default` and one on `lab`, as in production. Production runs Octane (FrankenPHP) on a 4 vCPU KVM 4; measure it there with the Lab, not here.

The load-run driver itself worked as designed in both runs. These runs also found a real bug: **deleting a workspace that has conversations failed** (the inbox badge trigger). It's fixed in the same PR, with a test.

| Run | Asked | Achieved | Accepted | Intake p99 | Queue | Result |
|---|---|---|---|---|---|---|
| Messages (25% text, 75% statuses) | 50/s × 20 s | 50/s for 6 s | 287 of 300 (13 timed out) | ~10 s | backlog ≤ 1; all 300 stored and processed | **Stopped itself:** 4.3% rejected in 10 s (limit 1%) |
| Messages (25% text, 75% statuses) | 5/s × 20 s | 5/s | 100 of 100 | ~1.1 s (per-second p99 0.8–1.5 s) | backlog ≤ 1, kept up | Done |

**What it says:**
- The guard rail works. Nothing was lost even when the intake was overloaded: every delivery was stored once and processed.
- The bottleneck on this box is the HTTP server on one CPU, not the queue. The backlog never grew.

**Next:** run the same load runs on production after this release (start at 50/s, step up to find the knee), and write the numbers in a new file here with the commit and settings.
