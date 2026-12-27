---
title: Support desk
description: Answer sellers' requests in the support desk, use saved replies, keep internal notes, and triage and assign tickets.
order: 4
updated: 2026-12-23
---

# Support desk

## What it's for

**Support desk** holds sellers' requests to Trik support. A seller opens one from the app's help menu; it arrives
here as a ticket with the app's context (the page they were on, the error reference). Reply in the seller's language;
notes stay internal.

The desk shows the seller's own messages and their account's metadata, never their customers' data.

Who can do what:

- See the queue and tickets: owner, admin, support, engineer.
- Reply, add internal notes, set status, priority and reason tag, take a ticket: owner, admin, support.
- Write and change saved replies: owner, admin, support.
- Assign a ticket to someone else, remove a saved reply: owner and admin.

Requests come from the app only for now. The WhatsApp channel (Trik's support number) is not connected yet.

## Work the queue

1. Open **Support desk**. It opens on **Open**.
2. Pick a view: **Mine** (assigned to you), **Unassigned** (waiting for someone to take them), **Open** or **All**. Narrow
   it with the **Status** and **Priority** filters.
3. To find a ticket, search by subject, seller email, workspace or `#number`.
4. Select a ticket. On a computer the list stays beside it.

The list has the latest activity first. A new ticket or an answer shows at once, in the list and in the ticket. Start with **Unassigned**: filter **Priority** by
**Urgent**, then **High**.

## Answer a ticket

1. Read the conversation. Under the first message is what the app sent with it: the page, the version, the last error.
2. Look at **Seller**, beside the ticket: whether the user is verified, has two-step sign-in, is suspended, which
   workspace the ticket is about, and how many tickets they have sent. Select **Open the account** or **Open the
   workspace** to check further.
3. Choose **Reply** and write to the seller, or start from a saved reply. Select **Send reply** (or press Ctrl Enter).
4. When it is fixed, select **Mark solved** at the top.

The seller sees your reply in the app and gets an email (the email has a link, not your text). The seller sees your
first name only, never your email. Replying moves the ticket to **Waiting on seller**, and if nobody owns it, it
becomes yours. When the seller answers, the ticket opens again.

## Use saved replies

A saved reply is a text the whole desk shares.

1. In the reply box, select **Saved replies** and pick one. Its text goes into the box.
2. Read it and change what needs changing. Nothing is sent until you select **Send reply**.

To write one, select **Saved replies** › **Edit saved replies** › **New saved reply**. Give it a **Title**, a **Language**
(or **Any language**) and the **Text**, then select **Save**. The pen changes one. The bin removes it for everyone
(owner and admin). Never put a seller's details in a saved reply.

## Ask for support access from the ticket

If you need the seller's consent, select **Request access** under **Trik support access** beside the ticket. It is the
same form as on the workspace page (see [Workspaces](./workspaces.md)). The request shows in the ticket's history. Send
the link to the seller yourself: paste it in your reply.

## Add an internal note

1. Choose **Internal note**.
2. Write who called, what you checked, what was promised.
3. Select **Add note**.

Notes are never sent to the seller. They are kept as they are: a correction is a new note.

## Triage and assign

In **Triage**, beside the ticket. Status, priority and assignee are saved as soon as you choose:

1. Set **Status**: **New**, **Open**, **Waiting on seller**, **Solved** or **Closed**.
2. Set **Priority**: **Low**, **Normal**, **High** or **Urgent**.
3. Type a **Reason tag** (for example `confirmation`, `store-sync`, `templates`) and select **Save**.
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
| **Closed** | **Closed** | Finished. Nobody can write in it. The seller opens a new request; you change the status to write again |

## Common problems

### I need to see the seller's orders or messages

The desk never shows customer data. Ask the seller for support access from the workspace page (see
[Workspaces](./workspaces.md)). Until support sessions exist, ask the seller for screenshots without customer
details, or reproduce the problem in the [System Lab](./system-lab.md).

### The problem is a failing number or store

Open the workspace's **Channels and stores** tab and select **Diagnose**. Check [Health and
alerts](./health-and-alerts.md) for a platform-wide problem before answering.

### Many sellers report the same thing

It is probably an incident. Tell an admin or engineer, publish it on the [Status page](./status-page.md), and add an
[announcement](./announcements-and-maintenance.md) if sellers need to know.

### I can't reply

Engineers can read the desk but not reply. Ask support or an admin.

## Related guides

- [Workspaces](./workspaces.md)
- [Users](./users.md)
- [Status page](./status-page.md)
