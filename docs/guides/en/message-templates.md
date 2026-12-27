---
title: Message templates and the 24-hour window
description: Create the order confirmation template, get it approved by Meta, and understand when WhatsApp lets you write freely.
order: 3
updated: 2026-12-27
---

# Message templates and the 24-hour window

## What it's for

WhatsApp only lets a business start a conversation, or write after 24 hours of silence, with a template: a message
Meta approved in advance. Trik's order confirmation is a template too. Without an approved confirmation template,
Trik can't confirm orders.

A template has a name, a language, a category (**Utility (orders, delivery)** or **Marketing (offers)**), an optional
header (a short title, or a picture, video or document), a message with numbered values such as {{1}}, an optional
footer and buttons (quick replies, a link or a phone number).

## Add the order confirmation template

Trik fills in a ready template for you.

Owners and admins add, change and delete templates.

Where **Settings** › **WhatsApp** has the tabs **Numbers** and **Templates**, the order confirmation is one of the ready
templates: see [Start from a ready template](./message-templates.md#library). Otherwise:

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

<a id="library"></a>

## Start from a ready template

In **Settings** › **WhatsApp** › **Templates**, **Ready templates** is under your own list. It has 33 ready templates
for what Trik sends: order confirmation, asking for the address, shipping updates (picked up, on the way, out for
delivery, delivery attempt failed, delivered, returned), asking for a review, a re-order reminder and an abandoned
cart. Each one comes in **Egyptian Arabic**, **Gulf Arabic** and **English**.

1. Under **Ready templates**, pick **Egyptian Arabic**, **Gulf Arabic** or **English**, and filter by use if you like
   (**Order confirmation**, **Shipping updates**…).
2. Choose **Use this** next to a template. A window shows the message as the customer sees it, with examples in place of
   the values, and what each value is (customer name, order number, tracking link…).
3. If you have more than one number, pick the **Number**; change the **Name** if you want another one. Choose
   **Use this**.
4. Trik saves it as a **Draft** and opens it in the editor. Change the wording if you like, then choose
   **Send for approval**.

## Create another template

Use **New template** for any other message, for example a reminder or a message to write to a customer after 24 hours.

1. Go to **Settings** › **WhatsApp** › **Templates** and choose **New template**. The editor opens with a **Preview**
   beside it: the message as the customer sees it, with your examples. An Arabic template reads right to left in the
   preview, whatever language you use Trik in.
2. **Name**: lowercase letters, numbers and _ only, for example order_reminder_ar.
3. Choose the **Language** and the **Category**. Order updates are **Utility (orders, delivery)**; offers are
   **Marketing (offers)** (Meta charges more for marketing and is stricter about it).
4. Optional: a **Header**. **Text** is a short title, up to 60 characters, with at most one value. **Picture**,
   **Video** or **Document** shows a placeholder: give a **Sample file link** for WhatsApp to review; the real file is
   chosen when the message is sent.
5. Write the **Message**. Put {{1}}, {{2}}… where the customer name, order number or amount go (the button under the
   message inserts the next one). For each value, fill in its example: Meta reviews the examples.
6. Optional: a **Footer (optional)** (up to 60 characters) and buttons: **Quick reply**, **Link** (a full https link,
   which can end with one value) or **Phone number**. Up to 10 in all, with at most 2 links and 1 phone number.
7. Choose **Save as draft** to finish later, or **Send for approval**.

Rules Meta enforces (Trik checks them as you type and before sending):

- Number the values {{1}}, {{2}}, {{3}} without gaps, and give an example for each.
- The message can't start or end with a value, and is at most 1,024 characters.
- A link button must start with https://.
- A marketing template should tell customers how to stop the messages (for example a "Stop" button or footer): Trik
  warns you beside the editor when it doesn't.

**Before you send**, beside the editor, lists what to fix as you type. If something would be refused, Trik also lists it
above the form and marks the field, before anything is sent to WhatsApp. Warnings don't stop you. When nothing is wrong,
the list says **Ready to send for approval.**

Where **Settings** › **WhatsApp** has no **Templates** tab, **New template** opens a shorter form: name, language,
category, message, footer and up to three quick-reply buttons, sent for approval straight away.

## Edit and send again

In **Settings** › **WhatsApp** › **Templates**, choose a template under **Your templates** to open it. A draft can
change at any time. For a **Rejected**, **Paused** or **Approved** template, change the text and choose
**Send for approval again**: the name and language stay as they are. With the Meta Cloud API the template is edited in
place; with 360dialog Trik tells you to save it under a new name and send that one. While a template is
**Waiting for approval** it can't be changed.

A rejected template shows **WhatsApp's reason** and **What to change** in the list and at the top of the editor.

## Delete a template

Open the template and choose **Delete**. One that is **Waiting for approval** can't be opened: choose the bin under it.
Where there is no **Templates** tab, choose the bin next to the template. Trik asks before it deletes. A
draft is just removed. A sent template is removed from WhatsApp for this
number, in every language with that name (that's how WhatsApp deletes templates). Don't delete a template your
confirmation rules use: choose another one there first.

<a id="24-hour-window"></a>

## The 24-hour window

- When a customer writes to you, WhatsApp opens a 24-hour window. Inside it, your team can reply freely from the
  **Inbox**: any text.
- Each new customer message starts the 24 hours again.
- When the window has closed, WhatsApp only accepts approved templates. In the Inbox, the conversation shows
  **24h window closed** in the list, and your approved templates take the place of the reply box (on a phone, choose
  **Choose a template**). The chat reopens as soon as the customer writes again.
- While the window is open, the chat shows above the reply box how much time is left, for example "24h window: 3:20
  left".
- **Free** next to the timer means a reply costs nothing now: the number still has free messages this month, or the
  customer came from an ad and Meta's free days after it (up to 7) aren't over. An ad does not make the window longer.
- The window belongs to one business number. If you have two numbers, the customer has to have written to the number
  you reply from.

The confirmation message is a template, so it can go out at any time. The automatic replies after a button tap are
plain messages: they are allowed because the tap itself opens the window.

<a id="statuses"></a>

## What each status means

| Status | What it means |
|---|---|
| **Draft** | Saved in Trik only. Send it for approval when it's ready. |
| **Approved** | Meta approved it. You can use it. |
| **Waiting for approval** | Meta is reviewing it (or an appeal is under review). |
| **Rejected** | Meta refused it. Trik shows Meta's reason and what to change; edit it and send it again. |
| **Paused** | Customers reported or blocked it too often. Meta pauses it for a few hours; improve the wording. |
| **Disabled** | Meta turned it off after repeated pauses. Create a new one with different wording. |
| **Flagged** | Customers are reporting it, and it can't be changed now: make a new one with better wording under another name before Meta pauses it. |
| **Test** | The template is on your test number: approved at once, never sent to WhatsApp. |
| **Unknown** | WhatsApp returned a status Trik doesn't know yet. Ask support if it stays. |

## Common problems

### My template was rejected

Open it: Trik shows Meta's reason and a suggested fix. Common reasons: the category doesn't match the content (an
offer sent as **Utility (orders, delivery)**: change the category to **Marketing (offers)**), the examples are empty or
unrealistic, the message is mostly values, or it looks like an existing template. Edit it and send it again, or create
a new one with a new name (for example order_confirmation_ar_2).

### "This number already has a template with this name and language. Use another name."

Names are unique per number and language. Change the name (for example add _2), or edit the existing template.

### "WhatsApp doesn't let this template be changed now."

If it is **Waiting for approval**, wait for the decision, usually minutes. If it is **Flagged**, make a new one with better
wording under another name.

### "This number's provider can't change a template after it was sent. Save it under a new name and send that one."

360dialog doesn't edit a sent template. Create a new template with the new wording and a new name.

### "Lowercase letters, numbers and _ only, e.g. order_confirmation_ar."

The name has a capital letter, a space, a dash or an Arabic letter. Use only a–z, 0–9 and _.

### "We couldn't load the templates from WhatsApp. Try again in a minute."

Trik asks WhatsApp for the list each time. If your provider is slow or down, wait a minute and open the page again.

### The template doesn't appear in the confirmation rules

Only **Approved** templates of the chosen number appear there. Check the number in **Send from**, and wait for the
approval.

### I can't send a template from the Inbox

Some templates can't be sent from the Inbox yet (with an image header, a value in the header, named values or a button
that needs a value), and one-time code templates never can. The list says why next to each. Create a simple
text template for that use.

## Related guides

- [Connect your WhatsApp number](./connect-whatsapp.md)
- [Confirmation rules](./confirmation-rules.md)
- [Inbox](./inbox.md)
