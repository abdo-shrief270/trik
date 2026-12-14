---
title: Message templates and the 24-hour window
description: Create the order confirmation template, get it approved by Meta, and understand when WhatsApp lets you write freely.
order: 3
updated: 2026-12-14
---

# Message templates and the 24-hour window

## What it's for

WhatsApp only lets a business start a conversation, or write after 24 hours of silence, with a template: a message
Meta approved in advance. Trik's order confirmation is a template too. Without an approved confirmation template,
Trik can't confirm orders.

A template has a name, a language, a category (**Utility (orders, delivery)** or **Marketing (offers)**), a message
with numbered values such as {{1}}, an optional footer and up to three quick-reply buttons.

## Add the order confirmation template

Trik fills in a ready template for you.

1. Go to **Settings** › **WhatsApp**. The **Message templates** section appears once a number is connected.
2. If you have more than one number, pick it in **Number**. Templates belong to one number.
3. Choose **Add the order confirmation template**. Trik fills in:
   - **Name**: order_confirmation_ar (or order_confirmation_en in English);
   - **Category**: **Utility (orders, delivery)**;
   - **Message**: a greeting with {{1}} the customer name, {{2}} the order number and {{3}} the amount to pay on
     delivery, and an example for each;
   - three buttons: Confirm, Change, Cancel (تأكيد، تعديل، إلغاء in Arabic).
4. Change the wording if you like, but keep the three values and the three buttons in this order: Trik reads the
   buttons by their position.
5. Choose **Send for approval**. Trik shows **Template sent to WhatsApp for approval.**

Meta usually answers within minutes, sometimes within a day. The template shows **Waiting for approval** until then.
When it says **Approved**, choose it in [Confirmation rules](./confirmation-rules.md).

## Create another template

Use **New template** for any other message, for example a reminder or a message to write to a customer after 24 hours.

1. **Settings** › **WhatsApp** › **New template**.
2. **Name**: lowercase letters, numbers and _ only, for example order_reminder_ar.
3. Choose the **Language** and the **Category**. Order updates are **Utility (orders, delivery)**; offers are
   **Marketing (offers)** (Meta charges more for marketing and is stricter about it).
4. Write the **Message**. Put {{1}}, {{2}}… where the customer name, order number or amount go. For each value, fill in
   **Example for {{1}}** and so on: Meta reviews the examples.
5. Optional: **Footer (optional)** and up to three **Quick-reply buttons (optional)**.
6. Choose **Send for approval**.

Rules Meta enforces (Trik checks them before sending):

- Number the values {{1}}, {{2}}, {{3}} without gaps.
- The message can't start or end with a value.

## Delete a template

Next to the template, choose the delete button (its label reads "Delete" and the template name). The template is
removed from WhatsApp for this number. Don't delete a template your confirmation rules use: choose another one there
first.

<a id="24-hour-window"></a>

## The 24-hour window

- When a customer writes to you, WhatsApp opens a 24-hour window. Inside it, your team can reply freely from the
  **Inbox**: any text.
- Each new customer message starts the 24 hours again.
- When the window has closed, WhatsApp only accepts approved templates. In the Inbox, the reply box shows
  **24h window closed** and offers **Choose a template** instead. The chat reopens as soon as the customer writes again.
- While the window is open, the reply box shows how much time is left, for example "24h window: 3:20 left".
- **Free (ad)** next to the timer means the customer came from a WhatsApp ad: your messages are free for a while. It
  does not make the window longer.
- The window belongs to one business number. If you have two numbers, the customer has to have written to the number
  you reply from.

The confirmation message is a template, so it can go out at any time. The automatic replies after a button tap are
plain messages: they are allowed because the tap itself opens the window.

<a id="statuses"></a>

## What each status means

| Status | What it means |
|---|---|
| **Approved** | Meta approved it. You can use it. |
| **Waiting for approval** | Meta is reviewing it (or an appeal is under review). |
| **Rejected** | Meta refused it, or later disabled or paused it. Create a new one with clearer wording. |
| **Unknown** | WhatsApp returned a status Trik doesn't know yet. Ask support if it stays. |

## Common problems

### My template was rejected

Common reasons: the category doesn't match the content (an offer sent as **Utility (orders, delivery)**), the
examples are empty or unrealistic, or the message is mostly values. Fix the wording and create a new template, with a
new name (for example order_confirmation_ar_2).

### "Lowercase letters, numbers and _ only, e.g. order_confirmation_ar."

The name has a capital letter, a space, a dash or an Arabic letter. Use only a–z, 0–9 and _.

### "We couldn't load the templates from WhatsApp. Try again in a minute."

Trik asks WhatsApp for the list each time. If your provider is slow or down, wait a minute and open the page again.

### The template doesn't appear in the confirmation rules

Only **Approved** templates of the chosen number appear there. Check the number in **Send from**, and wait for the
approval.

### I can't send a template from the Inbox

Some templates can't be sent from the Inbox yet (with an image header, a value in the header, named values or a button
that needs a value), and one-time code templates never can. The list marks them **Not supported yet**. Create a simple
text template for that use.

## Related guides

- [Connect your WhatsApp number](./connect-whatsapp.md)
- [Confirmation rules](./confirmation-rules.md)
- [Inbox](./inbox.md)
