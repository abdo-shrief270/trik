---
title: Shipping updates
description: Choose which delivery updates your customers get on WhatsApp, offer a new day when a delivery fails, and ask for a review.
order: 16
updated: 2026-12-26
---

# Shipping updates

## What it's for

While an order is on its way, Trik tells the customer on WhatsApp when its delivery status changes: from a connected
courier, or from your store's fulfilment. After delivery it can ask how the order went. Owners and admins change
these settings; supervisors, agents and read-only members can see them. You need a connected WhatsApp number first
([Connect your WhatsApp number](./connect-whatsapp.md)).

## Choose the updates

1. Go to **Settings** › **Shipping**, then **Customer updates**.
2. Choose **Send from** (by default **The number the customer last wrote to**) and the **Language** of the messages.
3. Turn on the statuses your customers should hear about: **Picked up**, **In transit**, **Out for delivery**,
   **Delivery attempt failed**, **Delivered**, **Returned**. Until you change them, **Out for delivery** and
   **Delivered** are on.
4. For each status, choose a template for outside the 24-hour window, or leave
   **None: send only inside the 24-hour window**.
5. Choose **Save changes** at the top (on a phone, at the bottom). Trik shows "Shipping settings saved."

Inside the 24-hour window Trik writes a normal message. Outside it WhatsApp allows only an approved template
([Message templates and the 24-hour window](./message-templates.md)). In a template, the first variable is the
customer name, the second the order number, the third the tracking link (not for delivered and returned).

If your workspace has Trik's customer pages, **Tracking link in the messages** lets you choose where that link goes:
**The courier's page**, or **Trik's page** with the order's steps, the courier and what is left to pay.

## Offer a new day when a delivery fails

This part shows if couriers are on for your workspace. On the same page, under **When a delivery fails**:

1. Turn on **Offer a new delivery day**. When a delivery attempt fails, Trik asks the customer on WhatsApp with three
   buttons: tomorrow, another day, or fix the address. Between 10 pm and 9 am the question waits until the morning. A
   customer who wrote STOP isn't asked.
2. Choose the **Rescue template** for outside the 24-hour window. It needs three quick-reply buttons.
3. In **Days offered**, choose how many days the customer can pick from after "another day": 1 to 3.
4. Choose **Save changes**.

What your team does with the answers: [Delivery rescue, returns and exchanges](./returns.md#rescue).

<a id="review-request"></a>

## Ask for a review after delivery

1. Go to **Settings** › **Shipping** and find **Review request**.
2. Turn on **Ask for a review after delivery**.
3. Set **Ask after**: from 1 to 168 hours (7 days) after delivery.
4. Choose the **Review template** for outside the 24-hour window: the customer name, the order number, then three
   quick-reply buttons (good, okay, bad).
5. Optionally add a **Review page link** that starts with https://. It is added to the thanks after every answer,
   good or bad.
6. Choose **Save changes**.

A "Bad" answer comes to your team at once: Trik shows a notice, and the customer's conversation gets
**Unhappy review** in the inbox. The answer also shows on the order, under **Messages to the customer**.

## Also on this page

If they are on for your workspace, the same page holds **Rates** (what delivery costs the customer when you sell in chat) and
**Couriers**, **Scorecard** and **Settlements** ([Hand orders to couriers and print labels](./courier-labels.md)).

## What each status means

On the order page, **Shipping** › **Messages to the customer**:

| Status | Meaning |
|---|---|
| **Scheduled** | The review request waits for its time. |
| **Sent** | The message went out. |
| **Not sent** | Trik skipped it, and says why next to it. |
| **Failed** | WhatsApp could not send it. |
| **Answered** | The customer answered the review request: **Good**, **Okay** or **Bad**. |

## Common problems

### "The 24-hour window was closed and no template is set"

The customer had not written in the last 24 hours and the status has no template. Choose an approved template for
that status.

### "The customer opted out of messages"

Shown for review requests only: the customer wrote STOP (or "إيقاف"), so Trik doesn't ask them for a review. Delivery
updates still reach them: they are about their own order.

### "The template is marketing and the customer did not opt in"

Meta approved your review template as marketing, so only customers who agreed to marketing get it. Ask Meta for a
utility template, or record consent ([Campaigns and consent](./campaigns.md)).

### "The template is not approved"

Choose a template with the status approved ([Message templates and the 24-hour window](./message-templates.md)).

### "Enter a link that starts with https://."

The review link must be a full https address.

### "Not available yet"

Shipping updates are not turned on for this workspace yet. Write to Trik support ([Get support](./get-support.md)).

### I don't see Shipping in Settings

Your role can't see these settings. Ask an owner or admin.

## Related guides

- [Orders](./orders.md)
- [Delivery rescue, returns and exchanges](./returns.md)
- [Hand orders to couriers and print labels](./courier-labels.md)
- [Message templates and the 24-hour window](./message-templates.md)
- [The inbox](./inbox.md)
