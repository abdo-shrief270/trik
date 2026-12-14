---
title: The inbox
description: Answer your customers' WhatsApp chats as a team, assign and close conversations, send templates, and confirm orders from the chat.
order: 9
updated: 2026-12-14
---

# The inbox

## What it's for

The **Inbox** is one shared WhatsApp inbox for your whole team. Every message a customer sends to your connected
numbers lands here, next to that customer's orders. Several people can work at once: each conversation shows who owns
it, so two people don't answer the same customer.

## Find a conversation

The list on the left (on a phone, the first screen) shows the newest activity first. Choose what to show under
**Queue**:

- **All open**: every open conversation;
- **Assigned to me**: the ones you own (the number shows how many);
- **Unassigned**: nobody owns them yet. Check this one often;
- **Closed**: finished conversations.

Choose **Unread** to show only conversations with messages nobody has read yet. **Load more** shows older
conversations. The search box narrows the conversations already loaded, by name or phone number.

On a computer: **J** and **K** move through the list, **Enter** opens a conversation, **R** goes to the reply box,
**/** to the search box, and **?** lists every shortcut.

## Reply to a customer

1. Choose the conversation. The chat opens with the customer's messages and your team's replies.
2. Type in **Your reply** and press Enter (Shift+Enter starts a new line), or choose **Send**.

Under the reply box, Trik shows how long the 24-hour window stays open, for example "24h window: 3:20 left". WhatsApp
only allows free text while the window is open. See [The 24-hour window](./message-templates.md#24-hour-window).

Each of your messages shows its status: **Queued**, **Sending**, **Sent**, **Delivered**, **Read** or **Not sent**.

## Write after 24 hours: send a template

When the customer last wrote more than 24 hours ago, the box shows **24h window closed**.

1. Choose **Choose a template**.
2. Pick an approved template. Templates that can't be sent from the Inbox are marked **Not supported yet**.
3. Fill in each value (**Value for {{1}}** and so on). **Preview** shows the message as the customer will see it.
4. Choose **Send template**. Trik shows **Template sent.**

When the customer answers, the window opens again for 24 hours: "The customer wrote again: you can reply freely for 24
hours."

No templates? Choose **Go to WhatsApp settings** and add one (see [Message templates](./message-templates.md)).

## Assign, take and close conversations

At the top of the chat:

- **Take it**: you own the conversation from now on.
- The owner menu (**Assign**, owners and admins): pick a teammate, or **Unassign**.
- **Close**: the conversation is done. It moves to **Closed**. A new message from the customer reopens it by itself.
- **Reopen**: opens a closed conversation again.

Agents can only take conversations for themselves; owners and admins can assign anyone who can see the Inbox.

## See the customer and their orders

Next to the chat (on a phone, **Customer and orders**), Trik shows the customer, their numbers (**Orders**,
**Delivered**, **Refused**) and their orders. An order waiting for confirmation shows its next step.

- **Confirm order** confirms the order straight from the chat (when the address is complete).
- **Cancel** asks "Cancel order #…?", then **Cancel the order** (or **Keep the order**).
- If the address needs fixing, the card says so: open the order and fix it first (see
  [Asking customers for their address](./address-capture.md)).

<a id="create-order"></a>

## Create an order from a chat

1. Open the conversation and choose **Create order** (in the chat's header, or next to **Orders** in the customer
   panel). With the keyboard: **N**.
2. Trik fills in the **Customer name** and the customer's last good address, and says where the address came from.
   Check both.
3. Under **Items**, add each item: **Item**, **Size or colour**, **Qty** and **Price, EGP**.
4. Choose the **Payment**, add **Shipping** and **Discount** if any, and a **Note** for your team.
5. Choose **Create the order**. Trik shows "Order #… created."

The order is linked to the conversation: the chat shows "Order #… created from this chat" where it happened, and the
order card appears in the customer panel. A cash-on-delivery order joins the confirmation board and gets the
WhatsApp confirmation if it is on. Creating orders needs the right to create orders.

When a customer asked to change their order, the order's bar shows **Change requested**: choose
**Review the change** to decide it ([Orders](./orders.md#change-requests)). A customer who answers a review request
with "Bad" gets **Unhappy review** on their conversation, so you can reply first.

## What each status means

| Label | What it means |
|---|---|
| **Unread** | The customer wrote and nobody opened the chat yet. |
| **Assigned to me** / **Unassigned** | Who owns the conversation. |
| **Closed** | Finished. Reopens by itself when the customer writes. |
| **24h window closed** | Only approved templates can be sent now. |
| **Free (ad)** | The customer came from a WhatsApp ad: messages are free for a while. The window is not longer. |
| **Queued** / **Sending** / **Sent** / **Delivered** / **Read** | Where your message is. |
| **Not sent** | WhatsApp refused it. Choose **Try again**, or **Discard**. |

## Common problems

### "No open conversations" and nothing arrives

No WhatsApp number is connected, or customers haven't written yet. Choose **Connect WhatsApp** (see
[Connect your WhatsApp number](./connect-whatsapp.md)).

### "The 24-hour window closed: only template messages can be sent now."

Send a template instead (see above).

### "You can read this conversation but your role can't reply. Ask an owner or admin."

Your role can see the Inbox but not reply. Ask an owner or admin to change your role in **Settings** › **Team**.

### "Your role can only take conversations for yourself."

Agents can't assign conversations to others. Use **Take it**, or ask an admin to assign.

### "That person can't see the inbox, so they can't be assigned."

The teammate's role has no access to the Inbox. Change their role first.

### "Your team sent a lot of templates in the last minute."

Trik limits how many templates a team sends per minute. Wait a minute (or the seconds Trik shows) and try again.

### A message shows "Not sent"

The customer's number may not be on WhatsApp, or the number was disconnected. Choose **Try again** once; if it fails
again, call the customer.

## Related guides

- [Message templates and the 24-hour window](./message-templates.md)
- [The confirmation board](./confirmation-board.md)
- [Orders](./orders.md)
- [Team and roles](./team-and-roles.md)
