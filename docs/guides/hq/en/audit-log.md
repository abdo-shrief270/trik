---
title: Audit log
description: Read, filter and export the record of every staff request and action in Trik HQ.
order: 10
updated: 2026-12-23
---

# Audit log

## What it's for

**Audit log** holds every admin request and action, newest first: who, what, on whom and from where. Nobody can edit or
delete it; entries older than 24 months are dropped. Owner and admin can read the whole log. **Health** and **Operations** read again by
themselves while they are open, so an open page is one entry every 15 minutes.

Support staff can't read the whole log. They see one user's security changes on that user's page (**Security
history**, see [Users](./users.md)).

Each seller workspace also has its own audit log (team changes, support access grants). Staff see its events on the
workspace's **Audit** tab.

## Read the log

Each row shows **When** (Cairo time), **Who** (the staff member, or **System**), **What** (the action), the **Target** (a
workspace, a user, a feature and so on), **Details** (what changed, and the reason) and **From** (the network, never the
full IP address).

Select a row to open it beside the list. There you also see:

- **Step-up**: whether a fresh code was asked for;
- **Around it**: what the same person did, or what happened to the same target, just before and after;
- **Filter by this workspace**, when the event belongs to one.

Select a target to open its page.

## Filter the log

The log opens on actions only. The filters at the top work together, and they stay in the address, so you can share a
filtered log with a colleague who may open it.

| Filter | What it does |
|---|---|
| **Action** | One action, spelled exactly, such as `staff.granted`. Press Enter |
| **Who** | One staff member |
| **Target** | One kind of target, such as **Workspace**, **User** or **Feature** |
| **Period** | The **Last 24 hours**, 7, 30 or 90 days |
| **Needed step-up** | Only what asked for a fresh code |
| **Page views too** | Also every page a staff member opened. The action is `request` |

Common actions:

| Action | What happened |
|---|---|
| `request` | A staff member opened a page or called the API. Turn on **Page views too** to see these |
| `flags.changed` | A workspace's override for a feature was set or removed |
| `features.*` | A feature changed for the whole app: its rule, a pause, a roll back, an emergency off |
| `limit.changed` | A limit was changed |
| `user.password_reset`, `user.email_changed`, `user.two_factor_reset`, `user.sessions_revoked` | Security changes on a user |
| `user.suspended`, `user.reactivated`, `user.unlocked`, `user.verification_resent` | Account actions on a user |
| `workspace.deletion_requested`, `workspace.deletion_approved`, `workspace.deletion_cancelled`, `workspace.deleted` | A workspace deletion |
| `audit.exported` | Someone exported the log |

## See one user or one workspace

- On a user's page, select **All in the audit log**, or a date under **Recent security changes**. The log opens filtered
  to that user. To see everything again, remove the filter chip.
- On a workspace's page, open the **Audit** tab. It mixes what Trik staff did with what the seller's team did.
- On a feature's page, **All in the audit log** opens that feature's changes.

## Export the log

1. Set the filters.
2. Select **Export**, and enter your code if it is asked for.

You get a CSV file with the same filters. Without a period it covers the last 30 days, and it holds
10,000 rows at most. The export itself is written to the log.

## Common problems

### "Nothing matches this filter."

Check the spelling of the action: it must match exactly. For `request`, turn on **Page views too**. Or select **Clear the
filter**.

### "The export needs a fresh code. Nothing was downloaded."

The code was cancelled or wrong. Select **Export** again.

### I can't open **Audit log**

Your role doesn't include it. Support staff use **Security history** on the user's page.

## Related guides

- [Users](./users.md)
- [Deletions and privacy](./deletions-and-privacy.md)
- [Overview and staff roles](./overview.md)
