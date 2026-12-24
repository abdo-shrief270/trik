---
title: Announcements and maintenance
description: Show a banner to sellers, and put the seller app in read-only maintenance mode.
order: 7
updated: 2026-12-23
---

# Announcements and maintenance

## What it's for

Two tools to reach every seller at once. Owner, admin and engineer can use them.

- **Announcements** (its own page): banners above the seller app, for everyone or for some workspaces.
- **Maintenance mode** (on **Operations**): sellers can look but not change anything, for example during a database
  restore.

Every change asks for a **Reason**, needs a fresh code and is in the audit log.

## Publish an announcement

1. Open **Announcements**. **New announcement** is beside the list (on a phone, a button at the bottom).
2. Choose the **Kind**: **Information**, **Planned maintenance**, or **Incident (can’t be dismissed)**.
3. Write **Text (English)** and **Text (Arabic)** (up to 500 characters each). Most sellers read Arabic: write it with
   care, not as a translation.
4. Set **Starts** and **Ends**, in Cairo time. An empty **Starts** means now. An empty **Ends** means until you end it.
5. To target some sellers only, search for each workspace by name in **Only these workspaces** and pick it. Nobody picked
   means everyone.
6. Check **How sellers see it**.
7. Enter the **Reason** and select **Publish**, then enter your code.

Sellers see it above the page. They can dismiss **Information** and **Planned maintenance** banners (per browser), not
incidents. At most 5 show at once, incidents first.

To stop one early, select **End** on it. One that hasn't started yet never shows.

## Turn maintenance mode on or off

While it's on, every change a seller makes answers "under maintenance" with your message. Reading keeps working,
and so do Trik HQ, signing in and webhooks (incoming WhatsApp messages and store orders are still stored).

1. Open **Operations**. **Maintenance mode** is beside the page (on a phone or a small window, at the end).
2. Check **Message (English)** and **Message (Arabic)**. A default text is filled in.
3. Select **Turn on maintenance mode**, enter the **Reason** and your code. It takes effect within 10 seconds.
4. When the work is done, select **Turn it off**, with a reason.

**Announcements** shows whether it is on, with a link to **Operations**.

Maintenance mode does not stop the queue workers or webhooks. For a full freeze (a restore), follow the restore steps
in the [backups runbook](../../../runbooks/backups.md), which stop the app and the workers.

## What each status means

| Label | Meaning |
|---|---|
| **Showing** | The announcement is on sellers' screens now |
| **Scheduled** | It starts later |
| **Ended** | It ended, or was ended by staff |
| **Everyone**, or a number of workspaces | Who sees it |
| **Off**, or since when it is on | Maintenance mode |

## Common problems

### A seller doesn't see the announcement

Check its window and audience. A seller who dismissed it doesn't see it again in that browser. Incidents can't be
dismissed.

### Sellers report "Trik is under maintenance" but nobody turned it on

Open **Operations** and check **Maintenance mode**. If it is **Off**, the message came from something else: check
[Health](./health-and-alerts.md).

## Related guides

- [Status page](./status-page.md)
- [Operations and backups](./operations-and-backups.md)
- [Health and alerts](./health-and-alerts.md)
