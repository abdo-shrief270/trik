---
title: Refusal risk
description: How Trik scores each cash-on-delivery order for the chance it is refused at the door, and how to tune the rules and the flag line.
order: 8
updated: 2026-12-26
---

# Refusal risk

## What it's for

Every cash-on-delivery order gets a score from 0 to 100 for how likely it is to be refused at the door. The score uses
your own orders only: this customer's history with you, and the order itself. No data from other sellers.

Use it to decide where your team spends its calls: call the risky orders first, ask for a deposit, or double-check the
address.

Refusal risk isn't on for every shop. If **Settings** has no **Refusal risk**, or the page says it is locked
or coming soon, it isn't on for your workspace yet: ask [Trik support](./get-support.md).

## Where you see the score

- On the board, in the **Refusal risk** column: the score with **High** (your flag line or more), **Medium** (the 20
  points under it) or **Low** (below that).
- On the order, in the **Refusal risk** card, with the reasons behind the score and your flag line: "Above your flag
  line (70)." or "Your flag line is 70."
- When an order first reaches your flag line, its timeline says "Flagged: refusal risk …".
- In the board's side panel, under **Refusal risk**: tick **High**, **Medium** or **Low** to see only those orders. Each
  one shows how many orders it holds.
- On **New order**, in **Before you create it**: an estimate while you type, once there is a phone and an amount.

**High**, **Medium** and **Low** mean the same on every screen, **Home** and the call queue included: they follow your own
flag line.

A message that never reached the customer doesn't raise their score: only an unanswered one does.

## How the score is made

Every order starts at the **Starting point**, then each rule adds or takes away points:

| Rule | What it checks | Default points |
|---|---|---|
| **Starting point** | Every order starts here. | 20 |
| **First order** | The customer hasn't ordered from you before. | +15 |
| **Refused before** | Each earlier order refused at the door (two counted). | +25 each |
| **Cancelled before** | Each earlier cancelled order (two counted). | +10 each |
| **Didn't answer before** | Each earlier order where they never answered the confirmation (two counted). | +10 each |
| **Received before** | Each earlier delivered order (three counted). | −10 each |
| **Large order** | Twice your usual order amount or more (half the points at 1.5×). Until you have 20 cash-on-delivery orders, it counts from a fixed amount: 3,000 EGP, 500 SAR, AED or QAR, 40 KWD; other currencies have their own. | +15 |
| **Incomplete address** | The address isn't clear enough to deliver (see [Asking customers for their address](./address-capture.md)). | +15 (a third of it when little is missing) |
| **Address flagged** | An agent flagged the address to fix. | +10 |
| **Late at night** | Placed between midnight and 6 am. | +5 |

The score stays between 0 and 100. A prepaid order keeps only 30% of its score: there is little to lose.

The score is updated when the order changes (a new address, an unanswered confirmation…), and when another order of
the same customer ends (delivered, refused or cancelled).

## Change the rules

Owners and admins can change the rules. Supervisors and read-only members see "You can see the rules, but your role
can't change them."

1. Go to **Settings** › **Refusal risk**.
2. In **Flag orders from**, set your flag line, between 1 and 100, with the slider or the number box. Orders scoring
   this or more are flagged on the board and their timeline. The default is 70.
3. Under **Rules**, change the **Points** of any rule, between −50 and 50. **Default** shows the starting value;
   **Reset** puts it back, and **Reset all to default** puts back every rule.
4. In **Try it on an order**, pick a recent order to see its score with the points you are editing, before you save.
5. Choose **Save and rescore orders**. Trik shows "Saved. Open orders are being scored again."

Tips:

- If refused orders are your biggest cost, raise **Refused before** and lower the flag line.
- If you sell expensive items to loyal customers, raise the minus points of **Received before**.
- Finished orders keep their last score; only open orders are scored again.

## Let the score act by itself

The score can do more than warn. In **Settings** › **Confirmation** › **Risk actions** (if it is on for your workspace), choose a
score from which Trik asks for a deposit, calls first instead of WhatsApp, or holds the order until someone releases
it. The strongest action met wins, and it is checked again when the customer confirms. Details:
[Confirmation rules](./confirmation-rules.md#risk-actions).

## What each status means

On the board, with your own flag line and with the default of 70:

| Label | Score | With 70 |
|---|---|---|
| **High** | At or above **Flag orders from**: the order is flagged | 70 to 100 |
| **Medium** | Up to 20 points under the line | 50 to 69 |
| **Low** | Lower than that | 0 to 49 |

## Common problems

### Every new customer looks risky

**First order** and the **Starting point** add up for customers you don't know yet. Lower **First order**, or raise
your flag line.

### The score didn't change after I edited the rules

Choose **Save and rescore orders**: scoring open orders again takes a moment. Finished orders keep their old score.

### "Late at night" uses the wrong hours

Night hours follow your workspace's time zone, which is Cairo by default. Change it in **Settings** › **General** ›
**Time zone** ([Workspace settings](./workspace-settings.md)).

## Related guides

- [The call queue](./call-queue.md)
- [The confirmation board](./confirmation-board.md)
- [Asking customers for their address](./address-capture.md)
- [Results](./results.md)
