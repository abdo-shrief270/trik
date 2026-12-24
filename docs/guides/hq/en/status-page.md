---
title: Status page
description: See what the public status page shows, and publish incidents, planned maintenance and their updates.
order: 8
updated: 2026-12-23
---

# Status page

## What it's for

The public status page (status.trikhq.cloud) tells sellers whether Trik works. It reads Trik's state every minute. In
Trik HQ, **Status page** shows what the signals say now, and lets owner, admin and engineer publish incidents and
planned maintenance there, in Arabic and English.

The page shows states and the text you write only: never errors, server names, emails or numbers. Who wrote an update
stays in Trik HQ.

## Read the signals

**Components** lists each one with two states. **The signals say now** is computed from the system (lab workspaces
excluded), before anything you publish. **Shown to sellers** is what the public page says, with your incidents counted:

**Website**, **Web app**, **API**, **WhatsApp: receiving**, **WhatsApp: sending**, **Store sync**,
**Real-time updates**, **Email**.

The website, web app and API are checked by the status page itself, from outside. The others come from Trik: for
example, WhatsApp sending is **Degraded** when 10% of the last 15 minutes' sends failed, and an **Outage** at 50%.

## Publish an incident

1. In **Publish an incident or maintenance**, beside the page (on a phone, a button at the bottom), choose **Incident**.
2. Choose the **Impact**: **No impact**, **Minor (degraded)**, **Major (outage)** or **Critical (outage)**.
3. Tick the components under **Affected**.
4. Write **Title (English)**, **Title (Arabic)**, **First update (English)** and **First update (Arabic)**. Say what
   sellers notice and what to do, not the technical cause.
5. Select **Publish** and enter your code. It appears on the public page at once.

An incident can only make its components look worse than the signals, never better.

## Post an update

1. Under **Published incidents and maintenance**, find the incident and select **Post an update**.
2. Choose the new **Status**: **Investigating**, **Identified**, **Monitoring** or **Resolved**.
3. Change the **Impact** if needed, or leave **Unchanged**.
4. Write the update in Arabic and English and select **Post**.

Post an update whenever something changes, and resolve the incident when the signals are back to
**Operational**.

## Plan maintenance

1. In the same form, choose **Maintenance**.
2. Tick the components, write the titles and first update, and set the window in **From** and **To**, in Cairo time.
3. Select **Publish**.

During the window, the affected components show **Maintenance**. Move it through **Scheduled**, **In progress** and
**Completed** with updates. If sellers can't make changes during it, also turn on
[maintenance mode](./announcements-and-maintenance.md).

Finished incidents and maintenance move to **Earlier**, with all their updates. **Open the public page** at the top shows
what sellers see.

## What each status means

| Label | Meaning |
|---|---|
| **Operational** | Working |
| **Degraded** | Working, but slow or with some failures |
| **Outage** | Not working |
| **Maintenance** | Planned maintenance is running |
| **Investigating** / **Identified** / **Monitoring** / **Resolved** | Where an incident stands |
| **Scheduled** / **In progress** / **Completed** | Where planned maintenance stands |

## Common problems

### The public page shows a problem I didn't publish

The signals found it. Check [Health](./health-and-alerts.md) and publish an incident so sellers know you are on it.

### "We couldn't load the status page's incidents."

The list didn't load, but you can still publish. Try again before publishing, so you don't publish the same incident
twice.

## Related guides

- [Announcements and maintenance](./announcements-and-maintenance.md)
- [Health and alerts](./health-and-alerts.md)
- [Support desk](./support-desk.md)
