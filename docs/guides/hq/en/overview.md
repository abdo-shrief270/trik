---
title: Overview and staff roles
description: How to sign in to Trik HQ, find your way around, and what each staff role may do.
order: 1
updated: 2026-12-14
---

# Overview and staff roles

## What it's for

Trik HQ is the one place that sees across every seller's workspace. Use it to answer sellers, check an account, keep
the platform healthy and test changes safely. Treat your access like access to the production database.

- Everything you open or change here is recorded in the audit log, reads included.
- You see account metadata: names of workspaces, members, counts, statuses and error codes. You never see customers'
  messages, names, phones or addresses.
- What you see in the menu depends on your staff role.

## Sign in

You need a Trik account with two-step sign-in turned on, and an owner must have granted you a staff role (see
[Staff](./staff.md)).

1. Open trikhq.cloud. Cloudflare's sign-in page comes first: sign in with the email the owner added to Cloudflare Access.
2. On **Trik admin**, enter **Email**, **Password** and **Code from your authenticator app**.
3. Select **Sign in**.

Your session ends after 30 minutes without activity, and after 8 hours at most. To leave, select **Sign out** at the
bottom of the menu.

## Confirm it's you (step-up)

Sensitive actions (suspending, changing features or limits, deleting, maintenance, retrying failed jobs and similar)
need a code from the last 10 minutes. When you need one, the **Confirm it's you** dialog opens:

1. Open your authenticator app.
2. Type the current code in **Code from your authenticator app**.
3. Select **Confirm**. The action continues.

Signing in counts as a fresh code for 10 minutes.

## Find your way around

The menu (on a phone: **Open the menu**) has three groups. You only see the items your role allows.

| Group | Items |
|---|---|
| **Support** | **Overview**, **Desk**, **Workspaces**, **Users** |
| **Platform** | **Health**, **Operations**, **Status page**, **Announcements**, **System Lab** |
| **Governance** | **Deletions**, **Audit log**, **Staff** |

The red **Staff** badge at the top reminds you that you are in the staff area.

## Read the overview

**Overview** shows Trik at a glance for the last 14 days. System Lab workspaces are left out.

- **Sign-ups (14 days)**, **Active workspaces (7 days)**, **Numbers · stores connected**, **Send failures (24 h)**.
- **Orders per day** and **Confirmations per day** (days are Cairo days). In the confirmations chart, green means
  confirmed, amber means needs a call, grey means cancelled. Select **Show as a table** to read the numbers.
- **Messages (24 h)**: **Sent**, **Received**, **Failed**, and **Top failure codes (24 h)** (Meta's error codes).
- **System**: **Webhook backlog** and **Failed jobs (24 h)**. Open [Health](./health-and-alerts.md) for details.
- The numbers are **Updated every 5 minutes.**

Under **Your access**, select **Show my permissions** to see exactly what your role allows.

## Staff roles and permissions

There are five roles. The **Owner** has every permission. The table uses the permission names you see under
**Show my permissions**.

| Permission | Owner | Admin | Support | Engineer | Finance |
|---|---|---|---|---|---|
| See the help desk queue and tickets | Yes | Yes | Yes | Yes | No |
| Reply to sellers, add notes and triage tickets | Yes | Yes | Yes | No | No |
| Assign tickets to other staff | Yes | Yes | No | No | No |
| See workspaces and the overview numbers | Yes | Yes | Yes | Yes | Yes |
| See user accounts | Yes | Yes | Yes | Yes | Yes |
| See one user's security history | Yes | Yes | Yes | No | No |
| See a workspace's send and webhook diagnostics | Yes | Yes | Yes | Yes | No |
| Read and write internal notes | Yes | Yes | Yes | Yes | No |
| Ask a seller for support access | Yes | No | Yes | No | No |
| Open a workspace without the seller's consent in an emergency | Yes | No | No | No | No |
| End sessions, resend verification, reset two-step sign-in, change an email, disconnect numbers and stores | Yes | Yes | No | No | No |
| Suspend and reactivate workspaces and users | Yes | Yes | No | No | No |
| Turn features on or off for a workspace | Yes | Yes | No | No | No |
| Set a limit above its ceiling | Yes | No | No | No | No |
| Health, operations, the status page, announcements, maintenance mode and webhook replay | Yes | Yes | No | Yes | No |
| Run System Lab scenarios | Yes | Yes | No | Yes | No |
| Request a workspace deletion | Yes | Yes | No | No | No |
| Approve another staff member's deletion request | Yes | No | No | No | No |
| Read the whole audit log | Yes | Yes | No | No | No |
| See the staff list | Yes | Yes | No | No | No |
| Add staff and change their roles | Yes | No | No | No | No |
| Manage billing | Yes | No | No | No | Yes |

Notes:

- Opening a workspace with the seller's consent (support sessions) and the emergency access are not built yet. Today,
  support access only records the seller's consent (see [Workspaces](./workspaces.md)).
- Adding staff and changing roles happens on the server, not in Trik HQ (see [Staff](./staff.md)).
- There is no billing page in Trik HQ yet.
- Nobody can act on their own account, and only the owner can act on another staff member's account.

## Common problems

### Cloudflare doesn't let me in

Your email is not in the Cloudflare Access policy. Ask the owner to add it. Both the Access policy and a staff role
are needed.

### "Those details aren't right."

The email, password or code is wrong. Check the time on your phone (codes depend on it) and use a fresh code. After
5 failed tries in 15 minutes you see **Too many tries. Wait a few minutes.**

### A menu item is missing

Your role doesn't include that permission. Check **Show my permissions** on **Overview**, and ask the owner if you
need more access.

### The step-up dialog keeps coming back

The code was wrong or too old. Wait for a new code in your authenticator app and enter it before it changes.

## Related guides

- [Staff](./staff.md)
- [Workspaces](./workspaces.md)
- [Audit log](./audit-log.md)
- [Runbook: staff and the admin area](../../../runbooks/admin.md)
