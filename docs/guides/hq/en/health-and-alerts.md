---
title: Health and alerts
description: Read the Health page, react to operational alerts, replay parked webhooks, and retry or forget failed jobs safely.
order: 5
updated: 2026-12-23
---

# Health and alerts

## What it's for

**Health** shows what the platform is doing right now: queues, scheduled tasks, webhook backlog, the database, Redis,
disk, real time and the quality of the WhatsApp numbers. It refreshes every 15 seconds, and at once when an alert opens or closes. The list of failed jobs is on
**Operations**. Owner, admin and engineer can open it.

A watch runs every minute on the server and raises operational alerts. Owner staff get an email when an alert
opens, a reminder while it stays open, and a "recovered" email when it closes. Trik HQ shows the same alerts at the top
of Health, sums them up on **Overview**, and counts them beside **Health** in the menu.

## Read the page

From top to bottom:

- The failed-jobs watch: "Failed jobs: all quiet", or how many jobs failed in the last 5 minutes, what is failing most
  and by queue, and whether "Trik's owners were alerted".
- The operational alerts: one line per open alert, with its facts, when it started and a **Runbook: first checks** link.
  When all is well: "Queues, webhooks, scheduled tasks, backups and Redis: all quiet".
- Five boxes: Postgres (connections and size, the longest active query), Redis for the **Queue** and for the **Cache**,
  **Disk**, and Centrifugo (connected clients).
- **Queues**: per queue, **Waiting**, **Oldest** and **Failed (24 h)**. **Failed jobs** opens the list on **Operations**.
- **Scheduled tasks**: how often each runs, its last run and its **State**; **Overdue** means more than 2 minutes late,
  **Failed** means its last run failed.
- **Webhook backlog**: deliveries stored but not processed yet, per source and per workspace. Parked ones gave up after
  5 attempts.
- **Slowest queries** (when the database extension is installed).
- **WhatsApp numbers**: how many have good, medium or low quality, and the ones that need care. Select one to open its
  workspace.

Select **Refresh** to read it again now.

## React to an alert

1. Read the alert's title and facts. Examples: a queue that is falling behind, **Webhook deliveries are piling
   up**, **A critical scheduled task is late**, **Backups need attention**, **The queue's Redis is filling up**.
2. Select **Runbook: first checks**. It opens the matching section of the [operational alerts
   runbook](../../../runbooks/ops-alerts.md).
3. Follow the first checks. Fixing the server is for engineers with server access; everything on the server goes
   through the deploy process and Ansible, never ad-hoc changes.
4. If sellers are affected, publish an incident on the [Status page](./status-page.md).

When the reading drops back, the alert stays open a while longer in case it comes back (**Alert, recovering**), then
closes with one "recovered" email. That is normal: don't chase it.

For failed jobs piling up, use the [failed jobs alert runbook](../../../runbooks/failed-jobs-alert.md).

## Retry or forget failed jobs

Fix the cause first. Retrying a job that fails for the same reason only fills the list again.

1. Open **Operations**. **Failed jobs** is the first card.
2. Narrow the list: type part of the class name in **Job name** (case-sensitive, last 14 days) and press Enter. If the
   search runs out of time, select **Keep searching** or type a longer part of the name.
3. Tick the jobs, or the box at the top of the list for all of them. The buttons appear above the list.
4. Select **Retry** to put them back on their queue, in their workspace, or **Forget** to delete their records for good
   (they will not run). Both buttons show how many jobs are ticked.
5. Enter the **Reason** and confirm with your code.

**Forget** can't be undone. Each action is in the audit log.

## Replay parked webhooks

A delivery is parked after 5 failed attempts. After fixing the cause (for example a bug that was released, or a store
that answered errors):

1. Open the workspace from the **Webhook backlog** list, or its **Channels and stores** tab from **Workspaces**.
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
| An amber box (Redis) | Working with a problem (no persistence, evicting, nearly full) |
| A red box | Not answering, or very low disk space |
| **On time** / **Overdue** / **Failed** (scheduled task) | Ran as planned / more than 2 minutes late / its last run failed |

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

Failures from lab workspaces are counted, and the alert says how many come from the System Lab. A load run in the lab can
cause them: check [System Lab](./system-lab.md) before acting.

## Related guides

- [Operations and backups](./operations-and-backups.md)
- [Status page](./status-page.md)
- [Runbook: operational alerts](../../../runbooks/ops-alerts.md)
- [Runbook: failed jobs alert](../../../runbooks/failed-jobs-alert.md)
