---
title: The confirmation board
description: Work through the orders waiting for confirmation, call the ones that need a person, confirm or cancel one or many at once.
order: 6
updated: 2026-12-15
---

# The confirmation board

## What it's for

The **Confirm** board (**Confirmations** in the page title) shows every order on its way to confirmation, in five
tabs. Trik moves most orders by itself: it sends the WhatsApp message, the reminders, and confirms or cancels when the
customer taps a button. Your team only steps in for the orders that need a person.

The board refreshes by itself every 20 seconds while it is open.

<a id="tabs"></a>

## The five tabs

| Tab | What is in it |
|---|---|
| **New** | Orders that just arrived and haven't had a message yet, or that confirmation doesn't handle (confirmation off, prepaid, old orders). |
| **Awaiting customer** | Trik sent the confirmation message and waits for the customer's tap. |
| **Needs a call** | No answer after the reminders, the customer wants a change, or the message couldn't be sent. Work this tab every day. |
| **Trik'd** | Confirmed orders, ready to ship (and later: shipped, delivered, refused). |
| **Cancelled** | Cancelled orders, by the customer or by your team. |

The number next to each tab is how many orders it holds. **Needs a call** turns red when it isn't empty.

On a computer the tabs are on the side under **Queue**; on a phone they are chips at the top.

<a id="read-a-row"></a>

## Read a row

- **Order**: the order number and where it came from (**Chat**, **Shopify** or **EasyOrders**).
- **Customer**: name and phone.
- **Amount**: what to collect on delivery. **Prepaid** under the amount means nothing to collect.
- **Refusal risk**: the score and **High**, **Medium** or **Low** (if refusal risk is on for your workspace; see
  [Refusal risk](./refusal-risk.md)).
- **Step**: where the order is, for example **Confirming**, **Address needs fixing**, or in **Needs a call** the
  reason: **No reply: call**, **Wants a change**, **Message failed: call**, **No WhatsApp: call**. The clock shows how
  long it has been waiting.

Choose the order number (or the row) to open the order on the side: its details, **WhatsApp confirmation** and
**Timeline**. **Open the order page** shows everything.

## Handle "Needs a call"

1. Open the **Needs a call** tab.
2. Start with the orders waiting the longest, or filter by **Refusal risk** to start with the riskiest.
3. Call the customer (or write to them in the **Inbox** if the 24-hour window is open).
4. Then:
   - the customer agrees → **Confirm** on the row;
   - the customer refuses → open the order and choose **Cancel**, pick a reason in **Why is it cancelled?** and
     confirm with **Cancel the order**;
   - the address is incomplete → **Fix address**, which opens the order page (see [Orders](./orders.md)).

## Call from the call queue

Where Trik turned the call queue on, **Call queue** at the top of the board opens one list of every order that needs a
call, the most urgent first, with one-tap dialling and a result for each call. Two people never get the same customer.
See [The call queue](./call-queue.md).

## Held orders, deposits and checks

Some orders carry chips under their amount, on the board and on the order page:

| Chip | What it means |
|---|---|
| **Held** | A risk action or a duplicate check stopped the order. Nothing is sent, and it can't be confirmed until an owner, admin or supervisor taps **Release the hold** on the order. |
| **Deposit due** | A deposit was asked for; the order can't be confirmed until it is recorded (**Mark received**) or waived. |
| **Deposit paid** | The deposit arrived; it is taken off the cash-on-delivery amount. |
| **Call first** | The refusal risk is high: a person calls instead of WhatsApp. |
| **Same phone, recent order** / **Same address, recent order** | Possibly a duplicate of an order placed shortly before. |
| **Invalid number** / **Not on WhatsApp** | The number can't be reached on WhatsApp: call it. |

How each one is set up: [Confirmation rules](./confirmation-rules.md#risk-actions).

## Decide a change request from the board

An order whose customer asked for a change shows **Change requested** in the **Step** column. Choose
**Review the change**: the order opens with the **Change request** card, where you set the new items and choose
**Approve and notify** or **Reject**. The steps are in [Orders](./orders.md#change-requests). The same panel shows
**Shipping** (the courier, the tracking number and **Book shipment**) once the order is confirmed, and
**Resend confirmation** sends the confirmation message again while the customer has not answered.

## Confirm or cancel one order

- **Confirm** on the row confirms it straight away: Trik shows "Order #… is Trik'd."
- To cancel, open the order and choose **Cancel**. Pick a reason in **Why is it cancelled?** (optional, but it feeds
  your confirmation report), add a note in **Reason (optional)** if useful (kept on the order for your team), then
  **Cancel the order**. **Keep the order** closes the window without cancelling.

An order whose address needs fixing can't be confirmed: the row shows **Fix address** instead of **Confirm**.

## Act on many orders at once

1. Tick the orders (or the box in the header to select all orders on the page; on a phone, **Select all N**).
2. A bar shows "N selected" with the actions the tab allows:
   - **Confirm**: confirms them all;
   - **Send reminder**: sends the reminder template again now (also takes orders out of **Needs a call**);
   - **Cancel orders**: asks "Cancel N orders?" with the same reason fields, then cancels them all.
3. Trik reports the result, for example "12 confirmed", "2 skipped (already there)", "1 not done: …".

Up to 100 orders go in one action. In **Trik'd**, only **Cancel orders** is offered; in **Cancelled**, nothing.
**Clear selection** unticks everything.

<a id="keyboard-shortcuts"></a>

## Keyboard shortcuts

On a computer you can work the board without the mouse (when you are not typing in a field):

| Key | What it does |
|---|---|
| **J** / **K** | Next or previous order |
| **Enter** | Open the order |
| **C** | Confirm the order |
| **X** | Tick the order for bulk actions |
| **/** | Go to the filters |
| **?** | Show the list of shortcuts (also in **Help** › **Keyboard shortcuts**) |

## Filter the board

Under **Filters** (on a phone, the **Filters** button):

- **Owner**: **Everyone**, **Mine** or **Nobody yet**;
- **Governorate**: **All governorates** or one of the 27;
- **Refusal risk**: **Any**, **40+** or **60+**;
- **Min amount** and **Max amount**;
- **Placed from** and **Placed to**.

The filters apply to every tab. **Clear filters** removes them.

## What each status means

The **Step** column and the order show these order statuses while it is being confirmed: **New**, **Confirming**,
**Awaiting deposit**, then **Trik'd** or **Cancelled**. After confirmation the store's updates move it on:
**Ready to ship**, **Shipped**, **Delivered**, **Refused** (refused at the door).

The **Timeline** of an order lists everything that happened: "Confirmation sent on WhatsApp", "Reminder sent",
"Customer replied", "Moved to "Needs a call"", status changes, address fixes, and updates sent to your store.

## Common problems

### The board is empty and says "No orders to confirm yet"

No order has arrived. Connect your store (**Connect a store**) or create an order by hand (**New order**).

### "No orders match these filters."

A filter hides them. Choose **Clear filters**.

### Orders stay in "New"

Confirmation is off, the template isn't chosen, or the orders are prepaid or older than 48 hours. Check
[Confirmation rules](./confirmation-rules.md).

### "Fix the delivery address before confirming this order."

The address is missing the governorate, the area or the street, or someone flagged it. Fix it on the order page, then
confirm. See [Asking customers for their address](./address-capture.md).

### "This order has moved on; refresh to see where it is."

Someone (or the customer) settled the order while you were looking at it. The board refreshes by itself; open the order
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
