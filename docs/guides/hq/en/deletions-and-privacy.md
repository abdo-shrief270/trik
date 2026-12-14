---
title: Deletions and privacy
description: Delete a workspace with two people and a 24-hour delay, and know what staff may and may not see.
order: 9
updated: 2026-12-14
---

# Deletions and privacy

## What it's for

Deleting a workspace is the one action in Trik HQ that can't be undone. It takes two people: one asks, an owner
approves, and it runs 24 hours later unless cancelled. **Deletions** lists every request.

This page also sums up the privacy rules every staff member works under.

Who can do what:

- Request a deletion and cancel one: owner and admin.
- Approve a deletion: the owner only, and never their own request.

## Request a deletion

Only when the seller asked for it in writing (a ticket), or for a legal or security reason the owner agreed to.

1. Open the workspace and select **Delete workspace**.
2. Enter the **Reason** (the ticket, or what happened).
3. Type the workspace's name in **Type {name} to confirm**.
4. Select **Delete workspace** and enter your code.

Nothing changes for the seller yet. Trik's owner staff are emailed, and the workspace page shows **Deletion requested
by {by}, waiting for an owner.**

## Approve a deletion (owner)

1. Open **Deletions**, tab **Open**.
2. Read the request: who asked, when, and the reason.
3. Select **Approve deletion**, enter a reason and your code.

The workspace is suspended now. Its owners are emailed the date. 24 hours later it is deleted, with all its
conversations, orders and contacts. If you asked for it yourself, you see **You asked for this: another owner has to
approve it.**

## Cancel a deletion

Any time before it runs:

1. Open **Deletions**, find the request and select **Cancel deletion**.
2. Enter the **Reason** and your code.

The suspension the deletion added is lifted. A suspension that was there before stays.

## What happens when it runs

- The workspace and everything in it is deleted in one step.
- Users stay: they may be members of other workspaces.
- The audit log and the deletion request stay as the record.
- The seller and Trik's owners are emailed.
- Backups age the data out within about 5 weeks, as the privacy policy says.

## Privacy rules for staff

- Metadata only. Trik HQ shows account metadata: workspace and member names, emails, counts, statuses and error
  codes. It never shows message text, customers' names, phones or addresses, credentials or tokens. Recipients in
  diagnostics are masked, and sessions show networks only, never full IP addresses.
- Content needs consent. Looking at a seller's customers' data needs the seller's support access grant. The
  support sessions that use it are not built yet. Never ask a seller to send you customer data in a ticket.
- Emergency access without consent is planned for legal or security emergencies only. It is not built yet.
- Internal notes are for staff only and never reach sellers. Write facts, not opinions about people.
- Customers' privacy requests (access or erasure from a seller's customer) are handled by the seller in the
  seller app (**Settings**, then **Privacy requests**), and by Shopify's privacy webhooks. Trik HQ shows them on the
  workspace's **Timeline** (**Privacy request received**, **Customer data exported**, **Customer data erased**), not
  their content.
- Testing never uses a real seller's workspace or real customer data. Use the [System Lab](./system-lab.md).
- Everything is recorded. Every request you make in Trik HQ, reads included, is in the [audit log](./audit-log.md).

## What each status means

| Status | Meaning |
|---|---|
| **Waiting for approval** | Requested; an owner has to approve it |
| **Scheduled** | Approved: the workspace is suspended and will be deleted at the time shown under **Deletes** |
| **Cancelled** | Stopped before it ran |
| **Deleted** | The workspace is gone |

## Common problems

### There is no **Approve deletion** button

Only the owner approves, and never their own request. With one owner on the staff, an admin asks and the owner
approves.

### The seller changed their mind

Cancel the deletion before it runs. After it runs, nothing can bring the workspace back.

### I can't reactivate a workspace scheduled for deletion

Cancel the deletion first; that lifts the suspension it added.

## Related guides

- [Workspaces](./workspaces.md)
- [Audit log](./audit-log.md)
- [Overview and staff roles](./overview.md)
