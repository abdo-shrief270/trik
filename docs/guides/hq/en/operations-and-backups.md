---
title: Operations and backups
description: Handle failed jobs, check backups, restore drills and releases on the Operations page, and know what to do when one fails.
order: 6
updated: 2026-12-23
---

# Operations and backups

## What it's for

**Operations** has the failed jobs, the backups, the restore drills, the releases and maintenance mode. Owner, admin and
engineer can open it. Backups, drills and releases are shown as the server last reported them: they are run on the
server and through GitHub releases, never from Trik HQ.

The server's own scripts write the reports: the backup check every 5 minutes, a restore drill once a month per backup
repository, and the deploy script on every release.

## The page at a glance

- **Failed jobs**: find, retry or forget them. See [Health and alerts](./health-and-alerts.md).
- **Backups**, **Restore drills** and **Releases**, below.
- **Maintenance mode**: see [Announcements and maintenance](./announcements-and-maintenance.md).
- **Before a release**: four checks read from the system: backups healthy, fewer than 100 jobs waiting, no open incident,
  and the last full system check passed. Nobody ticks them by hand. Look at them before publishing a release.

## Check the backups

Under **Backups**:

1. Look at the badge: **Healthy**, **Problem** or **Checks stopped**.
2. Read the line under the title: the **Database size**, how many seconds the WAL archiving is behind (or **WAL
   archiving is failing**), and when it was checked.
3. For each repository, on the server or off-site: **Repository healthy** or **Repository failing**, **Last full**, **Last
   differential** and the number of **Backups**.

## Check the restore drills

Under **Restore drills**, each repository is restored into a throwaway server once a month. For each one:
**Last drill**, **Took** and **Result** (**Restored and opened** or **FAILED to restore**). **Drill due** means the
last drill is older than the cadence (30 days plus 5 days of grace). **Never drilled** means it has never been tested.

A backup that was never restored is not a backup. Treat a due or failed drill as a problem.

## Check the releases

Under **Releases**:

- **This API runs**, under the title: the release the API is running. If it isn't the live one, you see **The API is not
  running the release deploy.sh put live: check the server.**
- The last deploys, newest first. **Live** marks the one running now and **Previous (rollback)** the one before it. The
  others show their outcome. Select the number of migrations to read their names.

Releases are published on GitHub and deployed by the Deploy workflow. A rollback is a re-run of that workflow with the
previous release. See the [deploy runbook](../../../runbooks/deploy.md).

## What each status means

| Label | Meaning |
|---|---|
| **Healthy** | The last backup check found no problem |
| **Problem** | The backup check found problems: read them on the card |
| **Checks stopped** | No backup check for more than 15 minutes: the check itself is not running |
| **Drill due** / **Never drilled** | The repository needs a restore drill |
| **Live** (a release) | The release running now, or an older one that went live |
| **Rolled back** | The deploy failed and the previous release was put back |
| **Failed, not rolled back** | The deploy failed and the previous release did not start either, or there is none. Trik may be down: ask an engineer to look at the server now |
| **Pull failed** | The server couldn't download the release images |
| **Migration failed** | A database migration failed during the deploy |

## Common problems

### "No backup check has reported yet"

The backup check has not written its report, or the status folder is not mounted. Ask an engineer to check the server
as the [backups runbook](../../../runbooks/backups.md) says.

### **Backups need attention** on Health

The same signal as here. Open **Operations**, read the problem, and follow the
[backups runbook](../../../runbooks/backups.md).

### I'm looking for the feature calendar

**Releases** here means the versions of the code. When features turn on is on the **Releases** page in the menu. See
[Features and releases](./features-and-releases.md).

### The off-site repository is missing

Off-site backups need credentials that are not configured yet. Only the repository on the server shows until then.

## Related guides

- [Health and alerts](./health-and-alerts.md)
- [Features and releases](./features-and-releases.md)
- [Announcements and maintenance](./announcements-and-maintenance.md)
- [Runbook: backups](../../../runbooks/backups.md)
- [Runbook: deploy](../../../runbooks/deploy.md)
