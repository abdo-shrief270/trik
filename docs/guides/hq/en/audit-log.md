---
title: Audit log
description: Read and filter the record of every staff request and action in Trik HQ.
order: 10
updated: 2026-12-14
---

# Audit log

## What it's for

**Audit log** holds every admin request and action, newest first: who, what, on whom and from where. Nobody can edit or
delete it; entries older than 24 months are dropped. Owner and admin can read the whole log.

Support staff can't read the whole log. They see one user's security changes on that user's page (**Security
history**, see [Users](./users.md)).

Each seller workspace also has its own audit log (team changes, support access grants). Staff see its events on the
workspace's **Timeline**.

## Read the log

Each row shows **When**, **Who** (the staff member, or **System**), **What** (the action), **From** (the IP address
the request came from) and, where there is one, the **Target** (a user or a workspace) and **Details**: the reason, and a short summary such as
**From {from} to {to}**, **Identity checks:** or **Role:**.

Select a target to open that user's or workspace's page.

## Filter by action

1. Type an action in **Action**, for example `session.started`, `request` or `staff.granted`.
2. Select **Filter**.

Common actions:

| Action | What happened |
|---|---|
| `request` | A staff member opened a page or called the API (reads included) |
| `flags.changed` | A feature was turned on or off for a workspace |
| `limit.changed` | A limit was changed |
| `user.password_reset`, `user.email_changed`, `user.two_factor_reset`, `user.sessions_revoked` | Security changes on a user |
| `user.suspended`, `user.reactivated`, `user.verification_resent` | Account actions on a user |
| `workspace.deletion_requested`, `workspace.deletion_approved`, `workspace.deletion_cancelled`, `workspace.deleted` | A workspace deletion |

## Filter by target

From a user's page, select **All in the audit log** or a date under **Recent security changes**. The log opens
**Filtered by** that user. Select **Clear the target filter** to see everything again.

## Common problems

### "Nothing matches this filter."

Check the spelling of the action: it must match exactly. Or clear the filter.

### I can't open **Audit log**

Your role doesn't include it. Support staff use **Security history** on the user's page.

## Related guides

- [Users](./users.md)
- [Deletions and privacy](./deletions-and-privacy.md)
- [Overview and staff roles](./overview.md)
