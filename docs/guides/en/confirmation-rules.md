---
title: Confirmation rules
description: Turn on WhatsApp order confirmation, choose the message, the reminders and when an order moves to "Needs a call", and set the automatic replies.
order: 5
updated: 2026-12-26
---

# Confirmation rules

## What it's for

The confirmation rules decide what happens to every new cash-on-delivery (COD) order:

1. Trik sends your approved confirmation template with three buttons: Confirm, Change, Cancel.
2. If the customer doesn't answer, Trik sends reminders.
3. If there is still no answer, the order moves to **Needs a call** on the board, for your team.

When the customer taps a button:

- **Confirm** confirms the order (it moves to **Trik'd**), once it passes your checks, in this order: it isn't on hold and
  its address is good; its [risk score](./confirmation-rules.md#risk-actions) doesn't ask for a call or a hold; its deposit is paid. If the address
  needs fixing, the order goes to **Needs a call** instead, or Trik asks the customer for the address in the chat if you
  turned that on (below).
- **Cancel** cancels the order.
- **Change** asks the customer what they want to change: the address, the items or something else (below).

Only the order's own customer counts: a tap from another number is ignored. A second tap does nothing.

Prepaid orders, and orders placed more than 48 hours before they reach Trik, don't get a confirmation message.

## Before you start

- A connected WhatsApp number (see [Connect your WhatsApp number](./connect-whatsapp.md)).
- An **Approved** confirmation template on that number (see [Message templates](./message-templates.md)).
- Owners, admins and supervisors change the rules. Agents and read-only members can open the page but see
  "You can see the rules, but your role can't change them."

## Turn on confirmation

1. Go to **Settings** › **Confirmation**. On a computer, **Confirmation rules** at the top of the confirmation board
   opens the same page; on a phone, **Settings** is under **More**.
2. Under **The message**:
   - **Send from**: the number the messages go out from;
   - **Confirmation template**: choose your approved template from **Choose a template…**. Only approved templates of
     that number are listed;
   - **Language** shows when the template is approved in more than one. The reminder and the address request go out in
     the same language.
3. Choose **Save the rules** at the top (on a phone, at the bottom). Trik shows **Confirmation rules saved.**
4. Switch on **Confirm orders on WhatsApp**, the first card. It is saved at once, and stays off until a template is
   saved ("Choose an approved template and save the rules first.").

From now on, new COD orders get the confirmation message automatically, within seconds.

Everything else on the page waits for **Save the rules**; **Discard** drops your changes. Beside the page (below it on a
smaller screen), **The customer gets** shows the message, and **What happens to an order** shows the path of an order
with the rules as you are editing them.

## Set the reminders and the call step

Under **If the customer doesn't answer**:

- **Send a reminder after**: how long to wait before a reminder (15 minutes to 24 hours).
- **Reminders, at most**: 0 to 5. With 0, no reminder is sent.
- **Reminder template**: **Same as the confirmation**, or another approved template.
- **Move to "Needs a call" after**: how long to wait after the last message, once no reminders are left.

Until you change them: a reminder after 2 hours, 1 reminder, then "Needs a call" 2 hours later. If your customers order
late at night, a longer wait avoids messages at odd hours.

If they are on for your workspace, the same card also has:

- **Stop reminders when the customer writes**: when the customer writes a message instead of tapping a button, the
  reminders stop and the order moves to **Needs a call** (and to the [call queue](./call-queue.md)), so a person
  answers.
- **Quiet hours**: no reminder goes out between these two times, in your workspace's time zone. A reminder that falls
  inside waits until they end. The first confirmation message of a new order still goes out at once.

When a message can't be sent, no order is forgotten:

- The customer's number is the reason (it isn't on WhatsApp, or they stopped your messages there): the order moves to **Needs a call** right
  away.
- Your own number, account or template is the reason: the reminder tries again. An order that no message reached moves to
  **Needs a call** at the usual time, with **Message failed: call**, and it doesn't count against the customer in the refusal
  risk.
- No WhatsApp number is connected: Trik tries every 30 minutes, and sends the message by itself once a number is back
  (after your quiet hours, if you set them). If none is back by the time an unanswered order would move (4 hours with the rules
  Trik starts with), it goes to **Needs a call** with **Your number is off: call**.

A customer can still tap **Confirm** after the order moved to **Needs a call**: it counts. Only an order
your [risk line](./confirmation-rules.md#risk-actions) sent to a call stays there until your team calls, or sends a reminder. Every message and call is
listed on the order page under **Confirmation attempts**, with what the messages cost (an estimate).

<a id="replies"></a>

## Set the automatic replies

Under **Automatic replies**, write the short message Trik sends in the chat right after a tap:

- **When they confirm**
- **When they cancel**
- **When they ask for a change**

Leave a box empty to send nothing. **When they confirm** also goes out when a paid deposit confirms the order, if the
customer wrote in the last 24 hours. These are plain messages, allowed because the customer's tap opens the 24-hour
window.

Choose **Save the rules** when you are done.

## Turn confirmation off

Switch off **Confirm orders on WhatsApp**. It is saved at once, and new orders no longer get a message. Orders that
already got the message carry on: their reminders and the move to **Needs a call** still happen, and a tap from the
customer still counts. **Send reminder** on the board does nothing while confirmation is off.

## Ask for the address in the chat

Under **Address and change requests**:

- **Ask the customer for the address** (off until you turn it on): on, Trik asks in the chat when the customer taps
  **Confirm** on an order whose address needs fixing. Off, those orders go straight to **Needs a call**.
- **Address template**: the approved template Trik sends when your team chooses **Ask for address on WhatsApp**
  after the 24-hour window has closed. Its first variable is the customer name, the second the order number.
  Without it, your team can ask only inside the window.

See [Asking customers for their address](./address-capture.md).

## Ask the customer what to change

In the same card, **Ask the customer what to change** (on until you turn it off): a customer who taps Change is asked
what to change: the address, the items or something else. An address change is saved from the chat; an items change
waits for your team on the order ([Orders](./orders.md#change-requests)). Off: every Change goes straight to
"Needs a call" for your team.

<a id="risk-actions"></a>

## Act on the refusal risk

**Risk actions** (if they are on for your workspace, with [refusal risk](./refusal-risk.md)) do something by themselves from a
score you choose, for cash-on-delivery orders that confirmation handles. Leave a field empty to turn it off.

| Setting | What happens to the order |
|---|---|
| **Ask a deposit from** | The message goes out as usual. When the customer taps **Confirm**, Trik asks for a deposit first. |
| **Call first from** | No WhatsApp message: the order goes straight to **Needs a call**, and to the call queue if it is on for your workspace. |
| **Hold from** | Nothing is sent and the order can't be confirmed until an owner, admin or supervisor taps **Release the hold** on the order. |

When more than one applies, the strongest wins (hold, then call, then deposit). The score is checked again when the
customer confirms, and after they send a better address: an order whose score rose gets the stronger action, never a weaker
one. The same check runs when a deposit is paid and when the AI agent confirms. A person on your team who confirms an order
does it on purpose: the score doesn't stop them, but a hold, a bad address and an unpaid deposit do. The order shows the action
it got (**Held**, **Call first**, **Deposit due**) on the board and on its page.

## Ask for a deposit

How much to ask, how customers pay and how long they have is now in **Settings** › **Payments** › **Deposits**. The
steps are in [Payment links and deposits](./payments.md#deposits). The score a deposit is asked from stays here, in
**Ask a deposit from**.

## Catch duplicate and fake orders

If it is on for your workspace, **Duplicate and fake orders** › **Check new orders** looks at each new order before the message
goes out:

- the same phone, or the same address with another phone, on an order placed **Within** the time you choose (1 to 72
  hours);
- a number that can't exist (for example an Egyptian mobile that doesn't start with 010, 011, 012 or 015);
- after a message fails: a number that isn't on WhatsApp.

The order is flagged on the board and its page. For a repeated order, **When one repeats** decides what else happens:
**Flag it only**, **Send it to the call queue**, or **Hold it**. An impossible number always goes to a person.
**Send an SMS when the number isn't on WhatsApp** sends nothing for now: no SMS provider is connected.

<a id="stock"></a>

### Check the stock when the customer confirms

In the same place, this switch is on by default. When a customer says yes to an order and an item isn't there, Trik doesn't
confirm it: the order moves to **Needs a call** with **Item may be sold out: call**, the customer hears that you are checking,
and no deposit is asked for. Then you decide:

- **Confirm** it yourself, if you have the item or it comes soon. The order's timeline keeps that it was confirmed anyway;
- choose **Send reminder** to ask the customer again: their next yes confirms the order;
- agree on something else with the customer, or cancel the order.

Only a number that is certain counts. An order from your store is stopped when the store says that it sold more than it has; the orders placed last go without first.
A store that gives no stock (such as EasyOrders), an old number, a product that isn't tracked, or one you sell without stock
on purpose never stops an order. When only the last piece is left and this order has it, the order is confirmed.

## Offer an add-on

If it is on for your workspace, under **Add-on offer**:

1. Choose **Add an offer** and fill in **Item**, **SKU** and **Price (EGP)**. You can add up to 3.
   The price can't have more decimals than your currency has.
2. Turn on **Offer an add-on**, then **Save the rules**.

Right after a customer confirms on WhatsApp, Trik offers the first item the order doesn't already have, with two
buttons: add it, or no thanks. Adding it puts the item on the same order and updates the total. A store order (Shopify,
EasyOrders) gets it too, as with any item changed in Trik: the order's **Timeline** says so, or what to do by hand.

## What each status means

The order page and the order panel on the board show the confirmation under **WhatsApp confirmation**:

| Status | What it means |
|---|---|
| **Waiting to send** | The message is queued and goes out in seconds, or Trik waits for a connected number and tries every 30 minutes. |
| **Sent, waiting for the customer** | The message (or a reminder) was sent. |
| **Needs a call** | No answer after the reminders, the message couldn't be sent, the customer asked for a change, or a check wants a person: a person takes over. |
| **Done** | Settled: see **Outcome**. |
| **Waiting for the customer's address** | Trik asked for the address in the chat. |
| **Waiting for what the customer wants to change** | The customer tapped Change, and Trik asked what to change. |
| **Failed** | An older order whose message couldn't be sent. Trik doesn't try it again by itself: choose **Send reminder** on the board, or call. |
| **Skipped** | No message was sent for this order. |

**Outcome**: **Customer confirmed**, **Customer cancelled**, **Customer asked for a change**, **No reply**,
**Settled by the team**, **Address needs fixing**, **Your shop had no connected number**, **Message could not be sent**,
**Customer was asked for the address**, **The address the customer sent wasn't clear**,
**The customer didn't send the address**, **A deposit was asked for**, **Customer wrote instead of tapping**,
**Number not on WhatsApp**, **Invalid number**, **Possible duplicate**, **Held for risk**,
**Sent to a call for risk**, **An item may be sold out**.

## Common problems

### The switch "Confirm orders on WhatsApp" can't be turned on

No template is saved. Choose one in **Confirmation template**, then **Save the rules**. If the list is empty, the
number has no approved template yet: add one in **Settings** › **WhatsApp** (see
[Message templates](./message-templates.md)).

### The page says "Connect a WhatsApp number first"

Connect a number in **Settings** › **WhatsApp**, then come back.

### New orders don't get a message

Check that:

- **Confirm orders on WhatsApp** is on;
- the order is cash on delivery (prepaid orders are skipped);
- the order was placed less than 48 hours before it reached Trik;
- the customer isn't blocked;
- the number in **Send from** is still **Connected**. If it isn't, connect it again: orders of the last hours get their message by
  themselves.

### Orders land in "Needs a call" with "Message failed: call" or "Not on WhatsApp: call"

**Not on WhatsApp: call** is about the customer's number. **Message failed: call** on one order may be too. On many orders at
once, it is your number, your account with Meta or the template: check them in **Settings** › **WhatsApp**. Call the
customers meanwhile.

### Many orders say "Your number is off: call"

No WhatsApp number was connected when it was time to write to them. Connect it in **Settings** › **WhatsApp**, then tick the
orders on the board and choose **Send reminder**.

## Related guides

- [The confirmation board](./confirmation-board.md)
- [Message templates](./message-templates.md)
- [Asking customers for their address](./address-capture.md)
- [The call queue](./call-queue.md)
- [Payment links and deposits](./payments.md)
- [Refusal risk](./refusal-risk.md)
