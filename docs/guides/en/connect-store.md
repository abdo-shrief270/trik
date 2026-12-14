---
title: Connect your store
description: Connect Shopify or EasyOrders so new orders reach Trik by themselves, choose what Trik tells the store, and fix a broken connection.
order: 4
updated: 2026-12-14
---

# Connect your store

## What it's for

When your store is connected, every new order arrives in Trik by itself and joins the confirmation board. Trik can
also tell the store what happened: tag the order, send a fixed address, or cancel it there too.

Trik connects to **Shopify** and **EasyOrders**. Another platform, or no store at all? Add orders by hand in
**Orders** › **New order** (see [Orders](./orders.md)).

Store connections are being opened to sellers in stages. If **Settings** › **Stores** says
**Store connections are coming**, the feature isn't on for your workspace yet: ask [Trik support](./get-support.md).

Only owners, admins and custom roles with the right permission see **Stores**. Agents don't.

## Connect Shopify

1. Go to **Settings** › **Stores**.
2. Under the Shopify card, type your **Store address**: your myshopify.com address, for example
   laila.myshopify.com (not your own domain).
3. Choose **Connect Shopify**. Shopify opens and asks you to approve Trik.
4. Approve. You come back to Trik and see **Shopify connected. Your recent orders are being imported.**

Trik imports your last 90 days of orders, so the results page has something to compare with, and so the risk score
knows your customers. Orders placed more than 48 hours ago never get a confirmation message, so your customers aren't
asked about something they bought weeks ago. New orders arrive as they are placed.

If you started from the Shopify App Store instead, Trik opens on **Settings** › **Stores** and asks
"Connect *your shop*?": choose **Connect** to link it to the workspace you are in, or **Not now**.

## Connect EasyOrders

1. Go to **Settings** › **Stores**.
2. Choose **Connect EasyOrders**. EasyOrders opens and asks you to approve Trik.
3. Approve. Trik shows **EasyOrders connected. New orders will arrive as they are placed.**

EasyOrders can't share past orders: only new orders arrive, from now on.

## Choose what Trik tells the store

Each connected store has a **What Trik tells the store** section. Each switch saves straight away (**Saved.**).

For Shopify:

- **Tag confirmed and cancelled orders**: adds trik-confirmed or trik-cancelled to the order in Shopify.
- **Send fixed addresses**: replaces the order's shipping address when your team or the customer fixes it in Trik,
  keeping the customer's name and phone.
- **Cancel in Shopify too**: cancels the order there and puts the items back in stock. No refund, no email to the
  customer.

For EasyOrders:

- **Update the order status**: sets the order to confirmed or canceled in EasyOrders.
- **Add fixed addresses as a note**: EasyOrders can't edit addresses, so Trik adds a private note.

If the store refuses an update, the order's timeline in Trik says so ("… didn't take the update").

## Import recent orders again (Shopify)

If the first import didn't finish, or you want to fill a gap, choose **Import recent orders again** on the store card.
Trik shows **The import started.** and the progress under **First import**.

## Disconnect a store

1. On the store card, choose **Disconnect**.
2. Confirm with **Disconnect** (or keep it with **Keep it connected**).

New orders stop arriving and Trik stops updating the store. Orders already in Trik stay. You can also remove Trik's
app from the store's admin.

## What each status means

| Status | What it means |
|---|---|
| **Connected** | Orders arrive and Trik updates the store. |
| **App removed** | Trik's app was removed from the store (in the store's admin), so orders stopped arriving. Choose **Connect again** to resume. |
| **Disconnected** | Someone disconnected it in Trik. Connect it again to resume. |

Under **First import**:

| Text | What it means |
|---|---|
| **Not started** | No import has run. |
| **Getting your recent orders ready…** | Shopify is preparing the orders. |
| **Importing… N orders so far** | The import is running. |
| **N orders imported since *date*** | Done. Orders without a phone number are skipped and counted separately. |
| **The import didn't finish.** | Use **Import recent orders again**. |

**Last heard from the store** shows the last time the store sent Trik anything. If it is days old while you have new
orders, the connection is broken.

## Common problems

### "That isn't a Shopify store address."

Use the myshopify.com address, for example laila.myshopify.com. You find it in Shopify admin › Settings › Domains.

### "This store is connected to another Trik workspace. Disconnect it there first."

A store can feed one workspace only. Switch to the other workspace and disconnect it there.

### "The store wasn't connected: the approval was cancelled."

You (or Shopify / EasyOrders) closed the approval page. Start again.

### "The connection took too long. Try again." or "Shopify answered for another store. Try again."

Start again from **Settings** › **Stores**, in the same browser, without switching Shopify accounts in between.

### Orders don't arrive any more

Check the store status. **App removed** means someone removed Trik's app in the store: choose **Connect again**. If it
says **Connected** but **Last heard from the store** is old, contact [Trik support](./get-support.md).

### Some orders were skipped in the import

Orders without a phone number can't be confirmed on WhatsApp, so the import skips them.

## Related guides

- [Confirmation rules](./confirmation-rules.md)
- [The confirmation board](./confirmation-board.md)
- [Orders](./orders.md)
- [Asking customers for their address](./address-capture.md)
