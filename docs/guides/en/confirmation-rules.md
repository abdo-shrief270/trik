---
title: Confirmation rules
description: Turn on WhatsApp order confirmation, choose the message, the reminders and when an order moves to "Needs a call", and set the automatic replies.
order: 5
updated: 2026-12-14
---

# Confirmation rules

## What it's for

The confirmation rules decide what happens to every new cash-on-delivery (COD) order:

1. Trik sends your approved confirmation template with three buttons: Confirm, Change, Cancel.
2. If the customer doesn't answer, Trik sends reminders.
3. If there is still no answer, the order moves to **Needs a call** on the board, for your team.

When the customer taps a button:

- **Confirm** confirms the order (it moves to **Trik'd**). If the address needs fixing, Trik first asks the customer
  for it in the chat (see [Asking customers for their address](./address-capture.md)).
- **Cancel** cancels the order.
- **Change** moves the order to **Needs a call** with "Wants a change": someone from your team follows up.

Only the order's own customer counts: a tap from another number is ignored. A second tap does nothing.

Prepaid orders, and orders placed more than 48 hours before they reach Trik, don't get a confirmation message.

## Before you start

- A connected WhatsApp number (see [Connect your WhatsApp number](./connect-whatsapp.md)).
- An **Approved** confirmation template on that number (see [Message templates](./message-templates.md)).
- Owners and admins change the rules. Agents can open the page but see
  "You can see the rules, but your role can't change them."

## Turn on confirmation

1. Go to **Settings** › **Confirmation rules** (or **Confirmation rules** at the top of the **Confirm** board).
2. Under **The message**:
   - **Send from**: the number the messages go out from;
   - **Confirmation template**: choose your approved template from **Choose a template…**. Only approved templates of
     that number are listed.
3. Switch on **Confirm orders on WhatsApp**. The switch stays off until a template is chosen
   ("Choose an approved template first.").
4. Choose **Save the rules**. Trik shows **Confirmation rules saved.**

From now on, new COD orders get the confirmation message automatically, within seconds.

## Set the reminders and the call step

Under **If the customer doesn't answer**:

- **Send a reminder after**: how long to wait before a reminder (15 minutes to 24 hours).
- **Reminders, at most**: 0 to 5. With 0, no reminder is sent.
- **Reminder template**: **Same as the confirmation**, or another approved template.
- **Move to "Needs a call" after**: how long to wait after the last message, once no reminders are left.

A good start: a reminder after 2 hours, 1 reminder, then "Needs a call" after 4 hours. If your customers order late
at night, a longer wait avoids messages at odd hours.

A customer can still tap **Confirm** after the order moved to **Needs a call**: it counts.

## Set the automatic replies

Under **Automatic replies**, write the short message Trik sends in the chat right after a tap:

- **When they confirm**
- **When they cancel**
- **When they ask for a change**

Leave a box empty to send nothing. These are plain messages, allowed because the customer's tap opens the 24-hour
window.

Choose **Save the rules** when you are done.

## Turn confirmation off

Switch off **Confirm orders on WhatsApp** and choose **Save the rules**. New orders no longer get a message. Orders
that already got the message carry on: their reminders and the move to **Needs a call** still happen, and a tap from
the customer still counts. **Send reminder** on the board does nothing while confirmation is off.

## Ask for the address in chat

Under **Ask for the address in chat**:

- **Ask the customer for the address** (off until you turn it on): on, Trik asks in the chat when the customer taps **Confirm** on an order
  whose address needs fixing. Off, those orders go straight to **Needs a call**.
- **Address template**: the approved template Trik sends when your team chooses **Ask for address on WhatsApp**
  after the 24-hour window has closed. Its first variable is the customer name, the second the order number.
  Without it, your team can ask only inside the window.

See [Asking customers for their address](./address-capture.md).

## Ask the customer what to change

**Settings** › **Confirmation rules** › **Change requests**. With **Ask the customer what to change** on, a customer
who taps Change is asked what to change: the address, the items or something else. An address change is saved from
the chat; an items change waits for your team on the order ([Orders](./orders.md#change-requests)). Off: every
Change goes straight to "Needs a call" for your team.

## What each status means

The order page and the order drawer on the board show the confirmation under **WhatsApp confirmation**:

| Status | What it means |
|---|---|
| **Waiting to send** | The message is queued and goes out in seconds. |
| **Sent, waiting for the customer** | The message (or a reminder) was sent. |
| **Needs a call** | No answer after the reminders, or the customer asked for a change: a person takes over. |
| **Done** | Settled: see **Outcome**. |
| **Failed** | The message couldn't be sent (see the problems below). |
| **Skipped** | No message was sent for this order. |

**Outcome**: **Customer confirmed**, **Customer cancelled**, **Customer asked for a change**, **No reply**,
**Settled by the team**, **Address needs fixing**, **No WhatsApp number**, **Message could not be sent**.

## Common problems

### The switch "Confirm orders on WhatsApp" can't be turned on

No template is chosen. Choose one in **Confirmation template**. If the list is empty, the number has no approved
template yet: add one in **Settings** › **WhatsApp** (see [Message templates](./message-templates.md)).

### The page says "Connect a WhatsApp number first"

Connect a number in **Settings** › **WhatsApp**, then come back.

### New orders don't get a message

Check that:

- **Confirm orders on WhatsApp** is on and saved;
- the order is cash on delivery (prepaid orders are skipped);
- the order was placed less than 48 hours before it reached Trik;
- the number in **Send from** is still **Connected**.

### Orders land in "Needs a call" with "Message failed: call" or "No WhatsApp: call"

The message couldn't be delivered: the phone number may be wrong, not on WhatsApp, or the template was disabled by
Meta. Call the customer, and check the template status in **Settings** › **WhatsApp**.

## Related guides

- [The confirmation board](./confirmation-board.md)
- [Message templates](./message-templates.md)
- [Asking customers for their address](./address-capture.md)
- [Refusal risk](./refusal-risk.md)
