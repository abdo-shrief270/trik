---
title: Health and alerts
description: Read the Health page, react to operational alerts, and retry or forget failed jobs safely.
order: 5
updated: 2026-12-14
---

# Health and alerts

## What it's for

**Health** shows what the platform is doing right now: queues, scheduled tasks, webhook backlog, the database, Redis,
disk, real time and failed jobs. It refreshes every 30 seconds. Owner, admin and engineer can open it.

A watch runs every minute on the server and raises operational alerts. Owner staff get an email when an alert
opens, a reminder while it stays open, and a "recovered" email when it closes. Trik HQ shows the same alerts at the top
of Health.

## Read the page

From top to bottom:

- **Operational alerts**: one line per open alert, with its facts, **Started {when}** and a
  **Runbook: first checks** link. When all is well: "Queues, webhooks, scheduled tasks, backups and Redis: all quiet".
- **Failed jobs** watch: "Failed jobs: all quiet", or how many jobs failed in the last 5 minutes, what is failing most
  and by queue, and whether "Trik's owners were alerted".
- **Postgres** (connections and size, the longest active query), **Disk**, **Centrifugo** (connected clients) and
  Redis: **Queue** and **Cache**.
- **Queues**: per queue, **Waiting**, **Oldest** and **Failed (24 h)**.
- **Scheduled tasks**: each task's last run; **Overdue** means more than 2 minutes late, **Failed** means its last run
  failed.
- **Webhook backlog**: deliveries stored but not processed yet, per source and per workspace. Parked ones gave up after
  5 attempts.
- **Slowest queries** (when the database extension is installed).
- **Failed jobs**: the list of jobs that still failed after their retries.

Select **Refresh** to read it again now.

## React to an alert

1. Read the alert's title and facts. Examples: **The {name} queue is falling behind**, **Webhook deliveries are piling
   up**, **A critical scheduled task is late**, **Backups need attention**, **The queue's Redis is filling up**.
2. Select **Runbook: first checks**. It opens the matching section of the
   [operational alerts runbook](../../../runbooks/ops-alerts.md).
3. Follow the first checks. Fixing the server is for engineers with server access; everything on the server goes
   through the deploy process and Ansible, never ad-hoc changes.
4. If sellers are affected, publish an incident on the [Status page](./status-page.md).

When the reading drops back, the alert stays open a while longer in case it comes back (**Alert, recovering**), then
closes with one "recovered" email. That is normal: don't chase it.

For failed jobs piling up, use the [failed jobs alert runbook](../../../runbooks/failed-jobs-alert.md).

## Retry or forget failed jobs

Fix the cause first. Retrying a job that fails for the same reason only fills the list again.

1. In **Failed jobs**, narrow the list: type part of the class name in **Job name** (case-sensitive, last 14 days) and
   select **Find**. If the search runs out of time, select **Keep searching** or type a longer part of the name.
2. Tick the jobs, or **Select all**.
3. Select **Retry ({n})** to put them back on their queue, in their workspace, or **Forget ({n})** to delete their
   records for good (they will not run).
4. Enter the **Reason** and confirm with your code.

**Forget ({n})** can't be undone. Each action is in the audit log.

## Replay parked webhooks

A delivery is parked after 5 failed attempts. After fixing the cause (for example a bug that was released, or a store
that answered errors):

1. Open the workspace from the **Webhook backlog** list (or from **Workspaces**).
2. Select **Replay parked webhooks**, enter the **Reason** and confirm.

Parked WhatsApp and store deliveries of that workspace get a full set of attempts again. Processed deliveries are never
replayed.

## What each status means

| Label | Meaning |
|---|---|
| **Alert** | Over the alert line: owners were emailed |
| **Alert, recovering** | Back under the line; the alert stays open for a while in case it comes back |
| **Warning** | Over the warning line: nobody is emailed |
| **Unknown** | The watch couldn't read this signal. Not an alert: nothing was decided or sent |
| **Degraded** (Redis) | Working with a problem (no persistence, evicting, nearly full) |
| **Down** (Redis) | Not answering |
| **Overdue** (scheduled task) | More than 2 minutes late |

If the page says "The watch hasn't run for over 3 minutes: the scheduler may be down", the alerts you see may be
old. The scheduler runs the watch: treat it as an incident and follow the runbook.

## Common problems

### "We couldn't read the system's health."

Your connection or the API failed. Select **Try again**. If HQ itself is down, check the public status page and the
server per the runbooks.

### "Slow queries need the pg_stat_statements extension on the database."

The database extension is not installed. That only hides **Slowest queries**; the rest works.

### The failed-jobs search takes too long

The search is case-sensitive and reads the last 14 days. Type a longer, exact part of the class name.

### An alert shows a System Lab count

Failures from lab workspaces are counted and labelled (**{n} of them from the System Lab**). A load run in the lab can
cause them: check [System Lab](./system-lab.md) before acting.

## Related guides

- [Operations and backups](./operations-and-backups.md)
- [Status page](./status-page.md)
- [Runbook: operational alerts](../../../runbooks/ops-alerts.md)
- [Runbook: failed jobs alert](../../../runbooks/failed-jobs-alert.md)
