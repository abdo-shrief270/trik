---
title: Announcements and maintenance
description: Show a banner to sellers, and put the seller app in read-only maintenance mode.
order: 7
updated: 2026-12-14
---

# Announcements and maintenance

## What it's for

**Announcements** has two tools. Owner, admin and engineer can use them.

- **Announcements**: banners above the seller app, for everyone or for some workspaces.
- **Maintenance mode**: sellers can look but not change anything, for example during a database restore.

Every change asks for a **Reason**, needs a fresh code and is in the audit log.

## Publish an announcement

1. Open **Announcements** and go to **New announcement**.
2. Choose the **Kind**: **Information**, **Planned maintenance**, or **Incident (can’t be dismissed)**.
3. Write **Text (Arabic)** and **Text (English)** (up to 500 characters each). Most sellers read Arabic: write it
   first, not as a translation.
4. Set **Starts (empty = now)** and **Ends (empty = until you end it)**.
5. To target some sellers only, list their workspace ids in **Only these workspaces**, separated by commas or spaces.
   Empty means everyone.
6. Enter the **Reason** and select **Publish**, then enter your code.

Sellers see it above the page. They can dismiss **Information** and **Planned maintenance** banners (per browser), not
incidents. At most 5 show at once, incidents first.

To stop one early, select **End** on it. One that hasn't started yet never shows.

## Turn maintenance mode on or off

While it's on, every change a seller makes answers "under maintenance" with your message. Reading keeps working,
and so do Trik HQ, signing in and webhooks (incoming WhatsApp messages and store orders are still stored).

1. Under **Maintenance mode**, check **Message (Arabic)** and **Message (English)**. A default text is filled in.
2. Enter the **Reason**.
3. Select **Turn on maintenance mode** and enter your code. It takes effect within 10 seconds.
4. When the work is done, select **Turn it off**, with a reason.

Maintenance mode does not stop the queue workers or webhooks. For a full freeze (a restore), follow the restore steps
in the [backups runbook](../../../runbooks/backups.md), which stop the app and the workers.

## What each status means

| Label | Meaning |
|---|---|
| **Showing** | The announcement is on sellers' screens now |
| **Scheduled** | It starts later |
| **Ended** | It ended, or was ended by staff |
| **Everyone** / **{n} workspaces** | Who sees it |
| **On since {when}** / **Off** | Maintenance mode |

## Common problems

### A seller doesn't see the announcement

Check its window and audience. A seller who dismissed it doesn't see it again in that browser. Incidents can't be
dismissed.

### Sellers report "Trik is under maintenance" but nobody turned it on

Open **Announcements** and check **Maintenance mode**. If it is **Off**, the message came from something else: check
[Health](./health-and-alerts.md).

## Related guides

- [Status page](./status-page.md)
- [Operations and backups](./operations-and-backups.md)
- [Health and alerts](./health-and-alerts.md)
