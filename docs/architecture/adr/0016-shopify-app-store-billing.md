# ADR 0016: Charge App Store shops through Shopify App Pricing

- **Status:** Proposed (design only: nothing is built; the owner decides)
- **Date:** 2026-12-24
- **Related:** ADR 0007 (plans include a bundle of processed orders), #337, `apps/api/modules/Billing`

## Context

An app in the Shopify App Store may charge only through Shopify: "Apps that use off-platform billing cannot be distributed through the
Shopify App Store" ([requirement 1.2](https://shopify.dev/docs/apps/launch/shopify-app-store/app-store-requirements), read 2026-12-24). A custom-distribution app (the pilots) has no such rule,
and neither do sellers who come to Trik without the App Store: they keep Trik's own plans and payments.

Shopify offers two ways ([billing](https://shopify.dev/docs/apps/launch/billing)):

- **Shopify App Pricing**, the default for new public apps: plans, trials and usage prices are set in the Partner Dashboard, Shopify shows the plan
  page and handles changes, proration and refunds of failed charges; the app asks the Partner API which plan a shop has (`activeSubscription`) and sends usage as
  App Events.
- **Manual pricing** with the Billing API, now called legacy: the app builds the plan page and creates every charge.

What it costs ([revenue share](https://shopify.dev/docs/apps/launch/distribution/revenue-share)): nothing on the first 1,000,000 USD over the app's life, then 15%; 2.9% processing on everything; 19 USD once to register.

What fits badly: prices are set in **USD** (shops billed in another currency see an estimate); Trik's launch plans are in EGP (Starter 499, Growth 1,499,
Pro 3,999, with a price for each order over the bundle). And a workspace is not a shop: it may have a Shopify shop, a WooCommerce one and
orders typed by hand.

## Options

| | For | Against |
|---|---|---|
| **A. Shopify App Pricing** | No plan page, proration or charge code to write; what review expects; usage prices match ADR 0007 | USD prices; the Partner API is a second source of truth to read |
| B. Billing API | Charges from our own catalogue, in our own flow | The legacy way; everything A gives has to be built and kept, and each mistake is a review finding |
| C. Free on the App Store, paid in Trik | No work | Forbidden: off-platform billing |
| D. Custom distribution only | No billing rule, no review | One app per shop, by hand, and no App Store page: the reason for #337 |

## Decision (recommended)

**A**, for workspaces whose first store came from the App Store app, and only for them.

1. **One payer per workspace.** `billing_subscriptions` gets a source: `trik` or `shopify`. Linking a shop through the App Store app to a workspace that pays nobody yet makes it `shopify`.
   A workspace already paying Trik keeps paying Trik; before the submission, ask Partner Support in writing whether such a shop may use the App Store app without a Shopify charge. Until they
   say so, treat the answer as no and don't let the two meet.
2. **The same three plans, priced in USD** in the Partner Dashboard, with HQ's USD prices as the source to copy from; the orders over the bundle as usage. The same names and limits, so one entitlement check serves both sources.
3. **Read, never guess.** A job asks the Partner API's `activeSubscription` when the page opens, on the `app_subscriptions/update` webhook (a signal, not an answer) and once a day, and writes the plan into the
   subscription's terms (`Plans::snapshot()`), so limits, the meter and reports work as they do now. A shop without a plan gets the trial, then Shopify's plan page.
4. **"Plan" in Shopify's menu** (drawn in SH3 to SH5) opens Shopify's own plan page. Until this is built the item is left out: an App Store page may not lead to Trik's checkout.
5. **In Trik**, Settings › Billing of a `shopify` workspace shows the plan and a link to Shopify, and no payment method.
6. **Uninstalling** ends the Shopify subscription at once: the workspace falls to what an expired subscription is today, its data untouched.

## Consequences

- App Store shops pay by the invoice they already pay, and Trik writes no charge code for them.
- Two sources of subscriptions: reports and HQ must show which, and revenue in USD arrives from Shopify, not from invoices of ours (tax and invoicing in Egypt: ask the accountant).
- A price is changed in two places, HQ and the Partner Dashboard. A daily check that compares them is part of the work.
- Needed before building: USD prices, a Partner API client (its token in the vault), and Partner Support's answer to step 1.

## Questions for the owner

1. USD prices of the three plans and of an extra order.
2. The trial's length on the App Store (Shopify counts it, and again after a reinstall unless told otherwise).
3. May a workspace with an App Store shop also connect other stores? Recommended: yes, the bundle counts every order.
