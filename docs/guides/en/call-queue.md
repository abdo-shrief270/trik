---
title: The call queue
description: Take the next customer to call, dial with one tap, and record how the call went, without two people calling the same customer.
order: 6.5
updated: 2026-12-26
---

# The call queue

## What it's for

Some orders need a person on the phone: the customer didn't answer the WhatsApp message, the refusal risk is high, the
number isn't on WhatsApp, no message could be sent, the deposit wasn't paid, or the customer wrote a message instead of tapping a button. The
**Call queue** collects all of them in one list, ordered so the most urgent call comes first: the order's value, its
refusal risk, how long it has waited, and a call-back you promised at a set time.

One person holds a call at a time. While you hold it, nobody else can take it, dial it or record its result, so two
people never call the same customer.

Who can use it: the **Agent**, **Confirmation agent** and **Supervisor** roles, owners and admins (the
**Work the call queue** permission). Owners, admins and supervisors choose how it works in
**Settings** › **Confirmation**.

The call queue shows if it is on for your workspace. Until it is on, the **Call queue** button doesn't show on the board and
orders that need a person stay in the **Needs a call** tab of the [confirmation board](./confirmation-board.md), as
before.

## Take the next call

1. Open **Confirmations** (on a phone, the **Confirm** tab), then **Call queue** at the top of the board.
2. Tap **Next call**. Trik gives you the most urgent call that is due and nobody holds.
3. **Your call** shows the customer, the number, the order number, why the order needs a call, the refusal risk, the
   governorate and the amount to collect. The order itself (items, address, deposit, note) opens beside it; on a smaller
   screen, use the **Order** button at the top.

To call a particular customer instead, tap **Take** next to them in the list. You hold one call at a time, so finish it
or give it back before you take another.

To work on one kind of call, choose a reason under **Why they need a call** in the side panel (on a phone, the button at
the top). Each reason shows how many calls it has. Choose it again to see the whole queue.

## Call the customer

Tap **Call** (on a phone it stays at the bottom of the screen). Your phone opens its dialler with the number. The
number is handed out only to the person holding the call.

If your role can't see customers' phone numbers, the list shows them hidden (for example +2010••••5678). Tapping
**Call** still dials the real number on your phone, and Trik records in the **Audit log** that you dialled it. You can
dial up to 30 numbers in 10 minutes.

## Record how the call went

Under **How did it go?**, choose one result. On a computer, keys **1** to **6** choose them in this order:

| Result | What happens |
|---|---|
| **Confirmed** | The order is confirmed (or, if it waits for a deposit, it stays until the deposit arrives). |
| **No answer** | The call goes back to the queue and comes back after the time set in **Try again after**. After the last try it closes as **Unreachable**; the order stays in **Needs a call** for you to decide. |
| **Call back later** | Fill in **Call back at** first (within 14 days, in your shop's time). The call comes back then, at the top of the queue. |
| **Wrong number** | The call closes. Fix the number on the order or cancel it. |
| **Cancelled** | The order is cancelled. |
| **Never ordered** | The order is cancelled as a fake order. |

The keys for **Cancelled** and **Never ordered** ask you to confirm first; the buttons don't, and a cancelled order
can't be brought back.

Add a **Note** before you choose the result if your team needs to know something: it goes on the order's timeline. To
leave a call without a result, tap **Give back to the queue**.

A call you hold for 10 minutes without dialling or recording a result goes back to the queue by itself.

## Choose how the queue works

**Settings** › **Confirmation**, in the **Call queue** card at the end of the page:

- **Try again after**: how long a **No answer** call waits before it comes back (30 minutes until you change it).
- **Tries before "unreachable"**: how many unanswered calls before the call closes (3 until you change it).
- **Worked by**: one team (from **Settings** › **Teams and hours**), or **Anyone who may call**. When a team is
  chosen, only its members (and the people who manage the confirmation rules) see the queue.

Calls follow your working hours: a call that becomes due while you are closed waits for the next opening time.

## What each status means

| Label | What it means |
|---|---|
| **Due now** | Calls waiting now. |
| **All open** | Every call not closed, including call-backs set for later and calls outside working hours. |
| **Mine** | The call you hold. |
| **Yours** | You hold this call. |
| **Taken** | Someone else holds this call. |
| **Unreachable** | No answer after the last try. |

## Common problems

### "Someone else is calling this customer."

Another person took the call a moment before you. Tap **Next call** for another one.

### "Take this call first: someone else holds it, or nobody does."

You no longer hold the call (it went back to the queue after 10 minutes, or someone else took it). Take it again.

### "The call queue is worked by another team. Ask an owner to add you to it."

**Worked by** names a team you are not in. Ask an owner or admin to add you to the team.

### "Too many numbers dialled in a short time. Wait a few minutes."

You dialled 30 numbers in 10 minutes. Wait a few minutes and try again.

## Related guides

- [The confirmation board](./confirmation-board.md)
- [Confirmation rules](./confirmation-rules.md)
- [Refusal risk](./refusal-risk.md)
- [Team and working hours](./team-and-hours.md)
