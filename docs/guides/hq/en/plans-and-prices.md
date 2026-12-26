---
title: Plans and prices
description: Change what each plan costs and includes (orders, people, WhatsApp numbers, the daily broadcast limit), hide a plan, and what happens to sellers already on it.
order: 14
updated: 2026-12-26
---

# Plans and prices

## What it's for

Sellers choose from the plans on the **Plans** page (menu group **Money**): Starter, Growth and Pro at launch. The Owner
can change a plan's price, bundle and limits here without a release. Only the **Owner** role sees the page (permission
`platform.plans.manage`); Finance and Admin don't.

The list shows each plan's price, bundle, people and numbers, how many workspaces are on it and what they bring in a
month. Which features each plan has is on another page: select **Plans and features** at the top, and see
[Features and releases](./features-and-releases.md).

| Field | What it means |
|---|---|
| Name in Arabic, name in English | What sellers see on the billing page and their invoices |
| Monthly price | In Egyptian pounds |
| Discount when paid yearly | Percent off twelve months; the yearly price is worked out from it |
| Prices in other currencies | A monthly price and a price per order over the bundle for each currency. Leave both empty and the plan isn't sold in that currency |
| Orders included each month | The bundle |
| Price per order over the bundle | What each order over the bundle costs, billed at the end of the month |
| People | Seats on the team |
| WhatsApp numbers | How many numbers the workspace can connect |
| Daily broadcast limit | Campaign messages a day. A bigger campaign sends what fits today and the rest on the next days |
| On sale to new subscribers | Off hides the plan from new sellers |
| Order in the list | Smaller numbers come first |

The launch values:

| Plan | Monthly | Orders | Over the bundle | People | Numbers | Broadcasts a day | Yearly discount |
|---|---|---|---|---|---|---|---|
| Starter | EGP 499 | 300 | EGP 1.50 | 1 | 1 | 10,000 | 15% |
| Growth | EGP 1,499 | 1,500 | EGP 1.00 | 5 | 2 | 50,000 | 15% |
| Pro | EGP 3,999 | 5,000 | EGP 0.75 | 50 | 5 | 250,000 | 15% |

## The rule: changes apply to new subscriptions and renewals

A change never touches a seller's current month (or year). Each subscription keeps a copy of its plan's terms when
its term starts:

- New subscriptions (and a trial that ends and starts its first term) get the new terms at once.
- Sellers already on the plan keep their price, bundle, overage price, seats, numbers and daily broadcast limit
  until their next renewal. The month that is ending is billed at its old terms; the renewal invoice uses the new price.
- A seller who needs a change now (a bigger broadcast limit, for example): set a limit for their workspace instead
  (**Workspaces**, the workspace, **Channels and stores**, **Limits**). That applies at once and wins over the plan.

## Change a plan

1. Open **Plans**.
2. Choose **Edit** next to the plan. The form opens beside the list.
3. Change the fields, write a **Reason** (it goes in the audit log), and choose **Review changes**.
4. Check the list of what changes (before and after; the yearly price too when the price or discount changes).
5. Choose **Save changes** and enter a fresh code from your authenticator app.

Every save is written to the [audit log](./audit-log.md) as `billing.plan_changed`, with the fields before and after,
and raises the plan's version. Saving the same values again changes nothing.

## Hide a plan

Turn off **On sale to new subscribers**. The plan disappears from the billing page for new sellers and can't be
chosen; sellers already on it keep it and renew on it. The trial plan (Growth) can't be hidden: every new workspace
starts its trial on it.

## Good to know

- Prices are kept in piastres: EGP 1.50 is 150. The page converts for you.
- The public pricing page (trik.chat/pricing) doesn't read this page: a change here shows there only after the developer
  changes it on the site too and a release goes out.
- A workspace is billed in its country's currency, unless an owner overrides it on its **Billing** tab.
- The four limits (orders, people, numbers, campaign messages) can also be changed on **Plans and features**.
- If someone else saved the plan while you were writing, the page says so and shows the new values. Check them and save
  again.
- Codes and credits are on the [Billing and codes](./billing.md) page (Finance and Owner).
- With billing turned off for a workspace, its daily broadcast limit is Trik's standard 50,000 (or its own limit).

## Related guides

- [Billing and codes](./billing.md)
- [Features and releases](./features-and-releases.md)
- [Workspaces](./workspaces.md) (limits for one workspace)
- [Audit log](./audit-log.md)
