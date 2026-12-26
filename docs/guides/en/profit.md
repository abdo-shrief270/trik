---
title: Real profit per order
description: Enter what your products and deliveries cost, and see what each order, each product and each day really leaves you.
order: 12.4
updated: 2026-12-26
---

# Real profit per order

## What it's for

Sales are not profit. Trik takes the product, the shipping, the returns, the ads, the messages and the fees off every
order, and shows what is left.

Only owners and admins see profit. An owner can also give it to a custom role.

Profit is there if it is on for your workspace. Until then there is no **Products and profit** tab in the settings, and the
**Profit** report is missing or says why it is off.

<a id="product-costs"></a>

## Enter what your products cost

1. Open **Settings** › **Message costs**, under **Selling**. The page is called **Costs**.
2. Choose the **Products and profit** tab.
3. Under **Product costs**, choose **Add a cost**.
4. Write the **SKU** exactly as it is in your store, the **Cost** and the **Currency**.
5. In **From the day**, choose the day the cost starts. For older orders, choose an older day.
6. Choose **Save cost**.

For many products, choose **Import a CSV**. The file needs a SKU and a cost in each line, and can have a date and a
currency.

When a price changes, choose **New cost** beside the product. Orders from that day use the new cost. Older orders keep
theirs.

## Enter the other costs

Under **Costs Trik assumes** on the same page, fill in what applies to you, then choose **Save changes**:

- **Shipping, per parcel**: used while the courier's own fee isn't known.
- **A return, per parcel**: leave it empty if it costs the same as shipping out.
- **Courier's cash-on-delivery fee**: a percent, a fixed amount, or both.
- **Online payment fee**: for orders paid online.
- **Count WhatsApp message costs**: shares each day's messages among that day's orders.

If you pay for something in another currency, choose **Add a rate** under **Exchange rates**. For ads, see
[What your ads bring](./ad-results.md).

## See the profit

- **Reports** › **Profit**: net profit, return costs, profit per day, **From sales to profit** and **Products by net
  profit**.
- **Home** › **Profit this month**.
- An order's page, the order in a chat, and the **Net profit** column of the orders list.

Until you enter a product cost, all of them show "–" instead of a number: sales without costs are not a profit. Choose the
"–" or **Add product costs** to enter them. A report doesn't compare with an earlier period that had no costs either.

| The order | What counts |
|---|---|
| Delivered | Its total, minus the product and every other cost |
| Refused at the door | No sale and no product cost, but shipping, the return, ads and messages |
| Cancelled | Only its share of ads and messages |
| Still open | What it will leave if it is delivered, marked **est.** |

## Common problems

### The profit is marked as an estimate

The order is still open, or a cost is missing. The order's page names what is missing. An empty cost counts as 0, so
the profit looks higher than it is.

### The profit is "–"

No product of this order, or of this period, has a cost yet. Choose **Add product costs**. A product that really costs
nothing needs a cost of 0.

### A product shows as "No product code"

Its orders have no SKU, so Trik can't find its cost. Add the SKU in your store.

### I added a cost and the report didn't change

Trik works the days out again in the background. Wait a few minutes. Also check **From the day**: orders before it
don't use the cost.

## Related guides

- [What your ads bring](./ad-results.md)
- [Compare couriers](./courier-report.md)
- [WhatsApp costs and budget](./costs-and-budget.md)
- [Reports](./reports.md)
