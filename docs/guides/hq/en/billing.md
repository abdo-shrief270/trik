---
title: Billing and codes
description: Read a workspace's subscription, usage, invoices, credit and currency, extend a trial, grant credit, apply a code, and create or stop partner and promotion codes.
order: 13
updated: 2026-12-24
---

# Billing and codes

## What it's for

Each seller workspace has its own plan. Trik HQ shows what a workspace pays and owes, and lets Finance and the Owner
help when billing goes wrong: a trial that needs more time, a goodwill credit, a partner's code.

| Who | What they can do |
|---|---|
| Anyone who can open **Workspaces** | Read the **Billing** tab: subscription, usage, invoices, payments, credit |
| Finance and Owner | **Extend trial**, **Grant credit**, **Apply code**, and the **Coupons** page |
| Owner | Change the currency a workspace is billed in |

Every one of these actions asks for a **Reason** and a fresh code from your authenticator app ("Confirm it's you"),
and is written to the audit log. You never see a seller's card number: only its
brand, last 4 digits and expiry.

Amounts are in the currency the workspace is billed in. Lab workspaces are never billed.

## Read a workspace's billing

1. Go to **Workspaces** and open the workspace.
2. Choose the **Billing** tab.

| Card | What it shows |
|---|---|
| **Subscription** | The status (**Trial**, **Active**, **Past due**, **Cancelled**, **Trial ended**), the plan and whether it is monthly or annual, when the trial or the term ends, a change that is waiting, the code in use, the open invoice, and the orders counted this period against the plan's bundle. **Full access** or **Limited** says what the seller can do: **Limited** means they cannot start new campaigns; orders still arrive and are confirmed. |
| **Invoices** | The newest 24, with what each is for, its total (and what was paid from credit) and the amount still due. |
| **Credit** | The balance, every grant (with its reason and who gave it) and every use on an invoice. A late payment on a replaced invoice, or more than was left on one, lands here by itself. Credit pays open invoices first, then the next ones. |
| **Payments** | The newest 20 attempts: a checkout or the saved method, and the gateway's failure code when one failed. |
| **Currency** | What the workspace is billed in and why, its country, and the countries of its WhatsApp numbers. |
| **Code** and **Saved payment methods** | The code in use, and the brand and last 4 digits of the saved card. |

A **Country mismatch** strip means the workspace's country and its WhatsApp numbers don't agree. Ask the seller before
changing anything.

"Billing has not started for this workspace" means the billing feature is not on for it, or nobody has opened its
billing page yet.

## Extend or reopen a trial

Use it when a seller needs more time to connect their number or store before paying.

1. On the **Billing** tab, in **Subscription**, choose **Extend trial**. The button is available while the status is
   **Trial** or **Trial ended**.
2. Enter **Days** (1 to 90) and the **Reason**, then confirm with your authenticator code.

On a running trial the days are added to its end. On a trial that ended without a plan, the trial reopens for that many
days from now and the workspace gets full access back. If the seller had picked a plan at a checkout they left, that plan is
billed when it ends. A workspace that already paid for a plan cannot go back to a
trial: grant credit instead.

## Grant credit

1. On the **Billing** tab, in **Credit**, choose **Grant credit**.
2. Enter the **Amount** in the workspace's billing currency (up to 100,000; piastres after a dot, for example 250.50)
   and the **Reason**, then confirm with your authenticator code.

The credit pays the workspace's open invoices at once, oldest first; what is left waits for the next invoices. Credit
cannot be taken back in Trik HQ, so check the amount before confirming.

A manual bank or InstaPay transfer is recorded this way: grant credit for the amount received and name the transfer
in the reason.

## Apply a code to a workspace

1. On the **Billing** tab, in **Code**, choose **Apply code**.
2. Enter the **Code** exactly as on the **Coupons** page, and the **Reason**, then confirm.

The code's own rules apply (its plans, expiry and maximum uses), and it replaces the code the workspace had. A code
works once per workspace; one that no invoice used is free again.

## Change the billing currency (owner)

The country of the workspace decides the currency. To override it, choose another one in **Bill this workspace in** on the
**Billing** tab, then give the **Reason** and your code. It applies from the next term. The running term and open invoices
keep their currency.

## Partner and promotion codes

**Coupons** (in the menu, under **Money**) lists the codes with their state: **Active**, **Stopped**, **Expired** or
**Used up**. Filter by state or plan, or search by code or partner. **Latest uses** shows which workspace took a code,
and whether the seller entered it or staff applied it.

### Create a code

1. **New code** is beside the list (on a phone, a button at the bottom).
2. Fill in:
   - **Code**: 3 to 40 letters, digits, `-` or `_`. It is stored in capitals and must be unique.
   - **Partner (optional)**: who it is for. Staff only.
   - **Kind**: **Percent off** (1 to 100) or **Fixed amount off** (then its **Currency**).
   - **Applies to**: **One invoice**, **Several invoices** (then **How many invoices**, 1 to 36) or **Every invoice**.
   - **Maximum uses (optional)**: how many workspaces can take it.
   - **Expires (optional)**: in Cairo time.
   - **Plans**: tick the plans it works with, or none for every plan.
   - **Reason**.
3. Choose **Create code** and confirm with your authenticator code.

A code comes off the plan price only, never the orders over the bundle, and is not applied to the charge for an
upgrade in the middle of a term.

### Stop a code

Choose **Stop** on its row, give the **Reason** and confirm. Nobody can redeem it any more; workspaces that
already took it keep its terms.

## Common problems

### "This workspace is not in a trial and its trial did not end without a plan, so there is nothing to extend."

The workspace has a paid plan, or was cancelled. Grant credit instead.

### "There is no such code, or it was stopped."

Check the spelling on the **Coupons** page. The other messages say why a code is refused: expired, used as many times
as it allows, not for this workspace's plan, or already used by this workspace.

### "Your role cannot do this. Billing actions are for Finance and Owner."

Ask someone in Finance, or an Owner.

## Related guides

- [Workspaces](./workspaces.md)
- [Overview and staff roles](./overview.md)
- [Audit log](./audit-log.md)
