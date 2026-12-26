---
title: What your ads bring
description: Bring in what you spend on ads, and see which ad started chats, which chats became orders, and what was delivered.
order: 12.45
updated: 2026-12-26
---

# What your ads bring

## What it's for

An ad can fill your inbox and still lose money. This report follows each ad from the chat it started to the order that
was delivered, and puts what it cost beside what it sold.

Only owners and admins see it. An owner can also give it to a custom role.

The report is there if profit and ad spend are on for your workspace. Until then the **Ads** tab is missing from the reports, or
its page says why it is off.

## Bring in what you spend

You can connect an ad account, or import a file. If the page says **Connecting ad accounts isn't available yet. Import the
spend from a CSV.**, there is no connect button: [import a file](./ad-results.md#import) for now.

### Connect an ad account

1. Open **Settings** › **Message costs** › **Products and profit**.
2. Under **Ad spend**, choose **Connect an ad account**.
3. Choose the **Platform**, and write a **Label**, the **Account ID** and the account's **Currency**.
4. In that platform's own settings, create an access token that can read ads. Paste it in **Access token**.
5. Choose **Connect**.

Trik only reads the spend. It never changes your ads. It reads again every 6 hours, or when you choose **Sync now**. You
can connect 20 accounts.

<a id="import"></a>

### Import a file

1. Open **Reports** › **Ads**.
2. Under **Daily spend**, choose **Import a CSV**.
3. Choose the file: an export from your ads manager, or your own sheet with a day and an amount in each line.
4. Choose the **Platform** and the **Currency** if the file doesn't say them, then choose **Import**.

A file can have 20,000 lines and 4 MB at most. The same day and ad replace the older lines, so nothing counts twice.

## Read the results

1. Open **Reports** › **Ads** and choose the period, 92 days at most.
2. Under **Results per ad**, choose how to sort: by spend, **ROAS**, delivered orders or chats.

| Column | What it means |
|---|---|
| **Chats** | Customers who tapped the ad or the post, then wrote to you |
| **Orders** | Orders from those customers' phone numbers |
| **Delivered** | Those that were delivered |
| **Revenue** | The value of the delivered orders only |
| **Spend** | What the ad cost |
| **ROAS** | **Revenue** divided by **Spend**. Below 1, the ad costs more than it sells |
| **Cost per delivered** | What you paid in ads for each delivered order |

**ROAS** doesn't take off the product or the shipping. For that, see [Real profit per order](./profit.md).

## Common problems

### An ad shows "Spend incomplete"

A day of its spend is in another currency with no exchange rate. Choose **Add a rate** under **Exchange rates**, for the
missing day.

### A line under **Daily spend** says **Not counted**

A connected account already covers that platform and that day, so the file's line is kept but not added.

### The account stopped updating

Its access token ended. Choose **Connect again** beside the account in the settings and paste a new one. If the account
says **Not available yet**, import a file instead.

## Related guides

- [Real profit per order](./profit.md)
- [Chat links and the website button](./chat-links.md)
- [Reports](./reports.md)
