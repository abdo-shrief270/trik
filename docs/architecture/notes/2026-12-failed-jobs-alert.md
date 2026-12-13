# Alert when failed jobs keep growing (2026-12)

Status: implemented on `feat/failed-jobs-alert` (Platform module). Owner decisions still open are listed at the end.

## Context

- In early December, jobs dispatched without their workspace failed by the million. `failed_jobs` reached about
  4.8 M rows before anyone noticed. #478 fixes the cause; nothing told staff it was happening.
- Trik HQ *shows* failed jobs (Health, Overview), and `/v1/status` reads recent failures for its email component.
  Before this change, nothing *alerted* except backup failures (`BACKUP_ALERT_URL`) and deletion notices.
- The HQ health page itself counted `failed_jobs` per queue over the whole table. With millions of rows, that
  `count(*) … group by` ran for minutes in production.

## Facts the design rests on

- `failed_jobs` lives on the **catalog**: the queue failer writes through the `pgsql` connection, whichever shard the
  job ran on. `failed_at` is `timestamp(0) without time zone`, written in UTC. The framework's only index is
  `(connection, queue, failed_at)`, which doesn't serve a `failed_at` range.
- Queue payloads are Laravel's JSON. A serialized command with a private or protected property contains `\u0000`.
  Postgres refuses that in `::jsonb`, and also in `::json` operators (`unsupported Unicode escape sequence`). One such
  row fails the whole query: `payload::jsonb` is not safe on this table. `payload IS JSON OBJECT` is true for those rows,
  so it isn't a guard either.
- The scheduler runs in its own container (`php artisan schedule:work` is PID 1, user `www-data`, the owner
  environment), apart from the queue workers. An alert that goes through the queue can't report that the queue is
  broken.
- Production mail is Resend over SMTP. Laravel's SMTP transport had no timeout set.

## Decisions

1. **A scheduled watch, not a queued job.** `platform:watch` runs every minute, `onOneServer()`,
   `withoutOverlapping(5)`, `runInBackground()`. Its HTTP and SMTP calls never hold up the other scheduled tasks. Its
   output is appended to `/proc/1/fd/1`, the container's stdout (checked: writable by the same non-root user from a
   background shell). Where that isn't writable (a developer machine), the output goes to `/dev/null`, so the task
   still runs.
2. **Two signals, one table.** `platform_alerts` (catalog, no workspace, no RLS) has one row per key: `state`, `since`,
   `notified_at`, `last_reading` (jsonb), `checked_at`.
   - `failed_jobs.rate`: failures in the last 5 minutes. 0 → ok, 1–24 → warn, 25 or more → alert. While open, it stays
     open down to 10; 1–9 → warn, 0 → ok (hysteresis).
   - `failed_jobs.total`: rows kept, estimated. 100,000 or more → alert, open until it drops under 80,000. The
     estimate is never unknown: when the statistics are (never analysed, or after `TRUNCATE`), an empty heap is 0 and
     anything else is counted, stopping at the alert line (code review: a truncated table kept the alert open).
   - The rules are pure (`Domain\AlertLevel`); the thresholds are in `config/trik.php` (`alerts.failed_jobs`).
3. **Bounded reads only.**
   - Q1, the rate: `count(*) … where failed_at >= ? group by queue`, on the new index.
   - Q2, the top jobs: only when Q1 found any. The newest 1,000 failures in the window, with the job class and the
     workspace read from the payload's **text** by regular expression (no JSON parsing; see Facts). `sampled` is true
     when the window held more.
   - Q3, the total: `pg_class` (reltuples / relpages × the current pages), never `count(*)`. It sits behind
     `Application\TableStats`, so tests can fake 150,000 rows.
   - Window bounds come from PHP in UTC, never the database's `now()`.
   - The new index is `failed_jobs_failed_at_index on failed_jobs (failed_at) include (queue)`. It is built
     concurrently, outside a transaction. An interrupted build leaves an INVALID index, which the migration drops and
     builds again. It runs on every database (harmless on shards).
4. **The System Lab is counted and labelled, not left out.** A row is lab when its queue is `trik.lab.queue` (when that
   isn't `default`), or its workspace is a sandbox (`Workspaces\Application\SandboxWorkspaces::ids()`). `by_queue[].lab`
   and `top_jobs[].lab` (how many) show it.
5. **State moves by compare-and-set.** A run inserts the row if missing, stores the reading, then moves the state with
   `update … where key = ? and state = ? and since = ? returning key` (through `Catalog::select`, so it runs on the
   primary). Before sending, a notice is claimed: `notified_at` is set where it still holds the value the run read.
   - When at least one channel takes the notice, `notified_at` stays set.
   - When every channel fails, it goes back to its old value, and the next minute tries again.
   - When no channel is configured (no URL, no owner staff), the notice counts as handled, so nothing retries forever.
6. **What gets sent.**
   - **Opened:** when a key enters `alert`, or on the next run if nobody was told yet.
   - **Reminder:** while the alert stays open, every 60 minutes for the rate, every 24 hours for the total.
   - **Recovered:** when a key leaves `alert` (to warn or ok), only if an "opened" notice had gone out.
   - **Warn** never notifies anyone.
   - **The hold** (security review, PR #500: a rate crossing 25 in a burst every 6 minutes sent "opened" and
     "recovered" each cycle, about 20 emails per owner an hour). An alert someone was told about stays open for at
     least `reminder_minutes` (60) after its **last** notice (`notified_at`: the opening or the latest reminder). A
     reading under the recovery line during the hold changes nothing and sends nothing; a re-cross is the same alert.
     After the hold, a reading still under the line closes it with one "recovered". Every notice is followed by at least
     an hour before the next, except "recovered" → "opened", so each owner gets at most 2 emails in any hour. The cost: a
     "recovered" (and HQ's state, and the alert URL's next plain ping) can come up to an hour after the failures stopped;
     HQ shows `failed_last_5m` meanwhile. An alert nobody was told about (every channel failed) closes at once, silently.
     The **total** uses the same hour, not its 24-hour reminder: measured from the last notice, a day-long hold would
     keep it open, and the alert URL failing, for up to a day after `failed_jobs` was cleaned up; and the total moves by
     20,000-row swings of a statistics estimate, which can't flap within an hour. Default implemented; the owner may
     change it (a separate hold setting, or a hold from the opening only).
7. **Channels, synchronous.**
   - **Webhook** (`PLATFORM_ALERT_URL`, a healthchecks.io check: period 1 min, grace 10 min). After each good run (no
     key in alert), the plain URL. When an alert opens and with each reminder, `URL/fail`. While an alert stays open,
     nothing is sent, so the check stays down. Silence means the scheduler or the watch stopped: that is the dead man's
     switch. `Http::timeout(5)->retry(2, 200, throw: false)`. The body holds counts, queue names and class names only.
     Errors are logged by **exception class only**: a Guzzle message contains the URL, which is a secret.
   - **Email** to active owner staff (`StaffDirectory::ownerEmails()`, also used now by workspace deletions):
     `PlatformAlertNotice`, which is **not** `ShouldQueue`, sent with `notifyNow()`, one email each. It carries the
     counts, top jobs, since when, and the newest failure's **exception class** (`FailedJobs::exceptionClass()`), never its
     message: a message can quote what a seller or their customer typed (a refused value, a phone, a markdown link that
     the email would render as a link), and `summary()` masks only digit runs and emails. Security review, PR #500. SMTP now has a 10 s timeout (`MAIL_TIMEOUT`).
8. **HQ reads, never measures.** `GET /v1/admin/health` returns `failed_jobs_watch`, the stored rows merged. It is null
   before the first run, and `stale` when `checked_at` is older than 3 minutes (the scheduler's 2-minute grace + 1).
   `queues[].failed` is now "failed in the last 24 hours, counted up to 100,000". `/v1/status`'s email signal counts
   mail failures of the last hour, up to 10 (all that changes the state), through a **partial index on mail failures
   only**: `failed_jobs_mail_failed_at_index on failed_jobs (failed_at) where FailedJobs::MAIL_SQL` (the payload's
   text, `strpos`, never `::jsonb`). A flood of other failures can't hide them, and the read never touches the others
   (security review, PR #500: it used to look among the newest 1,000 failures only). Measured on 2 M rows with 200,000
   non-mail failures (2.6 KB TOASTed payloads) in the last hour: filtering every payload of the hour on the `failed_at`
   index took 13–17 s (a plain seq scan was chosen without `order by`: 11–16 s); the partial index answers in 0.2 ms,
   generic plan included. Built concurrently like the other index (32 s on those 2 M rows on a 1-CPU box).
9. **The scheduler's record of background tasks.** `ScheduleRecorder` now listens to `ScheduledBackgroundTaskFinished`.
   A background task is recorded when it ends, with its runtime and its exit code, not when it was started.

## Failure modes

| What breaks | What happens |
|---|---|
| The queue workers are down or flooded | The watch doesn't use the queue: it still measures and alerts |
| The scheduler container stops | No more pings: healthchecks.io alerts after its grace. HQ shows `stale` |
| The watch throws (database down) | Exit code 1, recorded as failed. No ping, so the dead man's switch fires |
| The alert URL is down or slow | 5 s timeout, 2 tries. Email still goes. Logged as a class name only |
| SMTP is down or slow | 10 s timeout per email. If the URL took the notice, it counts as notified. If every channel failed, it retries next minute |
| Two scheduler runs overlap | `withoutOverlapping(5)` + `onOneServer()`. The compare-and-set claims also stop double notices |
| A payload isn't JSON, or holds `\u0000` | Read as text: the job shows as `unknown`. The query never fails |
| The table was never analysed, or was truncated | An empty heap is 0; otherwise `count(*)` over at most 100,000 rows (`limit`), so the alert closes after a clean-up |
| A concurrent index build was interrupted | The INVALID index is dropped and rebuilt on the next migrate |

## Open questions (owner)

- Lab failures are counted and labelled, not left out (default implemented).
- Thresholds: 25 in 5 minutes (closes under 10), and 100,000 rows kept (closes under 80,000) (defaults implemented).
- The hold: an hour after the last notice, for both keys (default implemented; see Decisions 6).
- `PLATFORM_ALERT_URL` as a healthchecks.io check (period 1 min, grace 10 min): it needs creating and putting in the
  vault (`platform_alert_url`).
- 🔒 Clear production `failed_jobs` (about 4.8 M rows) before releasing this, so the two concurrent index builds are
  quick (the mail index reads every payload once).
  Owner only.
