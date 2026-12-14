---
title: Shipping updates
description: Choose which delivery updates your customers get on WhatsApp, set their templates, and ask for a review after delivery.
order: 16
updated: 2026-12-14
---

# Shipping updates

## What it's for

While an order is on its way, Trik tells the customer on WhatsApp when its delivery status changes: from a connected
courier, or from your store's fulfilment. After delivery it can ask how the order went. Everyone on the team can see
these settings; only an owner or admin can change them. You need a connected WhatsApp number first
([Connect your WhatsApp number](./connect-whatsapp.md)).

## Choose the updates

1. **Settings** › **Shipping updates**.
2. Under **How they are sent**, choose **Send from** (by default **The number the customer last wrote to**) and the
   **Language** of the messages.
3. Under **Delivery statuses**, turn on the statuses your customers should hear about: **Picked up**,
   **In transit**, **Out for delivery**, **Delivery attempt failed**, **Delivered**, **Returned**. Until you change
   them, **Out for delivery** and **Delivered** are on.
4. For each status, choose a template for outside the 24-hour window, or leave
   **None: send only inside the 24-hour window**.
5. Choose **Save changes**. Trik shows "Shipping updates saved."

Inside the 24-hour window Trik writes a normal message. Outside it WhatsApp allows only an approved template
([Message templates and the 24-hour window](./message-templates.md)). In a template, the first variable is the
customer name, the second the order number, the third the tracking link (not for delivered and returned).

<a id="review-request"></a>

## Ask for a review after delivery

1. **Settings** › **Shipping updates** › **Review request**.
2. Turn on **Ask for a review after delivery**.
3. Set **Ask after**: from 1 to 168 hours (7 days) after delivery.
4. Choose the **Review template** for outside the 24-hour window: the customer name, the order number, then three
   quick-reply buttons (good, okay, bad).
5. Optionally add a **Review page link** that starts with https://. It is added to the thanks after every answer,
   good or bad.
6. Choose **Save changes**.

A "Bad" answer comes to your team at once: Trik shows a notice, and the customer's conversation gets
**Unhappy review** in the inbox. The answer also shows on the order, under **Messages to the customer**.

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

## Related guides

- [Orders](./orders.md)
- [Message templates and the 24-hour window](./message-templates.md)
- [The inbox](./inbox.md)
