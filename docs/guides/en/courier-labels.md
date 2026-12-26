---
title: Hand orders to couriers and print labels
description: Connect your own courier account, book many confirmed orders at once, and print their labels.
order: 10.1
updated: 2026-12-26
---

# Hand orders to couriers and print labels

## What it's for

Book shipments with your own courier account: many orders in one go, each with its tracking number and label. Trik then
follows the parcel and moves the order as the courier delivers it.

This shows if couriers are on for your workspace. Until then there are no **Couriers** in **Settings** › **Shipping**, and orders
follow the statuses your store sends.

Owners and admins connect accounts, book and print. Supervisors and read-only members can see the accounts.

<a id="accounts"></a>

## Connect a courier account

1. Go to **Settings** › **Shipping**, then **Couriers**.
2. Under **Courier accounts**, choose **Connect a courier**.
3. Choose the **Courier** from the ones the page lists. Add a **Label** so your team can tell accounts apart.
4. Fill in the keys from your account with the courier. Trik checks them when you save and never shows them again.
5. Turn on **Default courier** if this one should be used when an order has no suggestion.
6. Choose **Connect**.
7. Trik shows **Your webhook secret** once. Copy it, then open the account and copy the address under
   **Tracking updates**. Paste both into the courier's dashboard so Trik hears about every status.

If there is no **Connect a courier** button and nothing is connected, no courier can be connected from your workspace
yet.

## Hand over many orders

1. Open **Orders** and choose **Ship ready orders** (on a phone too). Trik opens the **Trik'd** orders and ticks the
   ones on the page that have no shipment yet. The page starts with 50 orders: for more, choose **Load more** and tick
   them. One handover takes up to 100.
2. Untick the ones you don't want to ship now.
3. In the bar above the list, choose the first button. It says how many orders go now, like "Hand 12 to couriers".
4. Trik books them one by one, and says how many were booked. The ones that failed stay ticked, with the reason.

Each order goes to the courier Trik suggests for its area, from your own deliveries there. With too few deliveries to
compare, it goes to your default courier. The order page shows the choice under **Courier for** and the area.

For one order, open its page and book from the **Shipping** card. With more than one courier connected, you choose
which.

## Print the labels

1. After the handover, choose **Print labels** in the same bar. For one order, choose **Print label** on its page.
2. Check the labels: 100 × 150 mm, one on each page, with the barcode, the customer, the address and the cash to
   collect.
3. Choose **Print**, or **Download PDF**.

**Print** always has the full address. The PDF is the courier's own label when it has one. Otherwise Trik makes it, and
Arabic text is left out of it, so use **Print** then.

## What each status means

In **Courier accounts**:

| Status | What it means |
|---|---|
| **Connected** | Orders can be handed over. |
| **Problem** | The last request failed. Open the account to read why; you may need **Replace the key**. |
| **Disconnected** | The keys were deleted. Parcels already booked keep their history. |

## Common problems

### "… did not accept these keys. Check them and try again."

Copy the key again from the courier's dashboard, without spaces, and check it is for the right account.

### "No label to print"

The orders have no tracking number yet. Book them first.

### "Your role sees phone numbers hidden, so these labels would print without the full number. Use the PDF instead."

Choose **Download PDF**: it has the full number for the courier.

## Related guides

- [Orders](./orders.md)
- [Delivery rescue, returns and exchanges](./returns.md)
- [Shipping updates](./shipping-updates.md)
- [Courier report](./courier-report.md)
