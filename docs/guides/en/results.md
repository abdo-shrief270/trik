---
title: Results
description: See how Trik changed your refusals, confirmations and cancellations compared with before, and read the confirmation report.
order: 12
updated: 2026-12-15
---

# Results

## What it's for

**Results** compares your cash-on-delivery orders before Trik and with Trik, from your orders' own statuses. It answers
the question that matters: are fewer orders refused at the door?

Owners and admins see **Results** (custom roles need the reports permission). **Home** also shows a short card,
**Your results with Trik**, with **See the results**.

Where **Reports** is turned on, the menu shows **Reports** instead of **Results**: open **Reports**, then choose
**Results** under **More reports**. The other reports are explained in [Reports](./reports.md).

<a id="measured"></a>

## How results are measured

- **Go-live**: the day Trik started confirming for you. By default it is **your first WhatsApp confirmation**. You can
  set another date.
- **Before**: the days just before go-live (90 by default; you choose 30 to 180).
- **With Trik**: from go-live until today.

For each period Trik shows three rates:

| Rate | How it is counted |
|---|---|
| **Refused at the door** | Refused orders out of those that reached the door (delivered + refused). |
| **Confirmed** | Confirmed orders out of decided orders (confirmed + cancelled). |
| **Cancelled** | Cancelled orders out of decided orders. |

The difference shows in points ("pts"), for example "−8 pts".

Below, **Orders** counts each status since go-live (**Placed**, **Confirmed**, **Cancelled**, **Shipped**,
**Delivered**, **Refused at the door**, **Still waiting to confirm**) and **Time to confirm (median)**.
**Last 14 days** shows the same day by day.

Numbers follow the statuses your store reports. Delivered and refused orders show up as your courier updates the
store, so the most recent orders are still on their way: give it two weeks before you judge.

## Set the go-live date

1. In **Results**, under **Go-live**, choose **Change** (or **Set the date**).
2. Pick **Went live on**, and the length of the **Compare with** period.
3. Choose **Save**. **Use the first confirmation** goes back to the automatic date.

Pick the day your team really started using Trik, so the "before" period is clean.

## Download the weekly spreadsheet

Choose **Weekly spreadsheet**. Trik downloads a CSV file with one row per week, to open in Excel or Google Sheets.

## Read the confirmation report

Choose **Confirmation report** at the top of **Results**. For the period you pick (**Last 7 days**, **Last 30 days**,
**Last 90 days**), it shows:

- **Confirmation rate**: confirmed out of decided orders;
- the median time to confirm, and how fast 9 in 10 orders were confirmed;
- **Confirmed within an hour** and **Still waiting**;
- **Who confirmed**: **The customer, on WhatsApp**, **Your team**, **By phone** or **By SMS**;
- **Why orders were cancelled**: the reasons your team picked when cancelling;
- **Day by day**: confirmed, cancelled and still open orders for each day.

## What each status means

| Label | What it means |
|---|---|
| **Before** | The period before go-live. |
| **With Trik** | Since go-live. |
| **No results yet** | Trik hasn't confirmed any order yet, or no order has reached the door. |

## Common problems

### "No results yet"

Turn on order confirmation (**Set up confirmation**). Results start with your first WhatsApp confirmation, or the date
you set.

### "Refused at the door" stays at 0

Your store doesn't report delivered and refused orders yet, or your courier hasn't updated them. Check that your
courier updates the order status in your store.

### The "before" numbers look wrong

The before period may include days when you weren't selling much, or when you already confirmed by phone. Change the
go-live date or the **Compare with** length.

### Why orders were cancelled shows "No reason given"

Your team cancelled without picking a reason. Ask them to choose one in **Why is it cancelled?**.

## Related guides

- [The confirmation board](./confirmation-board.md)
- [Confirmation rules](./confirmation-rules.md)
- [Refusal risk](./refusal-risk.md)
- [Reports](./reports.md)
