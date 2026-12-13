# Failed jobs alert

Added in #500. Design: `docs/architecture/notes/2026-12-failed-jobs-alert.md`. Measurements:
`docs/perf/2026-12-14-failed-jobs-watch.md`. Code: the Platform module (`platform:watch`).

## What it means

Every minute the scheduler runs `platform:watch`. It looks at the `failed_jobs` table and keeps one state per signal in
`platform_alerts` (`ok`, `warn` or `alert`).

| Signal | warn | alert | closes |
|---|---|---|---|
| Rate: failures in the last 5 minutes | 1 or more | 25 or more | under 10, and only after the hold |
| Total: rows kept in `failed_jobs` (a statistics estimate) | none | 100,000 or more | under 80,000, and only after the hold |

`warn` tells nobody. It only shows in HQ. An `alert` is the one that sends something.

Why it exists: a flood of 4.8 million failed jobs (#478) went unnoticed for days.

## What staff see

- **HQ -> Health**, a banner at the top, loudest first:
  - **stale** (red): the watch has not run for over 3 minutes. The scheduler may be down. Check it first.
  - **rate** (amber for warn, red for alert): how many, since when, the top job classes (with how many came from the
    System Lab), the queues, and whether the owners were told.
  - **too many kept** (red): about how many rows `failed_jobs` holds, and its size.
  - **held** (amber): failures have stopped, but the alert stays open until the time shown (see "The 1 hour hold").
  - "The watch hasn't run yet": quiet message before the first run after a release.
- **The queues table**: "Failed (24 h)", counted up to 100,000 (shown with a `+`).
- **Email** to every active owner staff member, when an alert opens, hourly while the rate alert stays open (daily for
  the total), and once when it recovers. It names the top job classes, the queues and the newest error's exception
  class only. It never carries the error message: that can quote what a seller or customer typed. Read the message in HQ.
- **The healthchecks.io check** (below) turns red when an alert opens, and also when the scheduler stops.

## The first 10 minutes

1. **Open HQ -> Health.** Is the banner "stale"? If yes, the scheduler is the problem: on the server run
   `docker compose ps` and `docker compose logs --tail 100 scheduler` (in `/srv/trik/infra/production`), restart it
   with `docker compose up -d scheduler`. Then go on.
2. **Find the top job class and queue** in the banner or the email. Check whether most come from the System Lab
   ("n of them from the System Lab"). Lab failures are counted but they are not sellers' jobs.
3. **Read the error** in HQ -> Health -> failed jobs, filtered by that job class. The first line is masked. Ask: one
   cause (a provider down, a bad release, a missing setting) or many?
4. **Stop the cause first.** A provider outage: wait or switch it off. A bad release: roll back (`deploy.md`, "Choosing
   the production release"). A bad setting: fix it in the vault, re-run Ansible.
5. **Retry or forget**, 100 at a time, with a reason and a fresh code:
   - **Retry** puts jobs back on their own queue, inside their workspace. Do it only once the cause is gone, or they fail
     again and the count grows.
   - **Forget** deletes the records for good. Use it for jobs that are no longer useful (an expired confirmation reminder).
6. **Confirm**: the 5-minute count in the banner drops under 10. The alert then closes after the hold, and one
   "recovered" email goes out.

### When to TRUNCATE

Only for a flood, when the total alert is open (100,000+ rows), the cause is fixed, and the rows are not worth keeping.
Retry and forget move 100 at a time, which is no use for millions of rows. On the server, as the database owner:

```bash
cd /srv/trik/infra/production
docker compose exec postgres psql -U postgres trik -c 'TRUNCATE failed_jobs;'
```

Failed jobs are only ever written to the catalog database (`trik`): the queue failer uses the catalog connection
whichever shard a job ran on, and the shard databases' copies of the table stay empty. This can't be undone, so first
note the top job classes and a sample error from HQ in the incident notes (`incident-template.md`). The emptied table
counts as 0 rows on the next run, but a notified alert stays open for its 1 h hold before the "recovered" email.

## Set up the healthchecks.io check (once)

1. Create a check on healthchecks.io: **period 1 minute, grace 10 minutes**.
2. Copy its ping URL into the Ansible vault as `platform_alert_url` (it is the secret; never commit it or paste it in
   an issue). Re-run Ansible (it rewrites `app.env`; don't edit it by hand), then
   `docker compose up -d api worker scheduler`.
3. Add yourself to the check's notification channels there (email, phone push).

How it works: the watch pings the URL after each good run. When an alert opens, and with each reminder, it pings
`/fail`. If the pings stop for more than the period plus grace, healthchecks.io alerts you itself, so a dead scheduler or
a dead server is noticed too. With no URL set, nothing is sent (the email and HQ still work).

## The 1 hour hold

An alert that staff were told about stays open for at least `reminder_minutes` (60) after its last notice, even if the
failures stop at once. A new burst inside that hour is the same alert, not a new email. The result: each owner gets at
most 2 emails in any hour. The cost: "recovered" can arrive up to an hour after the failures stop. HQ shows an amber
"held" banner with the time it closes.

## Thresholds and where to change them

`apps/api/config/trik.php`, `alerts.failed_jobs`:

| Key | Default | Meaning |
|---|---|---|
| `rate_5m` | 25 | failures in 5 minutes that open the rate alert |
| `recover_5m` | 10 | the rate alert closes under this |
| `total` / `total_recover` | 100,000 / 80,000 | rows kept: open / close |
| `reminder_minutes` | 60 | reminder interval for the rate alert, and the hold |
| `total_reminder_hours` | 24 | reminder interval for the total alert |
| `sample` | 1000 | newest failures read to name the top jobs |

These are code defaults: change them in a PR and release. The URL is `PLATFORM_ALERT_URL` (vault: `platform_alert_url`).
The System Lab's failures are counted and labelled, not left out; that was the owner default and can be changed.

## Release prerequisite (v1.5.0)

The release adds `platform_alerts` and two indexes on `failed_jobs`, built with `create index concurrently` (no write
lock). On about 4.8 million rows the migrate step takes roughly 10 to 30 minutes (2 million rows took 54 s on a dev box;
the second index reads every payload once). So, before publishing v1.5.0:

1. Decide whether the old failed jobs matter. The 4.8 M rows are the #478 flood; they are not worth keeping.
2. Clear them with `TRUNCATE failed_jobs;` on the catalog database (see above). Owner decision.
3. Then publish the release. Or accept a long migrate step; the running release keeps serving during it, and a failure
   leaves it untouched. An interrupted build leaves an invalid index, which the migration drops and builds again.

The previous release never reads `platform_alerts`, so rolling back is safe.
