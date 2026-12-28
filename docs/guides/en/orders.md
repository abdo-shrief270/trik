---
title: Orders
description: Find any order, add an order taken by phone or chat, fix its address, set its owner and note, and follow it until delivery.
order: 10
updated: 2026-12-27
---

# Orders

## What it's for

**Orders** lists every order of the workspace, whatever its status: from your store, from the chat, and the ones your
team created by hand. The confirmation board shows only orders on their way to confirmation; **Orders** is the full
history.

Open it from the menu (on a phone, the **Orders** tab). Owners, admins, supervisors and agents add and edit orders;
confirmation agents edit them; marketers and read-only members only look.

## Find an order

1. Open **Orders**. The newest orders come first, with **Order**, **Date**, **Customer** (and the items), **City**,
   **Total**, **Payment**, **Status** and **Courier**. On a smaller screen the payment is under the total and the courier
   under the status.
2. To find one order, type in the search box at the top: an order number, a name, a phone or a tracking number, at least
   2 characters. If your role sees phone numbers hidden, a phone finds nothing: use the others.
3. Choose a **Status** in the side panel (on a phone, the tabs above the search box): **All orders**, **New**,
   **Confirming**, **Awaiting deposit**, **Trik'd**, **Ready to ship**, **Shipped**, **Delivered**, **Refused** or
   **Cancelled**. You are in one at a time.
4. Under it are the filters (on a phone, choose **Filters** under the search box). They add up with each other and with the
   status, and each choice shows how many orders it leaves:
   - **Placed**: **Today**, **Yesterday**, **Last 7 days**, or any other days with the button above the list;
   - **Governorate**: the ones with the most orders come first; **All governorates** shows the rest, and **No governorate**
     finds the orders whose address names none Trik knows;
   - **Branch**, when you have [branches](./branches.md);
   - **Payment**: **COD**, **Paid online** or **Deposit + COD**;
   - **Courier**, when your orders have one, and **Store**, when they come from more than one place;
   - **Address needs fixing**: the orders that can't be confirmed until the address is fixed.

   A square mark takes several choices at once (Cairo and Giza), a round one takes one.
5. What is on shows above the list: choose one to take it off, or **Clear all**. The status stays. When nothing matches, the
   list says which filters are on and how many orders come back without each.
6. A filter typed in the search box is offered under it: type "bosta" and choose **Courier: Bosta**. **Enter** still
   searches for the words.
7. Choose an order to open its page. The filters are in the page's address, so you can keep a link to a filtered list.
8. A status with its filters can be kept as a view, for you or for the team: **Save view** at the top, or **+** beside **Saved
   views** (on a phone: **Filters**, then **Save as view**). **Today** in a view is always the day you open it. See
   [Saved views](./inbox.md#saved-views).

## Add an order taken by phone or chat

1. **Orders** › **Create order**.
2. Fill in **Customer phone** with the country code, for example 201012345678, and **Customer name**. If the number is
   already a customer, Trik shows how their earlier orders went.
3. Under **Items**, add each item: **Item**, **Size or colour**, **Qty** and the price. **Add an item** adds a line.
4. Fill in the **Delivery address**: paste it into **Paste the address** and choose **Fill the fields**, or fill in
   **Governorate**, **District or area**, **Street** and the rest. You can add the address later; the order needs it
   before confirming.
5. Choose the **Payment**: **Collect on delivery** or **Prepaid**. Add **Shipping** and **Discount** if any. Trik shows
   the **Total**.
6. Add a **Note** for your team if useful.
7. Choose **Create the order**. Trik shows "Order #… created."

A cash-on-delivery order joins the confirmation board like any other and gets the WhatsApp confirmation if it is on.

## Work on an order

The order page shows **Items** and what to collect, the **Timeline**, the **Delivery address**, **Shipping**, the
customer, the deposit, and the **Refusal risk**. The buttons are at the top. On a phone, confirm, chat and call are at
the bottom, and the rest is under **More actions**.

- **Confirm order** / **Cancel**: while the order waits for confirmation. Cancelling asks for a reason in
  **Why is it cancelled?** (optional) and a **Reason (optional)** note, then **Cancel the order**. To cancel an order
  that is already confirmed, use [the confirmation board](./confirmation-board.md).
- **Resend confirmation**, under **More actions**: sends the confirmation message again while the customer hasn't
  answered.
- **Edit address**: change the address, then **Save address** (**Discard** drops your changes). **As written** keeps
  what the customer or the store wrote.
- **Flag to fix**: marks the address as wrong even if it looks complete. The order can't be confirmed until someone
  fixes it. **Clear the flag** removes the mark.
- **Owner**, on the customer's card: the teammate in charge of the order (or **Nobody yet**). Only teammates who can see
  orders can own one.
- **Add note** (or **Edit note**), next to **Timeline**: visible to your team only. **Save note** saves it.

Every change goes on the **Timeline** with who did it and when.

<a id="export"></a>

## Download orders as a spreadsheet

If it is on for your workspace, owners and admins see **Export**.

1. Filter the list first: the file holds what the list shows. On the confirmation board it holds the open tab.
2. Choose **Export**, then **Request export**.
3. Trik builds the file in the background and emails you a link. It also shows under **Recent exports**: choose
   **Download**.

Your workspace can ask for 5 a day, and files are kept for 72 hours. The file has your customers' phone numbers: share
it with care.

<a id="change-requests"></a>

## Decide a change the customer asked for

When a customer taps Change on the confirmation message, Trik asks what they want to change. An address change is
saved from the chat. For the items, or anything else, the order shows **Change requested** and waits for your team.

1. Open the order (or choose **Review the change** on the board or in the inbox). The **Change request** card shows
   what **The customer wrote** and, when Trik understood it, **What the customer asked for**.
2. If the items aren't open yet, choose **Change the items**. Under **The order's new items**, set them as they should
   be. Change **Shipping** and **Discount** if needed. Trik shows **Total now** and
   **Total after the change (estimate)**.
3. Leave **Tell the customer** on to send the new summary on WhatsApp. If the order is not confirmed yet, the
   customer confirms it again. If it is confirmed and the 24-hour window is closed, nothing goes out: call them.
4. Choose **Approve and notify** (or **Approve** with the switch off).
5. If the change can't be done, choose **Reject**, write a **Reason** for your team, then **Reject the change**.
   Nothing is sent: explain to the customer in the chat.

For an order from your store, Trik changes the items there too, and the order's **Timeline** says **Items changed in**
your store. In these cases it says what to do instead, and you change the order in the store by hand:

- the items were changed in the store too, meanwhile: Trik never writes over them;
- Trik can't tell which product of the store it is. Write the item and the size exactly as the store does. In
  **WooCommerce** Trik changes quantities and removes items; another item or size may still have to be changed there;
- the store would come to another total than the one the customer agreed to;
- **EasyOrders** doesn't let Trik change items: a private note there says what changed;
- **Shopify** hasn't given Trik the permission yet: connect the store again.

**Earlier requests** lists what was decided before. Approving needs the right to edit orders; telling the customer
also needs the right to reply in the inbox.

<a id="shipping"></a>

## Follow the shipment

The **Shipping** card on the order page shows the **Courier**, the **Tracking number** with **Track the parcel**, and
the steps: **Picked up**, **In transit**, **Out for delivery**, **Delivered** (or **Delivery attempt failed** and
**Returned**). The same status shows as a chip on **Orders**, the confirmation board and the order card in the inbox.

**Messages to the customer** lists every delivery update and the review request: **Sent**, **Scheduled**,
**Not sent** or **Failed**, with the reason, and the customer's answer (**Good**, **Okay** or **Bad**). You choose
which updates are sent in [Shipping updates](./shipping-updates.md).

To book a shipment with a connected courier, open a confirmed order. With one courier the button is "Book with" and
its name; with more than one, choose the **Courier**, then **Book shipment**. Trik shows "Shipment booked. Tracking
number …". Only owners and admins can book. If no courier is connected, shipments are tracked from your store.

Many orders at once, and labels: [Hand orders to couriers and print labels](./courier-labels.md). A failed delivery,
or a return: [Delivery rescue, returns and exchanges](./returns.md).

## What each status means

| Status | What it means |
|---|---|
| **New** | Just arrived; no confirmation message yet. |
| **Confirming** | Trik asked the customer (or your team is on it). |
| **Awaiting deposit** | Waiting for the customer's deposit. |
| **Trik'd** | Confirmed. Ready to prepare and ship. |
| **Ready to ship** | Your store marked it ready. |
| **Shipped** | Handed to the courier. |
| **Delivered** | The customer received and paid. |
| **Refused** | The customer refused it at the door. |
| **Cancelled** | Cancelled by the customer or your team. |

Shipping, delivery and refusal come from your store when your courier updates it, or from a courier connected to Trik.

## Common problems

### "No orders yet"

Connect your store and new orders arrive by themselves (**Connect a store**), or add an order you took by
chat or phone (**New order**).

### "We couldn't read your shop's currency, so you can't type amounts yet."

Trik waits instead of guessing the decimals: the currency couldn't be read, or takes too long. Choose
**Try again**. The same message can show wherever you type an amount.

### "A delivery address needs the governorate, the area and the street."

The address can't be saved without these three. Fill them in.

### "Enter a valid phone number."

Type the phone with the country code and digits only, for example 201012345678.

### "That teammate can't see orders, so they can't own this one."

Pick another owner, or change that person's role in **Settings** › **Team**.

### "We couldn't find this order"

It may belong to another workspace (switch workspace from the menu), or the link is wrong.

### "This order has shipped or closed, so its items can't change any more."

A change can be approved only before the order ships. Reject the request and explain to the customer in the chat.

### "This change request was already decided. Refresh to see what happened."

A teammate approved or rejected it first. Refresh the page: the request is under **Earlier requests**.

### "Confirm the order first: a shipment can be booked only for a confirmed order."

Confirm the order, then choose **Book shipment** again.

### "The courier isn't answering right now. Try again in a minute."

The courier's system is down. Choose **Book shipment** again in a minute: the order is never booked twice.

### "Your role can't create orders."

Ask an owner or admin.

## Related guides

- [The confirmation board](./confirmation-board.md)
- [Shipping updates](./shipping-updates.md)
- [Asking customers for their address](./address-capture.md)
- [Connect your store](./connect-store.md)
- [Refusal risk](./refusal-risk.md)
- [Customers](./customers.md)
- [Hand orders to couriers and print labels](./courier-labels.md)
- [Delivery rescue, returns and exchanges](./returns.md)
- [Payment links and deposits](./payments.md)
