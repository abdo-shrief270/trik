---
title: The audit log
description: See who changed what in your team and settings, and narrow the list to a person, an action or a range of days.
order: 16
updated: 2026-12-24
---

# The audit log

## What it's for

Trik writes down every change to the team and the settings of your workspace, with who made it and when. Nobody can
edit or delete these lines, Trik staff included. Use it to answer "who gave this person that role?" or "who cancelled
those orders in bulk?".

Who can read it: **Owner**, **Admin** and **Read-only**, and any custom role with the audit log permission. Everyone
else doesn't see **Audit log** in the settings menu, where it is the last entry under **Control**.

## Read the list

1. Go to **Settings** › **Audit log**.
2. The newest change is on top. Each line has five parts:

| Column | What it shows |
|---|---|
| **What happened** | The change, for example "Member role changed". Under it, the detail Trik knows: the old and the new role, the invited email address, or how many orders a bulk action reached. |
| **Area** | The part of Trik the change belongs to: Team, Orders, Stores… |
| **Who did it** | The person who made the change. "Trik (automatic)" means Trik did it by itself, for example a campaign that finished sending. |
| **To whom or what** | The person or thing the change was about, if there is one. |
| **When** | The date and time on your workspace's clock (see [Workspace settings](./workspace-settings.md)). |

3. Choose **Load more** at the bottom to see older lines.

On a phone each line is a card with the same parts.

## Filter the list

The four filters above the list work together:

- **Person**: only what one member of the team did.
- **What happened**: one action, or a whole group. "Team: everything" shows invitations, role changes and removals
  together; "Team: Member role changed" shows only role changes.
- **From day** and **To day (included)**: a range of days. The last day is included up to its last minute, and days
  are counted on your workspace's clock, not your computer's. The line at the bottom of the page says which time zone that is.

Choose **Clear filters** to see everything again.

## Save the list as a file

Choose **Export CSV** at the top. The file has the lines your filters show, newest first, up to 5,000. For more, pick
fewer days and export again.

## What Trik records

| Group | Examples |
|---|---|
| **Workspace** | The workspace was created; its time zone or currency changed. |
| **Team** | Someone was invited, joined, was removed or left; a role changed; an invitation was withdrawn. |
| **Roles** | A custom role was created, changed or deleted. |
| **Customers** | A customer was changed, blocked, flagged or merged; customers were imported or exported; a segment or a deal changed. |
| **Orders** | Orders confirmed, cancelled, reminded or sent to the call queue in bulk; an orders spreadsheet requested or downloaded. |
| **Campaigns** | A campaign was created, scheduled, started, finished, cancelled or failed. |
| **Privacy** | A privacy request arrived; a customer's data was exported, downloaded or erased. |
| **Stores**, **WhatsApp**, **Inbox**, **Teams and hours**, **Shipping**, **Payments**, **Billing** and the other areas | Their settings changed: a store connected, a number added, a rule edited. |
| **Support access** | Trik support asked to see the workspace; you allowed it or revoked it. |

Single orders have their own history on the order page (**Orders** › an order › **Timeline**).

## Common problems

### "Nothing matches these filters"

Widen the days, or choose **Anyone** and **Anything**. A person who left the team is no longer in the **Person**
list: clear that filter and look by action instead.

### "The last day is before the first one."

**To day (included)** must be the same day as **From day** or after it.

### "You can't see the audit log"

Your role doesn't include it. Ask an owner.

### A line shows an action in English letters, like `member.something`

Trik recorded a new kind of change that this version of the app has no name for yet. The line is still correct.

## Related guides

- [Team and roles](./team-and-roles.md)
- [Workspace settings](./workspace-settings.md)
- [Privacy requests](./privacy-requests.md)
