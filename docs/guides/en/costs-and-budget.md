---
title: WhatsApp costs and budget
description: See what your WhatsApp messages cost, set a monthly budget with alerts, and know a campaign's cost before you send it.
order: 12.6
updated: 2026-12-27
---

# WhatsApp costs and budget

## What it's for

Meta charges for WhatsApp messages, and it bills you directly: [Pay Meta for messages](./pay-meta.md) shows how to add your card. Trik counts every delivered message at Meta's price, so
you can see what you are spending, set a budget, and know what a campaign will cost before you send it.

All amounts are in **US dollars (USD)**, because Meta bills in USD. Trik also shows an amount in Egyptian pounds,
marked "estimate": it uses a fixed exchange rate and is there to help you read the number, not to match your bill.

Owners, admins, supervisors, marketers and read-only members see costs. Only owners and admins can change the budget.

Costs come with the reports. Until reports are on for your workspace, you don't see the cost pages. Ask Trik support.

## What costs money, and what is free

| Message | Cost |
|---|---|
| **Marketing** | A template with an offer or a campaign. Paid for each delivered message. |
| **Utility** | A template about an order: confirmation, shipping update. Paid, at a lower price. |
| **Authentication** | A login code. Paid. |
| **Service (replies)** | A reply you write within 24 hours of the customer's last message. Free while the number has free messages left this month. |

The price also depends on the country of the customer's number. You only pay for messages that are delivered.

<a id="free"></a>

## Free replies

- Each WhatsApp number gets free service messages every month. **Free replies left** shows
  what each number still has.
- When a customer comes from an ad and you answer within 24 hours, your messages to them are free for as long as Meta keeps that
  time open: up to 7 days. Trik counts 72 hours until Meta says the real end, with your first message to them.

In the inbox, the marker beside the reply box tells you where you stand:

| Marker | What it means |
|---|---|
| **Free** | A reply now costs nothing. It can also say how many free replies the number has left this month. |
| **Paid reply** | The number has used its free messages for the month. A reply is billed as a service message. |
| **Template needed** | The 24 hours are over. Send an approved template; it is billed by its category. |

## Read the cost meter

Three places show what this month's messages cost, against your budget if you set one:

- **Home** › **WhatsApp cost**: this month and today. **Cost report** opens the details.
- **Reports** › **Overview** › **WhatsApp budget**.
- **Reports** › **WhatsApp costs**, in the budget card: also which alerts were sent, what happens at 100%, and the
  free replies left on each number.

They update by themselves as messages are delivered.

## Read the cost report

1. Open **Reports** › **WhatsApp costs**.
2. Choose the period.

You see **Total cost**, **Messages delivered**, **Paid messages** and **Free messages**, then **Cost per day**, and
the cost **By kind of message**, **By who sent it** (**Campaigns**, **Automatic messages**, **Your team's replies**),
**By WhatsApp number** and **By customer's country**. On a phone these four are one card, **Where the cost went**, with
a button for each. **Day by day** lists the days, and **Meta's price per delivered message** at the bottom lists the
prices used.

Choose **Download CSV** for a spreadsheet of the period.

<a id="budget"></a>

## Set a monthly budget

1. Open **Settings** › **Message costs**, under **Selling**. If the page has two tabs, stay on **WhatsApp messages**.
2. Under **Monthly budget**, write the amount in dollars in **Budget per month**.
3. To limit one kind of message, turn on **Set a limit for each kind of message** and write the amounts.
4. Choose **Save budget**.

Leave **Budget per month** empty for no budget. The page also shows what was spent this month and, under **What Meta
charges**, the price of each kind of message by the customer's country.

What your products and deliveries cost is on the other tab, **Products and profit**. See
[Real profit per order](./profit.md#product-costs).

### Alerts

Owners and admins get a notice in Trik and an email at 50%, 80% and 100% of the budget, once each month. The same
happens for each limit you set. Once a budget is saved, **Alerts** shows which ones were already sent this month.

### Stop marketing campaigns when the budget is spent

Under **When the budget is spent**, turn on **Stop marketing campaigns at 100%**, then choose **Save budget**.

| With the switch on, this stops | This never stops |
|---|---|
| Sending a marketing campaign that would pass the budget | Replies to customers in the inbox |
| A scheduled marketing campaign that starts after the budget is spent | Order confirmations and shipping updates |
| The remaining parts of a marketing campaign sent over several days | Utility campaigns |

With the switch off, Trik only alerts you.

<a id="campaign-estimate"></a>

## See a campaign's cost before you send it

When you create a campaign, **Estimated cost** at the end shows:

- the total in USD and the estimate in pounds;
- the number of customers, and how many are free because they came from an ad;
- the cost for each country;
- **Your budget this month**: what is spent, and what will be left after this campaign.

It is an estimate. You only pay for messages that are delivered.

## Common problems

### "Your budget stops this campaign"

The campaign would take you past your budget, and **Stop marketing campaigns at 100%** is on. Choose **Change the
budget** and raise it, or go back and send to fewer customers.

### "This goes over your budget"

The campaign will still be sent, because your budget only alerts you. To stop campaigns at 100%, turn on **Stop
marketing campaigns at 100%**.

### A campaign shows "Didn't start" because of the budget

The month's budget was spent before the campaign's time. Raise the budget, or wait for next month, then send it
again.

### "Set a monthly budget or a marketing limit first: there is nothing to stop at yet."

**Stop marketing campaigns at 100%** needs a budget to measure against. Write an amount in **Budget per month**.

### The cost in Trik doesn't match Meta's invoice exactly

Trik counts by your workspace's time zone, and Meta by your WhatsApp Business account's. The first hours of a month
can fall on the other side. Meta's invoice is the one you pay.

## Related guides

- [Pay Meta for messages](./pay-meta.md)
- [Reports](./reports.md)
- [Real profit per order](./profit.md)
- [Campaigns and consent](./campaigns.md)
- [Message templates and the 24-hour window](./message-templates.md)
- [The inbox](./inbox.md)
