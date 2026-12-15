---
title: The inbox
description: Answer your customers' WhatsApp chats as a team, with search, notes and mentions, quick replies, tags, snooze, bulk actions, templates and orders from the chat.
order: 9
updated: 2026-12-15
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
- **Mentions**: conversations where a teammate mentioned you in a note (the number shows the unread ones);
- **Snoozed**: conversations put aside until a time;
- **Closed**: finished conversations.

**Load more** shows older conversations.

### Search

Type in **Search conversations**: a name, a phone number (Arabic digits work too) or words from a message. While you
type, the loaded conversations are narrowed at once; when you pause, Trik searches every conversation: "Searching
names, phone numbers and messages from the last 180 days." Two letters search names only; type three or more to
search messages too, and at least 4 digits for a phone number. The match is marked in the result; when the words
were found in a message, the row shows that part of the message instead of the last one. A search from **All open**
also finds closed and snoozed conversations.

### Filters and saved views

Choose **Filters** to narrow the queue: **Unread only**, **Priority** and **Tags**. The filters that are on show as
chips under the search box; choose a chip to take it off, or **Clear filters**.

A queue with its filters and search can be kept as a view, yours alone (up to 20):

1. Set the queue, the filters and the search you want.
2. Choose **Filters**, type a name under **Save the current view as**, then **Save view**.
3. Next time, choose **Filters** and pick the view under **Saved views**. The two buttons next to a view rename and
   delete it.

On a computer: **J** and **K** move through the list, **Enter** opens a conversation, **R** goes to the reply box,
**M** to a note, **E** closes the conversation, **S** snoozes it, **T** opens its tags, **P** its priority, **X**
ticks it for bulk actions, **/** goes to the search box, and **?** lists every shortcut.

## Reply to a customer

1. Choose the conversation. The chat opens with the customer's messages and your team's replies.
2. Type in **Your reply** and press Enter (Shift+Enter starts a new line), or choose **Send**.

Under the reply box, Trik shows how long the 24-hour window stays open, for example "24h window: 3:20 left". WhatsApp
only allows free text while the window is open. See [The 24-hour window](./message-templates.md#24-hour-window).

A message marked **Automatic** was sent by Trik on its own (a welcome or away message, see
[Team and working hours](./team-and-hours.md)); nobody on your team typed it.

Each of your messages shows its status: **Queued**, **Sending**, **Sent**, **Delivered**, **Read** or **Not sent**.

To answer with a saved text, type **/** in the reply box and pick a quick reply: see
[Quick replies](./quick-replies.md).

<a id="collision"></a>

## When a teammate is in the same conversation

Above the reply box Trik tells you who else has the conversation open: "Sara is viewing this conversation", or
"Sara is typing a reply…". Wait a moment before you answer the same customer.

If a teammate (or an automatic message) answered while you were writing, your reply is not sent. Trik shows
"Sara replied while you were writing" with their message, and your text stays in the box:

- **Review first**: read the newer reply, then change or send your text;
- **Send anyway**: send your reply as it is.

<a id="notes"></a>

## Notes and mentions

A note is for your team only. It is never sent to the customer.

1. Above the reply box, choose **Note** (or press **M**). The box turns amber and says **Only your team sees this**.
2. Write the note. To ask a teammate, type **@** and pick their name (arrow keys and Enter work).
3. Choose **Save note**. The note appears in the chat where it was written, marked **Internal note**.

You can **Edit** or **Delete** your own notes. Owners and admins can also **Delete** a teammate's note (it is recorded
in the audit log), but only its author can edit it. Notes work even when the 24-hour window is closed.

A mentioned teammate gets "A teammate mentioned you in a note." with **Open**, and the bell (**Mentions**) shows how
many they haven't read. Choose the bell to see every mention; opening one goes to its conversation and marks it read,
and **Mark all read** clears the count.

<a id="tags"></a>

## Tags and priority

Under the chat's header:

- **Priority**: choose **Urgent**, **High**, **Low** or **No priority**. Urgent and high conversations carry an
  icon in the list.
- **Add tag** (or **T**): tick up to 10 tags, then **Save tags**. Owners and admins can create a tag in the same
  window, and manage the whole list in **Settings** › **Tags** (name and colour; deleting a tag takes it off every
  conversation).

Filter the list by tag or priority under **Filters**.

<a id="snooze"></a>

## Snooze a conversation

Snooze hides a conversation from the open list until you need it again.

1. Choose **Snooze** (or **S**), then **Later today**, **Tomorrow** (9:00), **Next week** (9:00) or
   **Pick a date and time…**. Times are in the workspace's time zone, shown under the time field.
2. The conversation moves to **Snoozed** and shows **Snoozed until** with the time.

It comes back by itself at that time, or sooner if the customer writes; whoever snoozed it sees "A conversation you
snoozed is back." **Wake now** brings it back at once. A closed conversation can't be snoozed. A snoozed conversation
doesn't count in the unread number until it comes back.

## Act on many conversations

1. Choose **Select** above the list (or press **X** on a conversation), then tick the conversations. Shift+click
   ticks everything in between; **Select the … shown** ticks the loaded ones (up to 100).
2. Choose what to do: **Assign**, **Move to team** (when your workspace has teams), **Close** (or **Reopen**),
   **Tags** (**Add tags…** / **Remove tags…**), **Snooze** or **Priority**.
3. Trik reports what happened, for example "18 done, 2 unchanged". A conversation your role may not change is
   counted separately with the reason.

**Done** leaves the selection.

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
| **Snoozed until** | Hidden from the open list until that time, or until the customer writes. |
| **Internal note** | Written for the team. The customer never sees it. |
| **Urgent** / **High** / **Low** | The conversation's priority. |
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

### "Someone you mentioned can't see the inbox, so they can't be mentioned."

Only teammates whose role can see the Inbox can be mentioned. Remove the mention, or ask an admin to change their
role.

### "A closed conversation can't be snoozed. Reopen it first."

Choose **Reopen**, then snooze it.

### A conversation I snoozed is back early

The customer wrote. A new message always brings a snoozed conversation back.

### A message shows "Not sent"

The customer's number may not be on WhatsApp, or the number was disconnected. Choose **Try again** once; if it fails
again, call the customer.

## Related guides

- [Message templates and the 24-hour window](./message-templates.md)
- [Quick replies](./quick-replies.md)
- [The confirmation board](./confirmation-board.md)
- [Orders](./orders.md)
- [Customers](./customers.md)
- [Team and roles](./team-and-roles.md)
- [Team and working hours](./team-and-hours.md)
