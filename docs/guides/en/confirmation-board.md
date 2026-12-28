---
title: The confirmation board
description: Work through the orders waiting for confirmation, call the ones that need a person, confirm or cancel one or many at once.
order: 6
updated: 2026-12-27
---

# The confirmation board

## What it's for

The confirmation board shows every order on its way to confirmation, in five tabs. Open **Confirmations** in the menu
(on a phone, the **Confirm** tab at the bottom). Trik moves most orders by itself: it sends the WhatsApp message, the
reminders, and confirms or cancels when the customer taps a button. Your team only steps in for the orders that need a
person.

The board updates by itself while it is open. Owners, admins, supervisors, agents and confirmation agents confirm and
cancel here; marketers and read-only members can only look.

<a id="tabs"></a>

## The five tabs

| Tab | What is in it |
|---|---|
| **New** | Orders that just arrived and haven't had a message yet, that wait for a connected WhatsApp number, or that confirmation doesn't handle (confirmation off, prepaid, old orders). |
| **Awaiting customer** | Trik sent the confirmation message and waits for the customer's tap. |
| **Needs a call** | No answer after the reminders, the customer wants a change, the message couldn't be sent, or your risk line asks for a person. Work this tab every day. |
| **Trik'd** | Confirmed orders, ready to ship (and later: shipped, delivered, refused). |
| **Cancelled** | Cancelled orders, by the customer or by your team. |

The number next to each tab is how many orders it holds. **Needs a call** turns red when it isn't empty.

On a computer the tabs are in the side panel under **Queue**; on a phone they are at the top, above the list.

<a id="read-a-row"></a>

## Read a row

- **Order**: the order number and where it came from (**Chat**, **Shopify**, **EasyOrders**, **WooCommerce** or
  **Custom store**).
- **Customer**: the name, with the area and governorate.
- **Amount**: what to collect on delivery. **Prepaid** under the amount means nothing to collect.
- **Refusal risk**: the score and **High**, **Medium** or **Low** (if refusal risk is on for your workspace; see
  [Refusal risk](./refusal-risk.md)).
- **Step**: four small icons for WhatsApp, the reminder, the call and the SMS (green: done; blue: where it stands now;
  red: it didn't work), then where the order is, for example **Confirming**, **Address needs fixing**, or in
  **Needs a call** the reason: **No reply: call**, **Wants a change**, **Message failed: call**,
  **Not on WhatsApp: call**, **Your number is off: call** (no WhatsApp number of yours was connected).
- **Waiting**: how long it has been waiting. It turns amber after an hour and red after 6 hours.

Choose the order number (or the row) to open the order beside the list (on a phone it comes up from the bottom): the
change request, the deposit, the refusal risk, the address, **WhatsApp confirmation** and **Timeline**. **Order page**
opens everything about it.

On a computer, people who can see reports also get **Confirmation rate**, **Median time to confirm** and
**Confirmed on WhatsApp, no agent** above the list, for today or for the days you pick in
**Placed**. If deposits are on for your workspace, there is also **Deposits collected today**.

## Handle "Needs a call"

1. Open the **Needs a call** tab.
2. Start with the orders waiting the longest, or tick **High** under **Refusal risk** to start with the riskiest.
3. Call the customer (or write to them in the **Inbox** if the 24-hour window is open).
4. Then:
   - the customer agrees → **Confirm** on the row;
   - the customer refuses → open the order and choose **Cancel**, pick a reason in **Why is it cancelled?** and
     confirm with **Cancel the order**;
   - the address is incomplete → **Fix address**, which opens the order page (see [Orders](./orders.md)).

## Call from the call queue

If the call queue is on for your workspace, **Call queue** at the top of the board opens one list of every order that needs a
call, the most urgent first, with one-tap dialling and a result for each call. Two people never get the same customer.
See [The call queue](./call-queue.md).

## Held orders, deposits and checks

Some orders carry chips in the **Step** column and on the order page:

| Chip | What it means |
|---|---|
| **Held** | A risk action or a duplicate check stopped the order. Nothing is sent, and it can't be confirmed until an owner, admin or supervisor taps **Release the hold** on the order. |
| **Deposit due** | A deposit was asked for; the order can't be confirmed until it is recorded (**Mark received**) or waived. |
| **Deposit paid** | The deposit arrived; it is taken off the cash-on-delivery amount. |
| **Call first** | The refusal risk is high: a person calls instead of WhatsApp. |
| **Same phone, recent order** / **Same address, recent order** | Possibly a duplicate of an order placed shortly before. |
| **Sold without stock** | A teammate sold it from a chat knowing that something ran out. The order's history says what and who. |
| **Invalid number** / **Not on WhatsApp** | The number can't be reached on WhatsApp: call it. |

How each one is set up: [Confirmation rules](./confirmation-rules.md#risk-actions).

## Decide a change request from the board

An order whose customer asked for a change shows **Change requested** in the **Step** column. Choose
**Review the change**: the order opens with the **Change request** card, where you set the new items and choose
**Approve and notify** or **Reject**. The steps are in [Orders](./orders.md#change-requests). The same panel shows
**Shipping** (the courier, the tracking number and **Book shipment**) once the order is confirmed, and
**Resend confirmation** sends the confirmation message again while the customer has not answered.

## Confirm or cancel one order

- **Confirm** on the row confirms it straight away: the row shows **Trik'd** for a moment, then leaves the list.
- To cancel, open the order and choose **Cancel** (on a phone it is also in the menu on the row). Pick a reason in
  **Why is it cancelled?** (optional, but it feeds your confirmation report), add a note in **Reason (optional)** if
  useful (kept on the order for your team), then **Cancel the order**. **Keep the order** closes the window without
  cancelling.

An order whose address needs fixing can't be confirmed: the row shows **Fix address** instead of **Confirm**. An order
that is held or waits for its deposit shows **Open** instead.

To cancel an order that is already confirmed, tick it in the **Trik'd** tab and choose **Cancel orders** (below).

## Act on many orders at once

1. Tick the orders (or the box in the header to tick every order on the page; the bar also has **Select all** with their
   number).
2. A bar shows "N selected" with the actions the tab allows:
   - **Confirm**, with how many can be confirmed now. A line under the bar says which ones can't, and why;
   - **Send reminder**: sends the reminder template again now (also takes orders out of **Needs a call**);
   - **Add to call queue**, in **New** and **Awaiting customer**, if the call queue is on for your workspace: reminders stop and
     your team calls;
   - **Cancel orders**: asks "Cancel N orders?" with the same reason fields, then cancels them all.
3. Trik reports the result, for example "12 confirmed", "2 skipped (already there)", "1 not done: …".

In **Trik'd**, only **Cancel orders** is offered; in **Cancelled**, nothing. **Clear selection** unticks everything.

<a id="keyboard-shortcuts"></a>

## Keyboard shortcuts

On a computer you can work the board without the mouse (when you are not typing in a field):

| Key | What it does |
|---|---|
| **J** / **K** | Next or previous order |
| **Enter** or **O** | Open the order |
| **C** | Confirm the order |
| **X** | Tick the order for bulk actions |
| **/** | Go to the filters |
| **?** | Show the list of shortcuts (also in **Help** › **Keyboard shortcuts**) |

## Filter the board

The filters are under **Queue** in the side panel (on a tablet, **Filters** in the top bar opens it; on a phone, choose
**Filters** under the tabs). They add up with each other and with the tab you are in:

- **Placed**: **Today**, **Yesterday**, **Last 7 days**, or any other days with the button in the top bar;
- **Refusal risk**: **High**, **Medium** or **Low**. The numbers next to them follow your own flag line
  ([Refusal risk](./refusal-risk.md)). An order without a score is in none of them;
- **Governorate**: the ones with the most orders still to confirm come first; **All governorates** has the others, and **No
  governorate** the orders whose address names none Trik knows;
- **Owner**: **Everyone**, **Mine** or **Nobody yet**;
- **Min amount** and **Max amount**.

**Refusal risk** and **Governorate** take several choices at once: Cairo and Giza, high and medium.

A number shows beside **Refusal risk** and **Governorate** only when the list would show that many: no filter is on, and every
order still to confirm is in the tab you are in.

What is on shows above the list: choose one to take it off, or **Clear all**. The filters apply to every tab, and are in the
page's address, so you can keep a link to them.

A tab with its filters can be kept as a view, for you or for the team: **Save view** at the top, or **+** beside **Saved views** (on a
phone: **Filters**, then **Save as view**). **Today** in a view is always the day you open it. See
[Saved views](./inbox.md#saved-views).

## Download the list

If it is on for your workspace, owners and admins see **Export** at the top of the board on a computer. It asks for a spreadsheet
of the tab as you filtered it. The steps are in [Orders](./orders.md#export).

## What each status means

The **Step** column and the order show these order statuses while it is being confirmed: **New**, **Confirming**,
**Awaiting deposit**, then **Trik'd** or **Cancelled**. After confirmation the store's updates move it on:
**Ready to ship**, **Shipped**, **Delivered**, **Refused** (refused at the door).

The **Timeline** of an order lists everything that happened: "Confirmation sent on WhatsApp", "Reminder sent",
"Customer replied", "Moved to "Needs a call"", status changes, address fixes, and updates sent to your store.

## Common problems

### The board is empty and says "No orders to confirm yet"

No order has arrived. Connect your store (**Connect a store**) or create an order by hand (**New order**).

### "No orders match these filters"

The line under it says which filters are on, and the buttons how many orders come back without each. Take one off, or choose
**Clear all**.

### Orders stay in "New"

Confirmation is off, the template isn't chosen, or the orders are prepaid or older than 48 hours. Check
[Confirmation rules](./confirmation-rules.md). If no WhatsApp number is connected, Trik tries every 30 minutes, then moves
the order to **Needs a call**. If an older order says **Failed** under **WhatsApp confirmation**, tick it and choose
**Send reminder**, or call the customer.

### "Fix the delivery address before confirming this order."

The address is missing the governorate, the area or the street, or someone flagged it. Fix it on the order page, then
confirm. See [Asking customers for their address](./address-capture.md).

### "This order has moved on; refresh to see where it is."

Someone (or the customer) settled the order while you were looking at it. The board updates by itself; open the order
to see what happened.

### I don't see Confirm or the tick boxes

Your role can't confirm orders. Ask an owner or admin (see [Team and roles](./team-and-roles.md)).

## Related guides

- [The call queue](./call-queue.md)
- [Confirmation rules](./confirmation-rules.md)
- [Orders](./orders.md)
- [Asking customers for their address](./address-capture.md)
- [Refusal risk](./refusal-risk.md)
- [Inbox](./inbox.md)
