---
title: Workspaces
description: Find a seller's workspace, read its page, and suspend it, change its features or limits, ask for support access or disconnect a number or store.
order: 2
updated: 2026-12-14
---

# Workspaces

## What it's for

**Workspaces** lists every seller workspace, newest first, with metadata only: no customer messages or data. A
workspace's page tells you how far the seller got with setup, how their numbers and stores are doing, and lets
admins act on the account.

Who can do what:

- Every staff role can see workspaces.
- Diagnostics: owner, admin, support, engineer.
- Suspend, reactivate, disconnect, features and limits: owner and admin.
- Ask for support access: owner and support.

Every action asks for a **Reason** (at least 3 characters), needs a fresh code (see
[Overview and staff roles](./overview.md)) and is written to the audit log.

## Find a workspace

1. Open **Workspaces**.
2. In **Search**, type the name, the id, a member's email, or the digits of a WhatsApp number.
3. To see test workspaces too, tick **Include System Lab workspaces**. They carry a **LAB** badge.
4. Select the workspace's name to open its page.

The list shows **Owner**, **Connected** (numbers and stores), **Orders (30 d)** and **Last activity**.

## Read the workspace page

The header shows the organization, when the workspace was created, its slug and id, and badges such as **Suspended**
or **LAB**. The page has three tabs.

### Summary

- **Trik support access**: whether the seller has let support in (see below).
- **Internal notes**: staff-only notes about this workspace.
- **Setup**: **Email confirmed**, **WhatsApp number connected**, **Store connected**, **Confirmation turned on**,
  **Team invited**.
- **Orders**: **Total**, **30 days** and **COD**, with the confirmation results of the last 30 days.
- **Inbox and confirmation**: open conversations, the last message, and whether confirmation is on and with which
  template.
- **WhatsApp numbers**: each number with **Status**, **Connected**, **Last message**, **Sent (24 h)** with failures and
  Meta codes, and **Backlog**.
- **Stores**: each store with **Status**, **Last webhook**, **Backfill** and **Problems (7 d)**.
- **Features**, **Members** (a **no 2FA** badge means the member has no two-step sign-in) and **Limits**.

### Timeline

**Timeline** lists what happened, newest first, in Cairo time: the workspace created, numbers and stores connected,
the first order and first confirmation, daily problems (failed messages, failed confirmations, store webhook
problems), team changes, privacy requests and staff actions with their reason.

### Diagnostics

**Diagnostics** shows, per number, the last sends with their status, template and **Meta code**; per store, the last
problem deliveries; and failed or escalated confirmations of the last 30 days. Recipients are masked and message text
is never shown. Number quality and template review status live at the provider (360dialog or Meta), not in Trik.

## Suspend or reactivate a workspace

Suspending stops everything going out: its pages answer "suspended", nothing is sent from it, and its confirmations
wait. Incoming messages are still kept. The seller sees a banner telling them to contact Trik support.

1. On the workspace page, select **Suspend workspace**.
2. Enter the **Reason** (the ticket or what happened).
3. Type the workspace's name in **Type {name} to confirm** (the field shows the name).
4. Select **Suspend workspace**, then enter your code.

To undo it, select **Reactivate workspace**, enter a reason and confirm. Waiting confirmations continue. A workspace
scheduled for deletion can't be reactivated from here: cancel the deletion first (see
[Deletions and privacy](./deletions-and-privacy.md)).

## Turn a feature on or off

Features such as `commerce` (store connectors), `risk` (refusal risk) and `campaigns` are off for most workspaces by
default. Turn them on per pilot workspace here.

1. In **Features**, find the feature. The line shows **On** or **Off** and where it comes from: **set here**,
   **System Lab (all on)** or **server default**.
2. Select **Turn on** or **Turn off**. To remove your override, select **Use default**.
3. Enter the **Reason** (for example "pilot week 1") and select **Apply**, then enter your code.

The change applies at once for the seller.

## Change a limit

**Limits** shows the limits of **This workspace** (**Open invitations**, **Broadcast messages a day**) and of its
organization (**Workspaces**, shared by every workspace in the organization). Each line shows the value, whether it is
**Override** or **Default**, and the default and ceiling.

1. Select **Change** on the limit.
2. Enter the **New value**: a whole number from 0 (turns it off) to 1,000,000.
3. Enter the **Reason** and select **Save**, then enter your code.
4. To go back to the platform default, select **Reset to default ({d})** (the button shows the default value).

Lowering a limit removes nothing the account already has, and the seller is not emailed. Only the owner can set a value
above the ceiling; the line then shows **above ceiling** and the audit log records it. Without the right permission,
the card is read only.

## Ask the seller for support access

Support access is the seller's consent for Trik support to look into their workspace. Today it records consent only:
the tools that would let you open the workspace with it (support sessions) are not built yet. Until then, you work
from metadata and what the seller tells you.

1. In **Trik support access**, select **Request access**.
2. Choose **For how long** (**One hour**, **24 hours** or **7 days**) and **What support may do** (**View only** or
   **View and act**).
3. Write the **Message to the seller**, which they see on their screen (for example "To fix ticket #2291"), and the
   **Reason**.
4. Select **Create the link**, then **Copy link**, and send it to the seller on WhatsApp or by email.

The link works once, for 48 hours. It opens the seller's grant screen, filled in; the seller decides. The card then
shows the active grant and when it ends. Only the seller's owners and admins can grant or revoke access, and every
grant is in the workspace's own audit log.

## Disconnect a number or a store

Use this when a seller asks for it and can't do it themselves, or to stop damage (for example a number sending in a
loop).

1. In **WhatsApp numbers** or **Stores**, select **Disconnect** on the line.
2. Read the warning: for a number, sending and receiving stop at once and its credentials are wiped (conversations
   stay); for a store, its token is dropped and its webhooks stop.
3. Enter the **Reason** and confirm with your code.

The seller can connect it again from their app.

## Replay parked webhooks

After fixing the cause of a webhook problem, select **Replay parked webhooks** in the header (owner, admin, engineer).
Deliveries that gave up after 5 attempts are tried again. Processed ones are never replayed. See
[Health and alerts](./health-and-alerts.md).

## What each status means

| Label | Meaning |
|---|---|
| **Suspended** | Staff suspended the workspace: nothing is sent, confirmations wait, incoming messages are kept |
| **LAB** | A System Lab workspace: never calls WhatsApp, Shopify or EasyOrders, left out of every metric |
| **No access** | The seller hasn't let support in: you see account details only |
| **View only** / **View and act** | The seller granted support access in that mode, until the time shown |
| **set here** | A staff member set this feature for this workspace |
| **server default** | The feature follows the platform default |
| **System Lab (all on)** | Every feature is on in lab workspaces |
| **Override** / **Default** | A limit set for this account, or the platform default |

## Common problems

### The seller says nothing is sending

Open **Diagnostics** and read the **Meta code** of the last sends. Check **Features** and whether the workspace is
**Suspended**. Check **Health** for a queue that is falling behind.

### Orders from the store stopped arriving

Look at **Stores**: **Last webhook** and **Problems (7 d)**. A store **Status** other than active means it was
disconnected or uninstalled; the seller connects it again in the app (**Settings**, then **Stores**).

### I can't change a limit above the ceiling

Only the owner can. Choose the ceiling or less, or ask the owner.

## Related guides

- [Users](./users.md)
- [Support desk](./support-desk.md)
- [Deletions and privacy](./deletions-and-privacy.md)
- [System Lab](./system-lab.md)
- [Billing and codes](./billing.md)
