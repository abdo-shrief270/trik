---
title: Payment links and deposits
description: Ask risky customers for a deposit before you ship, send payment links in the chat, and offer to pay now instead of on delivery.
order: 5.5
updated: 2026-12-26
---

# Payment links and deposits

## What it's for

A deposit is a part of the order paid before you ship. A payment link lets the customer pay what is left online. The
money goes straight to you: by transfer, or to your own account with a payment company. Trik never holds it.

**Settings** › **Payments** shows if deposits or payment links are on for your workspace, and only the parts you have. Until then,
orders are paid on delivery or in your store.

- Owners, admins and supervisors set up deposits.
- Owners and admins connect a payment gateway and set the pay-now offer.
- Everyone above, agents and confirmation agents ask for a deposit, record it, and send links.

<a id="deposits"></a>

## Set up deposits

1. Go to **Settings** › **Payments**, then **Deposits**.
2. Choose **Share of the order** and its **Percent** (rounded up to a whole pound), or **Fixed amount**.
3. In **How to pay (transfer)**, write what the customer has to do: your InstaPay address or wallet number, and to
   send a screenshot back.
4. Choose the **Time to pay** (24 hours until you change it).
5. Choose **Save changes**.

A deposit is asked in two ways:

- by itself, at the refusal risk score in **Ask a deposit from**
  ([Confirmation rules](./confirmation-rules.md#risk-actions)), after the customer taps Confirm, or sends the address Trik asked
  for;
- by your team: open a cash-on-delivery order that waits for confirmation and choose **Ask for a transfer**.

Trik tells the customer on WhatsApp if the 24-hour window is open, and reminds them halfway to the deadline. If it is
closed, tell them yourself.

## Record or drop a deposit

Until the deposit is settled, the order stays in **Awaiting deposit** and can't be confirmed.

1. When the transfer arrives in your account, open the order and choose **Mark received**.
2. Choose **Paid by**, attach the **Screenshot of the transfer**, and choose **Save**.

The deposit comes off the cash to collect, and the order is confirmed, unless it is held, its address needs fixing, or its
risk score rose to your call or hold line meanwhile: then a person decides. If the 24-hour window is open, Trik sends the customer your **When they confirm** message
([Confirmation rules](./confirmation-rules.md#replies)); if you left it empty, nothing goes out.

Trik tells your store too, and the order's **Timeline** says how:

- **Shopify**: the payment is recorded on the order. Shopify takes a part of the price only from stores on Shopify Plus. On
  the other plans the order keeps its full amount, and Trik writes what is left to collect in the order's note, with the
  tag trik-deposit-paid.
- **WooCommerce** and **EasyOrders** have no place for a deposit: a private note says what is left to collect.
- **Google Sheets**: the payment column shows what is left to collect.

When the timeline says **still shows the full amount**, and your courier takes orders from the store, give the courier the
amount in the note. A shipment booked in Trik always asks for what is left. If it was booked before the customer paid, the
timeline says **The courier was booked to collect another amount**: tell them.

To go on without it, a supervisor, admin or owner chooses **Waive** and writes why. Then confirm the order yourself.

Both close the deposit's payment link: the customer can't pay it any more. If they paid at that very moment, the order's
timeline says **Paid on a link that was closed**: give the money back from your payment company's dashboard.

<a id="links"></a>

## Send payment links

First connect your payment company: **Settings** › **Payments** › **Connect a gateway**. Choose it from the ones the
page lists, fill in the keys from your account there, then choose **Connect**. Trik shows **Your webhook secret**
once: paste it into the company's dashboard, with the address under **Payment updates**. If there is no
**Connect a gateway** button and nothing is connected, no gateway can be connected from your workspace yet.

Then, in the **Inbox**:

1. Open the chat of a customer whose order waits for confirmation. The 24-hour window must be open.
2. Choose **Payment link** next to the message box, then **Create and send**.

The link asks for what is left to pay on the order. To stop it, open **Payment link** again and choose
**Cancel the link**.

## Offer to pay now instead of on delivery

Under **Pay now instead of cash on delivery**:

1. Turn on **Offer to pay now instead of on delivery**.
2. Turn on **Offer it right after the customer confirms** to send it by itself.
3. Set a **Discount for paying now** if you want one (at most half the amount), and **Links stay open for**.
4. Choose **Save changes**.

## What the customer sees

A WhatsApp message with the amount, and your instructions or the link. The link opens the payment company's page. In
some shops, a page with the shop's name, the order number, the amount and what is left for the courier comes first.
Card details are typed on the payment company's page only: neither you nor Trik sees them. When a link is paid, the
order updates by itself in Trik (not in your store: change the cash to collect there if you ship from it).

## What each status means

| Status | What it means |
|---|---|
| **Waiting** | The deposit was asked for and hasn't arrived. |
| **Paid** | It arrived and comes off the cash to collect. |
| **Waived** | Your team let the order go on without it. |
| **Not paid in time** | The time ran out. The order needs a call. A late transfer can still be recorded. |
| **Unpaid** / **Expired** | A payment link that is still open, or one whose time ran out. |

## Common problems

### "Connect a payment gateway in Settings first."

No account is connected. Ask an owner or admin.

### "This order already has an open link."

Send the open one again, or cancel it first.

## Related guides

- [Confirmation rules](./confirmation-rules.md)
- [Refusal risk](./refusal-risk.md)
- [The call queue](./call-queue.md)
- [Orders](./orders.md)
