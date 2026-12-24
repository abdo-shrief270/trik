---
title: Asking customers for their address
description: How Trik checks every delivery address, asks the customer for a better one on WhatsApp, and when your team has to fix it.
order: 7
updated: 2026-12-24
---

# Asking customers for their address

## What it's for

A wrong or vague address is one of the main reasons a COD order comes back. Trik reads every delivery address, gives
it a confidence score, and when the address isn't good enough, asks the customer for it on WhatsApp before the order is
confirmed. Your team only steps in when the customer's answer is still unclear.

The reading and the score work by themselves. Asking the customer in the chat is a switch you turn on (below).

<a id="reading"></a>

## How Trik reads an address

Trik reads the address the store sent (or your team typed) the way an Egyptian courier would:

- it finds the governorate (all 27) and the district or area inside it (more than 300 places: districts, new
  cities, well-known compounds and areas), including common spellings, Franco-Arabic and small typos;
- it picks out the street, the building number, the floor, the apartment and a landmark (for example "ش", "عمارة",
  "الدور", "شقة", "بجوار");
- it scores the address from 0 to 100. A location pin, a street and a building number raise the score; a governorate
  that doesn't match the district lowers it.

An address under the confidence line (60 by default) is marked **Address needs fixing**. So is any address an agent
flagged with **Flag to fix**.

## What happens when the address needs fixing

Asking in the chat is off until you turn it on: **Settings** › **Confirmation**, then
**Ask the customer for the address** ([Confirmation rules](./confirmation-rules.md)). While it is off, a **Confirm**
tap on an order whose address needs fixing moves the order to **Needs a call** instead, and your team can still ask
from the order page (below). When it is on:

1. Trik sends the confirmation message as usual.
2. The customer taps **Confirm**. Instead of confirming straight away, Trik answers in the chat and asks for the full
   address: governorate and area, street, building, floor and apartment, a landmark, or simply a location pin.
3. The customer answers with text or a location pin. Trik reads the answer together with the earlier ones:
   - good enough → Trik saves the address on the order, thanks the customer with the address it saved, scores the order
     again, and confirms it (it moves to **Trik'd**). If your [risk line](./confirmation-rules.md#risk-actions) still asks
     for a deposit, a call or a hold, that comes first, as after any **Confirm**;
   - still missing something → Trik asks once more, for the exact missing part (the area and governorate, the
     district, the street and building number, or a landmark);
   - still unclear after that → Trik tells the customer someone will call, and the order moves to
     **Needs a call**.
4. If the customer doesn't answer before the time you set in **Move to "Needs a call" after** (in
   [Confirmation rules](./confirmation-rules.md)), the order moves to **Needs a call** too.

Voice notes and photos are not read: they stay in the **Inbox** for your team.

The messages go out in the language of your confirmation template, with the order number and the amount.

## Fix an address yourself

1. On the board, choose **Fix address** on the row: the order page opens with the address ready to edit. From
   **Orders**, open the order and choose **Edit address**.
2. The quickest way: paste what the customer wrote into **Paste the address** and choose **Fill the fields**. Trik
   fills the empty fields it can read and shows its confidence; **Replace all** also overwrites what you typed. Then
   check **Governorate**, **District or area** (pick it from the list, or choose **Another area (type it)**) and
   **Street**, and if you have them **Building**, **Floor**, **Apartment** and **Landmark**. **As written** keeps what
   the customer or the store wrote, for reference.
3. Choose **Save address**. The order can be confirmed now.

A delivery address needs at least the governorate, the area and the street.

If an address looks fine to Trik but you know it is wrong, choose **Flag to fix** on the order page: the order can't
be confirmed until someone fixes it, and Trik asks the customer when they tap **Confirm** (if asking in the chat is
on). **Clear the flag** removes the flag.

If your store is connected, Trik can send the fixed address back to it (see [Connect your store](./connect-store.md)).

## Ask a customer yourself

On the order page (or after opening the order on the board), choose **Ask for address on WhatsApp**. The button shows
while the order waits for confirmation and its address needs fixing. Trik asks the customer in the chat, reads the
answer and saves a clear address on the order. Then your team confirms the order. The order page shows where the
request stands, for example "Asked on WhatsApp. Waiting for the customer's reply."

Inside the 24-hour window the question goes out as a normal message. After it, Trik needs an approved template: choose
it in **Settings** › **Confirmation** under **Address template**. Without one you see "The 24-hour window is closed
and no address template is chosen…"

The **Address confidence** card on the order shows the score from 0 to 100 and what raised or lowered it.

## What each status means

| Where | Label | What it means |
|---|---|---|
| Board **Step** column, order page | **Address needs fixing** | The order can't be confirmed until the address is fixed. |
| Inbox, next to the chat | **The address needs fixing before confirming** | Same, on the order card in the conversation. |
| Timeline | **Address flagged to fix** / **Address flag cleared** | An agent flagged the address, or cleared the flag. |
| Timeline | **Address fixed** | Someone (or the customer, in the chat) fixed the address. |
| Refusal risk reasons | **Incomplete address**, **Address flagged** | The address raised the order's refusal risk. |

## Common problems

### The customer tapped Confirm but the order is not confirmed

The address needed fixing, so Trik asked for it first. Look at the chat in the **Inbox**: the customer may not have
answered yet. If the address is good now, look at the order: it may wait for a deposit, a call or a release of its hold.
An order on hold is not asked for its address.

### "A delivery address needs the governorate, the area and the street."

One of the three is empty. Fill it in and save again.

### Too many orders end up in "Needs a call" because of the address

Ask your store to collect the governorate and area as separate fields, and encourage customers to share a location
pin. Fewer vague addresses means fewer calls.

### An area isn't recognised

Trik's list covers every governorate, with the most detail in Greater Cairo and Alexandria; villages aren't listed yet.
Fix the address by hand, and tell [Trik support](./get-support.md) which area was missing.

## Related guides

- [The confirmation board](./confirmation-board.md)
- [Orders](./orders.md)
- [Confirmation rules](./confirmation-rules.md)
- [Refusal risk](./refusal-risk.md)
