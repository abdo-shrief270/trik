# Operational alerts (queues, webhooks, scheduler, backups, Redis)

Code: the Platform module (`platform:watch`, `Application/Alerts`). Failed jobs have their own runbook:
[failed-jobs-alert.md](failed-jobs-alert.md). Everything about the healthchecks.io check, the 1 hour hold and who
gets the email is the same as there.

## How it works

Every minute the scheduler runs `platform:watch`. It reads each source, keeps one row per signal (a "key") in
`platform_alerts` (`ok`, `warn` or `alert`) and:

- **alert:** emails every active owner staff member (opened, a reminder while it stays open, recovered once it closes)
  and pings the healthchecks.io URL's `/fail`;
- **warn:** shows in HQ only, never emails;
- **unknown:** the source couldn't be read this run. Nothing moves and nothing is sent: an open alert stays open
  (without reminders), and a quiet key stays quiet. HQ shows it as "unknown" with the reason when there is one. The
  watch logs `platform:watch could not read a source` once, when the source stops answering, not every minute.

The "all good" ping goes out only when **no key of any source** is in alert (unknown doesn't stop it). Every alert
stays open at least an hour after its last notice (the hold), so a signal that flaps emails each owner at most twice
an hour.

| Key | Source | warn | alert | closes | reminder |
|---|---|---|---|---|---|
| `queue.lag.<queue>` | oldest job waiting on each queue the workers serve (Redis) | 150 s | 300 s | under 120 s | hourly |
| `queue.lag.long` | the same for imports and exports, which may take an hour each | 2 h | 3 h | under 2 h | hourly |
| `webhooks.backlog` | WhatsApp and store deliveries not processed yet, all shards (parked ones aside) | 300 s or 2,500 | 600 s or 5,000 | under 300 s **and** 2,500 | hourly |
| `scheduler.overdue` | a critical scheduled task is late | 150 s | 300 s | under 300 s | hourly |
| `backups.stale` | `backups.json` (`backup.sh check`) | check 15 min old, or no backup in 26 h | see below | none of them holds | daily |
| `redis.memory.queue` | used / maxmemory of the queue instance | 60 % | 80 % | under 70 % | hourly |
| `redis.memory.cache` | used / maxmemory of the cache instance | 95 % | never | | |
| `go.*` | Redpanda and the Go services, only where they run | | | | |
| `secrets.tombstone_key` | production only: `TOMBSTONE_KEY` missing or under 32 bytes, or a `TOMBSTONE_PREVIOUS_KEYS` entry under 32 bytes, or the legacy APP_KEY fallback (`TOMBSTONE_LEGACY_APP_KEY`) on (configuration, no read) | never | at once | as soon as fixed (no hold) | hourly |

Backups alert when any of these holds: the check is over 30 minutes old (`check_stale`), the check found a problem
(`ok` false, `not_ok`), no backup of any kind in 36 hours (`no_recent_backup`; a daily differential was missed), or no
full backup in 8 days (`no_recent_full`; the Sunday full was missed).

The critical tasks (`trik.alerts.scheduler.critical_tasks`): `whatsapp:sweep`, `queue:resume-stored`, `commerce:sweep`, `confirmation:tick`,
`platform:run-deletions`, `whatsapp:maintain`, `platform:maintain`, `queue:prune-failed`. `platform:watch` is never one:
when the scheduler stops, the watch stops too, and healthchecks.io's silence is the alert.

`go.down`, `go.waiting.<messages, statuses, campaigns>`, `go.dead`, `go.refused`, `go.retries` and `go.disk`: what each means and what to do is in
[go-services.md](go-services.md#when-something-alerts). Lines (`alerts.go` in `config/trik.php`): a service silent for 3 minutes; records that haven't caught up for 5 minutes (campaigns 10);
any record put aside (a day long); 20 deliveries refused in a minute; 5 minutes of retries; under 30 GB free (Redpanda refuses under 20).

## What staff see

- **HQ -> Health**: the alert banners (`alerts[]` in `/v1/admin/health`), loudest first. "Held" means the reading is
  already back under the line and the alert closes at the time shown. "Stale" means the watch itself hasn't run for 3
  minutes: check the scheduler first (failed-jobs runbook, step 1).
- **Email**: the headline in English and Arabic, then counts, ages and names (queue, task, Redis role). Never a
  payload, a customer's data or an error message.

## First checks, per alert

Server commands run in `/srv/trik/infra/production`. Write what you find in the incident notes
(`incident-template.md`).

### `queue.lag.<queue>`: a queue is falling behind

1. HQ -> Health -> Queues: how many wait, and is the failed count rising too (failed-jobs banner)?
2. Are the workers up? `docker compose ps worker` and `docker compose logs --tail 100 worker`. A worker stuck on one
   long job shows the same job running for minutes.
3. A burst (a backfill) drains by itself: watch the oldest age drop. Not draining: restart the workers
   (`docker compose up -d worker`), then check Redis memory (below).
4. The lab queue lagging during a load run is expected; stop the run in HQ -> System Lab if it hurts.
5. Campaigns are not a cause: they wait in queues of their own, behind this one (HQ -> Health -> Queues, `campaigns`), and make way
   within a second. No alert watches that row: jobs wait there for as long as a campaign lasts.
6. `queue.lag.long`: imports and exports wait, nothing else. At most half of the workers have one at a time ([`queue-backlog.md`](queue-backlog.md)).
   A release before v1.14.0 doesn't read this queue at all: [`rollback.md`](rollback.md#2-deploy-the-previous-release).

### `webhooks.backlog`: deliveries piling up

1. HQ -> Health -> Webhook backlog: which source (WhatsApp or stores) and which workspaces.
2. Deliveries are processed by queue jobs: check `queue.lag.*` first. A lagging queue explains the backlog.
3. One workspace with most of it: a store or number in a loop; look at HQ -> the workspace -> diagnostics.
4. Errors on every delivery (attempts climbing): read the failed jobs; a provider change or a bad release. Fix, then
   the sweeps (`whatsapp:sweep`, `commerce:sweep`, every minute) pick them up again. Parked deliveries (5 attempts)
   aren't counted here; replay them from HQ once the cause is fixed.

### `scheduler.overdue`: a critical task is late

1. HQ -> Health -> Scheduler: which task, since when, did its last run fail.
2. A task still running (a long sweep) blocks its next runs (`withoutOverlapping`): `docker compose logs --tail 200
   scheduler`. A stuck run is released after its lock expires; restart the scheduler if it never ends
   (`docker compose up -d scheduler`).
3. `whatsapp:maintain` late means no partitions are made ahead: run it by hand (`docker compose exec scheduler php
   artisan whatsapp:maintain`) before the month turns.
4. A task listed as "unseen" has never run since the table was made: a renamed command, or one taken out of the
   schedule. Fix the config list in a PR.

### `backups.stale`: backups need attention

Follow [backups.md](backups.md). In short:
1. `check_stale`: the backup check stopped. `./backup.sh check` by hand, then look at its cron (Ansible).
2. `not_ok`: HQ -> Operations lists the problems (WAL archiving, a repository unreachable). Fix the repository or its
   credentials in the vault, re-run Ansible.
3. `no_recent_backup` / `no_recent_full`: the cron job didn't run or failed. Run `./backup.sh diff` (or `full`) by hand
   and read its log.
The reminder is daily: a backup problem rarely needs an hourly email, but it never closes until it is fixed.

### `redis.memory.queue`: the queue's Redis is filling up

The queue instance never evicts (`noeviction`): full, it refuses writes, and jobs, sessions and locks fail.
1. HQ -> Health -> Redis: used, peak and max.
2. Usually a queue that doesn't drain (see `queue.lag.*`) or a flood of delayed jobs. Drain the cause first.
3. Raise `maxmemory` in the Ansible vars only with room on the server; never switch the policy to an evicting one.

### `redis.memory.cache`: the cache is nearly full (warn only)

Normal for a cache that evicts (it fills, then drops the least used keys). Look only if the hit rate drops or
evictions climb fast: a key family without a TTL.

### `secrets.tombstone_key`: the tombstone key needs attention

Email and the alert URL only (HQ's Health list doesn't show this family yet). While it is open, every customer erasure
fails and is retried: it can't keep the customer's opt-outs as "do not message" tombstones without the key, so it
deletes nothing (the privacy request shows `TOMBSTONE_KEY is not set`). Sending and lookups are not affected.
1. Set `tombstone_key` in the vault (`docs/runbooks/app-key-rotation.md`, "Tombstone key"), or fix the short entry of
   `tombstone_previous_keys`. Ansible `--tags app`, then recreate `api worker lab-worker scheduler`.
   - "TOMBSTONE_LEGACY_APP_KEY is on": the one-time fallback for tombstones keyed from APP_KEY. Erasures are not
     affected. Follow its cutover (`docs/runbooks/app-key-rotation.md`, "Legacy fallback"), then set
     `tombstone_legacy_app_key: false`; the alert reminds you until then.
2. The next `platform:watch` run closes it. Pending erasures finish on their next retry; one that already failed five
   times is `failed` in the privacy requests: create it again.

### Unknown

A source that can't be read is not an alert. Still, find out why within the day:
- `maxmemory is not set`: that Redis has no `maxmemory`, so there is no line to measure against. Set one in Ansible.
- `backups.json is missing or unreadable`: the status folder is mounted but `backup.sh check` hasn't written the file
  (or wrote a broken one). Run `./backup.sh check`.
  The watch runs in the `scheduler` container: the folder must be mounted there (`infra/production/compose.yml`), not only
  in `api`; without the mount the backups alert has no key and HQ shows nothing for it.
- An error class (a Redis or database exception): that server isn't answering the watch. HQ -> Health shows the same
  part as down.

## Silencing and clearing

- **The fix is the silencer.** An alert closes on its own an hour after its last notice once the reading is back under
  its line, with one "recovered" email.
- **To stop the emails for a known problem** that will take long to fix: there is no mute button by design. Raise the
  line in `config/trik.php` (`alerts.*`) in a PR and release, or take a task out of `critical_tasks`. Say so in the
  incident notes.
- **A key that no longer exists** (a queue renamed, a Redis role merged) is no longer read or shown; its row stays in
  `platform_alerts` harmlessly. To clear it, as the database owner: `DELETE FROM platform_alerts WHERE key = '…';`
  (owner decision; it never touches anything else).
- **healthchecks.io failing** while HQ shows no alert: the scheduler or the watch stopped (the "stale" banner), or an
  alert is held. Check HQ first.

## Where the thresholds live

`apps/api/config/trik.php`, `alerts`: `hold_minutes`, `reminder_minutes`, `queue_lag`, `webhooks`, `scheduler`
(with `critical_tasks`), `backups`, `redis`, and `statement_timeout_ms` (5 s: a slower database read makes the source
unknown for that run instead of holding up the watch). They are code defaults: change them in a PR and release.
