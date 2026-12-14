---
title: Operations and backups
description: Check backups, restore drills and releases on the Operations page, and know what to do when one fails.
order: 6
updated: 2026-12-14
---

# Operations and backups

## What it's for

**Operations** shows backups, restore drills and releases, as the server last reported them. Owner, admin and engineer
can open it. It is read only: backups, drills and releases are run on the server and through GitHub releases, never
from Trik HQ.

The server's own scripts write the reports: the backup check every 5 minutes, a restore drill once a month per backup
repository, and the deploy script on every release.

## Check the backups

Under **Backups**:

1. Look at the badge: **Healthy**, **Problem** or **Checks stopped**, and **checked {when}**.
2. Read the WAL archiving line: **WAL archiving: {s} s behind**, or **WAL archiving is failing**.
3. For each repository (**Repository {n} · on the server** or **Repository {n} · off-site**): **Repository healthy**
   or **Repository failing**, the number of backups, **Last full** and **Last differential**.
4. Note the **Database size**.

## Check the restore drills

Under **Restore drills**, each repository is restored into a throwaway server once a month. For each one:
**Last drill**, **Took** and **Result** (**Restored and opened** or **FAILED to restore**). **Drill due** means the
last drill is older than the cadence (30 days plus 5 days of grace). **Never drilled** means it has never been tested.

A backup that was never restored is not a backup. Treat a due or failed drill as a problem.

## Check the releases

Under **Releases**:

- **Live**: the release running now, and **Previous (rollback)**.
- **This API runs**: the image the API is running. If it differs from **Live**, you see **The API is not running the
  release deploy.sh put live: check the server.**
- The last deploys, each with its outcome and the number of migrations.

Releases are published on GitHub and deployed by the Deploy workflow. A rollback is a re-run of that workflow with the
previous release. See the [deploy runbook](../../../runbooks/deploy.md).

## What each status means

| Label | Meaning |
|---|---|
| **Healthy** | The last backup check found no problem |
| **Problem** | The backup check found problems: read them on the card |
| **Checks stopped** | No backup check for more than 15 minutes: the check itself is not running |
| **Drill due** / **Never drilled** | The repository needs a restore drill |
| **Live** (deploy) | The release went live |
| **Rolled back** | The deploy failed and the previous release was put back |
| **Failed, nothing to roll back to** | The deploy failed and there was no previous release |
| **Pull failed** | The server couldn't download the release images |
| **Migration failed** | A database migration failed during the deploy |

## Common problems

### "No backup check has reported yet"

The backup check has not written its report, or the status folder is not mounted. Ask an engineer to check the server
as the [backups runbook](../../../runbooks/backups.md) says.

### **Backups need attention** on Health

The same signal as here. Open **Operations**, read the problem, and follow the
[backups runbook](../../../runbooks/backups.md).

### The off-site repository is missing

Off-site backups need credentials that are not configured yet. Only the repository on the server shows until then.

## Related guides

- [Health and alerts](./health-and-alerts.md)
- [Announcements and maintenance](./announcements-and-maintenance.md)
- [Runbook: backups](../../../runbooks/backups.md)
- [Runbook: deploy](../../../runbooks/deploy.md)
