---
title: Support desk
description: Answer sellers' requests in the Desk, keep internal notes, and triage and assign tickets.
order: 4
updated: 2026-12-14
---

# Support desk

## What it's for

**Desk** holds sellers' requests to Trik support. A seller opens one from the app (**Help** › **Contact support**); it arrives
here as a ticket with the app's context (the page they were on, the error reference). Reply in the seller's language;
notes stay internal.

The desk shows the seller's own messages and their account's metadata, never their customers' data.

Who can do what:

- See the queue and tickets: owner, admin, support, engineer.
- Reply, add internal notes, set status, priority and reason tag, take a ticket: owner, admin, support.
- Assign a ticket to someone else: owner and admin.

Requests come from the app only for now. The WhatsApp channel (Trik's support number) is not connected yet.

## Work the queue

1. Open **Desk**.
2. Pick a view: **Mine** (assigned to you), **Unassigned** (waiting for someone to take them), **Open** or **All**.
3. To find a ticket, search by subject, seller email, workspace or `#number`.
4. The list shows **Seller**, **Subject**, **Priority**, **Status**, **Assignee** and **Updated**. Select a ticket to
   open it.

Start with **Unassigned**, highest priority first.

## Answer a ticket

1. Read the **Conversation** and, under **From the app**, the context the app sent with it.
2. Look at the **Seller** panel: whether the user is verified, has two-step sign-in, is suspended, which workspace the
   ticket is about, and how many tickets they have sent. Select **Open the account →** or **Open the workspace →** to
   check further.
3. Choose **Reply** and write to the seller. Select **Send reply**.

The seller sees your reply in the app and gets an email (the email has a link, not your text). The seller sees your
first name only, never your email. Replying moves the ticket to **Waiting on seller**, and if nobody owns it, it
becomes yours. When the seller answers, the ticket opens again.

## Add an internal note

1. Choose **Internal note**.
2. Write who called, what you checked, what was promised.
3. Select **Add note**.

Notes are never sent to the seller. They are kept as they are: a correction is a new note.

## Triage and assign

In **Triage**:

1. Set **Status**: **New**, **Open**, **Waiting on seller**, **Solved** or **Closed**.
2. Set **Priority**: **Low**, **Normal**, **High** or **Urgent**.
3. Type a **Reason tag** (for example `confirmation`, `store-sync`, `templates`) and select **Save the reason tag**.
   Use the same short tags every time: they show which problems come back.
4. Admins and the owner choose the **Assignee**. Support staff select **Take this ticket** to take it themselves.

Every change is recorded on the ticket and in the audit log.

## What each status means

| Status | What the seller sees | Meaning |
|---|---|---|
| **New** | **Sent** | Nobody has answered yet |
| **Open** | **Open** | Someone is working on it |
| **Waiting on seller** | **Waiting for you** | We answered and wait for the seller. Their reply reopens it |
| **Solved** | **Solved** | Fixed. A reply from the seller reopens it |
| **Closed** | **Closed** | Finished. The seller can't reply to it any more: they open a new request |

## Common problems

### I need to see the seller's orders or messages

The desk never shows customer data. Ask the seller for support access from the workspace page (see
[Workspaces](./workspaces.md)). Until support sessions exist, ask the seller for screenshots without customer
details, or reproduce the problem in the [System Lab](./system-lab.md).

### The problem is a failing number or store

Open the workspace and read **Diagnostics**. Check [Health and alerts](./health-and-alerts.md) for a platform-wide
problem before answering.

### Many sellers report the same thing

It is probably an incident. Tell an admin or engineer, publish it on the [Status page](./status-page.md), and add an
[announcement](./announcements-and-maintenance.md) if sellers need to know.

### I can't reply

Engineers can read the desk but not reply. Ask support or an admin.

## Related guides

- [Workspaces](./workspaces.md)
- [Users](./users.md)
- [Status page](./status-page.md)
