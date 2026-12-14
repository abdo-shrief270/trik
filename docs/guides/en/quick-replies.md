---
title: Quick replies
description: Save the answers your team types every day and insert them in a chat with a slash and a shortcut.
order: 9.5
updated: 2026-12-14
---

# Quick replies

## What it's for

A quick reply is a saved answer: delivery times, how to return an item, a thank-you. In a chat you type **/** and its
shortcut, and Trik puts the text in the reply box with the customer's name and order filled in. You can change the
text before you send it.

Everyone who can reply to customers can use quick replies and keep their own. Quick replies shared with the whole
team are added by owners and admins.

## Use a quick reply in a chat

1. In the reply box, type **/**. The **Quick replies** list opens.
2. Keep typing to narrow it by shortcut or title, or move with the arrow keys.
3. Press Enter (or choose one). The text appears in the reply box.
4. Read it, change what you need, then send it as usual.

If the text uses a value this customer doesn't have, Trik says so under the box, for example "No value for: The
tracking link (or number). Fill it in before you send." Esc closes the list.

Quick replies are normal messages, so they need the 24-hour window to be open. When it has closed, Trik offers the
approved templates instead (see [The 24-hour window](./message-templates.md#24-hour-window)).

## Add a quick reply

1. Go to **Settings** › **Quick replies** and choose **New quick reply**.
2. Type a **Title** (what your team sees in the list) and a **Shortcut** (what you type after **/**: letters, digits,
   hyphens and underscores only, no spaces).
3. Write the **Text in Arabic**, the **Text in English**, or both. Trik uses the customer's language and falls back
   to the other one.
4. Owners and admins can turn on **Share with the team**. Otherwise only you see it.
5. Choose **Save**.

### Values Trik fills in

| You write | The customer reads |
|---|---|
| `{{customer_name}}` | The customer's name |
| `{{order_number}}` | The number of their latest order |
| `{{order_total}}` | That order's total |
| `{{tracking_link}}` | The tracking link (or number) |

## Change or delete a quick reply

In **Settings** › **Quick replies**, each reply shows how often it was used ("Used 12 times") and when it was last
used. Choose **Edit** to change it, or the bin to delete it. You can change your own; the team's need an owner or
admin.

## What each label means

| Label | What it means |
|---|---|
| **The team's** | Shared: everyone who replies can use it. |
| **Yours** | Personal: only you see it. |
| **Not used yet** | Nobody has inserted it in a chat yet. |

## Common problems

### "This shortcut is taken. Pick another."

A shortcut is unique among the team's quick replies, and among your own. Choose a different one.

### "No quick reply matches. Keep typing, or press Esc."

Nothing starts with what you typed after **/**. Check the shortcut in **Settings** › **Quick replies**.

### The 24-hour window closed while I picked a quick reply

Free text can't be sent any more. Pick an approved template instead.

## Related guides

- [The inbox](./inbox.md)
- [Message templates and the 24-hour window](./message-templates.md)
- [Team and roles](./team-and-roles.md)
