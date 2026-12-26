---
title: Overview and staff roles
description: How to sign in to Trik HQ, find your way around, and what each staff role may do.
order: 1
updated: 2026-12-26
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
2. On **Sign in to Trik HQ**, enter your **Email** and **Password**, and select **Continue**.
3. Type the 6 digits of the **Code from your authenticator app**. It signs you in as soon as the last digit is in.

To fix the email or the password, select **Change** above the code. Nothing is checked before the code: a wrong password
and a wrong code give the same answer, and you start again with the password.

Your session ends after 30 minutes without activity, and after 8 hours at most. To leave, open the account menu (your
picture at the bottom of the icons; on a phone, at the top) and select **Sign out**.

## Confirm it's you (step-up)

Sensitive actions (suspending, changing features or limits, deleting, maintenance, retrying failed jobs and similar)
need a code from the last 10 minutes. When yours is older, the action's own dialog has a **Confirm it's you** part under
the reason: type the current code from your authenticator app there. Some actions, such as **Publish** or a limit's
**Save**, open **Confirm it's you** on its own instead: type the code and select **Confirm**. The action continues.

Signing in counts as a fresh code for 10 minutes.

## Find your way around

The icons at the side open the pages staff use most. The panel beside them is the whole menu, in four groups (on a
tablet or a phone: **Open the menu**). You only see the items your role allows.

| Group | Items |
|---|---|
| **Customers** | **Overview**, **Workspaces**, **Users**, **Support desk**, **Deletions** |
| **System** | **Health**, **Features**, **Releases**, **Operations**, **Status page**, **Message lab** |
| **Money** | **Plans**, **Coupons** |
| **Company** | **Announcements**, **Reels and posts**, **Staff**, **Audit log** |

The red **Staff** badge at the top reminds you that you are in the staff area. The numbers in the menu count
workspaces, open tickets, open alerts, features and scheduled releases.

### Find anything with Ctrl K

Press Ctrl K (Cmd K on a Mac), or select the search box at the top of the menu. Type:

- a page's name, to open it;
- a workspace's name, id, member's email or number digits, or a user's name, email or id, to open that workspace or user;
- an action, such as changing the language or the theme.

It finds account details only, never customers or messages.

## Read the overview

**Overview** shows Trik at a glance for the **Last 7 days**, 14 or 30: choose the **Period** at the top. System Lab
workspaces are left out.

- The strip at the top says whether an alert is open (owner, admin, engineer). **Open Health** shows it.
- **New sign-ups**, **Active workspaces, 7 days**, **Numbers · stores** and **Failed messages, 24 hours**.
- **Orders per day** and **Confirmations per day** (days are Cairo days). In the confirmations chart, green means
  confirmed, amber means needs a call, grey means cancelled. Select **Show as a table** to read the numbers.
- **Workspaces that need a look**: the newest few with a reason, such as **Payment overdue**, **Number quality low**,
  **No number yet**, **No recent orders** or **Trial ending**. **All of them** opens the full list.
- **System**: **Webhook backlog**, **Failed jobs (24 h)** and **Last release**.
- **Messages (24 h)**: **Sent**, **Received**, **Failed**, and **Top failure codes (24 h)** (Meta's error codes).
- The numbers are **Updated every 5 minutes.**

## See what you may do

Open the account menu and select **Your access**. It lists every permission of your role, in plain words and with its
key. The same menu changes the language and the theme.

## Staff roles and permissions

There are five roles. The **Owner** has every permission. The table uses the permission names you see under **Your
access**. The **Staff** page shows the same table, read from the system itself.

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
| End sessions, unlock a sign-in, resend verification, reset two-step sign-in, change an email, disconnect numbers and stores, change limits | Yes | Yes | No | No | No |
| Suspend and reactivate workspaces and users | Yes | Yes | No | No | No |
| Turn features on or off, for a workspace or for everyone, and schedule releases | Yes | Yes | No | No | No |
| Set a limit above its ceiling | Yes | No | No | No | No |
| Health, operations, failed jobs, the status page, announcements, maintenance mode and webhook replay | Yes | Yes | No | Yes | No |
| Run System Lab scenarios | Yes | Yes | No | Yes | No |
| Request a workspace deletion | Yes | Yes | No | No | No |
| Approve another staff member's deletion request | Yes | No | No | No | No |
| Read the whole audit log | Yes | Yes | No | No | No |
| See the staff list | Yes | Yes | No | No | No |
| Add staff and change their roles | Yes | No | No | No | No |
| Manage billing: trials, credit and codes | Yes | No | No | No | Yes |
| Override the currency a workspace is billed in | Yes | No | No | No | No |
| Change plans: prices, bundles, limits and the features in each plan | Yes | No | No | No | No |

Notes:

- Opening a workspace with the seller's consent (support sessions) and the emergency access are not built yet. Today,
  support access only records the seller's consent (see [Workspaces](./workspaces.md)).
- Adding staff and changing roles happens on the server, not in Trik HQ (see [Staff](./staff.md)).
- Every role can look at **Features**, **Releases** and **Plans and features**. Changing them needs the permission above.
- Nobody can act on their own account, and only the owner can act on another staff member's account.

## Common problems

### Cloudflare doesn't let me in

Your email is not in the Cloudflare Access policy. Ask the owner to add it. Both the Access policy and a staff role
are needed.

### "Those details aren't right. Start again with your password."

The email, password or code is wrong. The page doesn't say which. Check the time on your phone (codes depend on it) and
use a fresh code. After 5 failed tries in 15 minutes you see **Too many tries. Wait a few minutes.**

### A menu item is missing

Your role doesn't include that permission. Check **Your access** in the account menu, and ask the owner if you need more.
A link to such a page answers "This page is not part of your role".

### I lost the phone with my authenticator app

Another owner resets your two-step sign-in. See the [admin runbook](../../../runbooks/admin.md).

### The step-up dialog keeps coming back

The code was wrong or too old. Wait for a new code in your authenticator app and enter it before it changes.

## Related guides

- [Staff](./staff.md)
- [Workspaces](./workspaces.md)
- [Features and releases](./features-and-releases.md)
- [Audit log](./audit-log.md)
- [Runbook: staff and the admin area](../../../runbooks/admin.md)
