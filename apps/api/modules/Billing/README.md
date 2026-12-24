# Billing

Plans, the order bundle, idempotent usage metering, invoices, local payment methods, the data export on exit.

**Phase:** Launch  ·  **Table prefix:** `billing_`  ·  **Feature flag:** `billing` (`FEATURE_BILLING`, default `none`)

The flag gates the seller endpoints, the hourly cycle (trial emails, invoices, charges) and the campaign gate. The
usage meter always runs, so a workspace's history is there the day billing is turned on. The public plan catalogue
and Trik HQ's billing pages are not behind the flag.

## Plans (#147, #148): in the database, edited in Trik HQ

The catalogue is the catalog table `billing_plans` (one row per plan: names in Arabic and English, monthly price,
included orders, overage price, seats, numbers, daily broadcast limit, annual discount, on sale or hidden, order,
version). Money is integer minor units of its currency (1 EGP = 100 piastres), never floats. Prices per currency:
see "Currencies" below. The migration seeds the launch prices once
(`on conflict do nothing`); after that only Trik HQ changes them. `Application\Plans` is the single reader (cached with
`Generational`, invalidated in the edit's transaction).

| Plan | Monthly | Orders included | Each order over | Seats | Numbers | Broadcasts a day |
|---|---|---|---|---|---|---|
| Starter | 499 EGP | 300 | 1.50 EGP | 1 | 1 | 10,000 |
| Growth | 1,499 EGP | 1,500 | 1.00 EGP | 5 | 2 | 50,000 |
| Pro | 3,999 EGP | 5,000 | 0.75 EGP | 50 | 5 | 250,000 |

Annual: 12 months less the plan's discount (15% at launch, `intdiv(monthly × 12 × (100 − discount), 100)`), paid up
front; its overage is billed monthly. Seats and numbers are shown, not enforced yet (follow-up). The daily broadcast
limit is enforced (`BillingGate::planBroadcastLimit()`, read by `PlatformAccountLimits` as the workspace's baseline
where billing is on; an HQ override wins).

**The rule: a change never touches a running term.** Each subscription keeps a copy of its plan's terms
(`billing_subscriptions.terms`, jsonb) taken when a term starts (`Plans::snapshot()`: the trial, the first term, each
renewal, an upgrade). Invoices, the usage meter, the bundle and the daily broadcast limit read that copy
(`Plans::forSubscription()`). So a new price reaches new subscriptions at once and existing ones at their next renewal;
the period that ends is billed (overage) at its old terms. A hidden plan (`active` false) is not offered or choosable;
subscribers on it keep it and renew on it. Once a subscription is cancelled or expired, the daily broadcast limit is
the lower of the default (`BROADCAST_DAILY_CAP`) and its last terms' limit (`AccessCache::planBroadcastLimit`, #554). The trial plan can't be hidden (409 `plan-trial-hidden`).

**Trik HQ** (`platform.plans.manage`, the Owner role only; Finance has `platform.billing.manage`, not this):
`GET /v1/admin/billing/plans` and `PATCH /v1/admin/billing/plans/{plan}` (`PlanEditor`; a fresh step-up, a `reason`,
only the fields sent, integers strict, unknown fields 422). Each change bumps `version` and writes
`billing.plan_changed` to the HQ audit log with the fields before and after.

## Currencies (#147, owner decisions 2026-12-18)

Plans are priced in **EGP, SAR, AED and USD** (`Plans::CURRENCIES`), integer minor units of each (halalas, fils,
cents). EGP is the plan row's own `monthly_price` / `overage_price` (as before: one source, which the previous release
edits too); SAR, AED and USD are rows of `billing_plan_prices` (catalog, every database, like `billing_plans`), set by
owner staff in HQ with `prices` on `PATCH /v1/admin/billing/plans/{plan}` (`{monthly_price, overage_price}` or `null`
to stop selling in a currency; EGP can't be removed). No Gulf or USD prices are seeded: until HQ sets them, nothing is
offered in those currencies. Seats and numbers have no add-on price today, so there is nothing to price per currency.

- **The billing currency** of a workspace (`Application\BillingCurrencies`, owner decision 2026-12-18) follows its
  **country** (Settings → Localisation): Egypt EGP, Saudi Arabia SAR, the UAE AED, else `billing.fallback_currency`
  (USD: Kuwait, Qatar, Bahrain, Oman). The display currency of Settings → Localisation (prices shown to customers) no
  longer affects billing: a seller could pick a cheaper one. In order (`source`):
  1. `override`: owner staff set it per workspace in Trik HQ (`PUT /v1/admin/workspaces/{ws}/billing/currency`, one of
     the four or `null` to clear; `platform.billing.currency`, owner only; a fresh step-up, a reason, audited
     `billing.currency_overridden` with the billing currency before and after). On a workspace without a subscription it
     starts no trial (#591 follow-up): it waits in `billing_currency_overrides` (shard, row-level security) and
     `Subscriptions::ensure()` moves it onto the row it creates (both under a transaction-scoped advisory lock, so an
     override set while the trial starts is never left behind; audited `applies_at: subscription_start`);
  2. `locked`: once the workspace has had a paid (non-trial) term or a paid invoice, the currency it was billed in then
     (`billing_currency`, `billing_currency_locked_at`, set by `Subscriptions::save()` / `invoicePaid()`): a country change
     no longer moves it, only HQ can;
  3. `previous`: what the workspace was billed in before this rule (#591's backfill), while its country is the one it
     had then (`billing_currency_country`). Since the owner decision of 2026-12-21 only paid subscriptions keep a pin:
     migration `2026_12_31_000610` (`CountryRuleBackfill`, re-run with `php artisan billing:currency-follow-country`)
     removed it from every unpaid, unlocked subscription (a trial, or one that ended or was cancelled without a
     payment), which now follows its country; a trial without a chosen plan took its trial terms in that currency. Each
     move is audited (`billing.currency_changed`, `reason` `country_rule`); locked or paid ones were untouched;
  4. `country`.
  The state is on the subscription row (shard); a workspace without one follows its country. A country change is
  audited in the workspace log when it touches billing (`billing.currency_changed`: it moved; `billing.currency_kept`:
  locked or overridden), from the `Workspaces\WorkspaceCountryChanged` event after the settings commit; the rule is read
  from the row, so a lost event loses only the audit line. HQ's workspace billing shows it all (`billing_currency`:
  currency, source, country, the country's currency, override, locked at); the seller's subscription shows
  `billing_currency` {currency, source}, the offer `meta.workspace_billing_currency`. These are resolved from the
  subscription row already read (`BillingCurrencies::describeSubscription`): the summary, the offer and HQ's page read
  the row and the workspace's settings once each (#591 follow-up, a query-count test guards it).
- **Country mismatch (owner decision 2026-12-21):** HQ's workspace billing has `country_check`: the declared country,
  the calling-code country of each connected WhatsApp business number (`WhatsApp\Application\NumberDirectory::
  businessPhones()`, never the test number) and `mismatch` when one differs (a calling code outside the countries Trik
  knows counts as different). A signal for staff only: nothing changes by itself. Applies from the next term: a
  running paid term keeps its currency (below).
- **Offered:** a plan without a price in that currency is not offered to it (`GET /v1/billing/offer`, the 422 on
  choosing it). The public catalogue takes `?currency=`; without it (owner decision 2026-12-21) the visitor's country
  from Cloudflare's `CF-IPCountry` (`billing.visitor_country_header`; two letters only, `XX` and anything else ignored)
  picks that country's billing currency (`BillingCurrencies::ofCountry`) when plans are offered in it, else EGP
  (`Plans::visitorCurrency`). `meta.currency_source` says which (`query`, `country`, `default`). A list chosen by
  country is `Cache-Control: private, max-age=300` with `Vary: CF-IPCountry` (a shared cache must never hand one
  country's prices to another); one asked for is `public, max-age=300` (`private` on a call from the seller app's origin: it carries the session and XSRF cookies). The header only picks which public prices are
  shown: Cloudflare sets it and the origin only accepts Cloudflare.
- **The subscription's currency** (`billing_subscriptions.currency`, existing rows EGP) is taken with its terms
  (`Plans::snapshot`): the trial, the first term, each renewal, a new term after an end. A paid term that runs keeps
  its currency: an upgrade is priced in it. A renewal after the workspace changed currency moves to the new one; the
  month that ended is then billed on its own `overage` invoice in the old currency (never two currencies on one
  invoice). A plan no longer sold in either currency renews at the copy the subscription has. A **pending downgrade**
  to a plan not sold in the billing currency is never dropped silently (#590 follow-up): the term renews on the current
  plan and interval, `renewal_note` (`pending_plan_not_sold`: plan, kept, currency, at) shows on the subscription until
  the next plan choice or renewal, the workspace log gets `billing.pending_change_kept` and the owners an email
  (`plan_change_kept`, after commit). A trial plan not priced
  in the workspace's currency keeps its EGP terms during the trial (nothing is invoiced then).
- **Invoices, proration, dunning, payments** are in the subscription's currency (the invoice's `currency`, the
  payment's, the gateway's amount check). Old copies of terms without a currency read as EGP.
- **Credit** has a currency (`billing_credits.currency`, existing EGP): it pays only invoices in it. HQ grants credit in
  the subscription's currency unless it says another (`currency`); HQ shows every balance.
- **Codes:** a fixed code has a currency (`billing_coupons.currency`, EGP when HQ leaves it out, as before) and is
  only redeemed by a subscription billed in it (422 `coupon-invalid`, `reason` `wrong_currency`); a fixed code already
  on a subscription waits, without counting down, for an invoice in its currency. Percent codes work in any currency.
- **VAT follows the invoice's currency** (owner decision 2026-12-22, `Application\Vat`; it replaced the country rule of
  2026-12-21): when `BILLING_VAT_ENABLED`, every **EGP** invoice carries Egyptian VAT (14%) whatever country the
  workspace declares (an EGP-locked Egyptian seller who declares Saudi Arabia, a workspace HQ bills in EGP), on the
  total after a code (start, renewal, overage, proration: all through `Invoices::issue`). SAR, AED and USD invoices
  carry their own rate, 0 until Trik registers there: per currency in `billing.vat.rates` (EGP 1400, SAR, AED and USD
  0). Credit pays the invoice's total as issued. The public list's `meta.vat` is the listed currency's rate.
  Gulf VAT (KSA 15%, UAE 5%, registration, the invoice's tax details) is a later owner decision: config only.

## Extra orders: allow, cap or block (#147)

The owner chooses what happens past the plan's bundle (`PUT /v1/billing/overage`, `billing.subscription.manage`,
audited `billing.overage_changed`; `billing_subscriptions.overage_mode` / `overage_cap`):

| Mode | Billed | New confirmations |
|---|---|---|
| `allow` (default) | every extra order at the overage price | always |
| `cap` + N | at most N extra orders a period | stop once the bundle + N orders are used |
| `block` | none | stop at the bundle |

A stopped order is not sent for confirmation: `ConfirmationEngine::start` asks `BillingGate::confirmationBlocked()`
and writes `confirmation_skipped` (`plan_limit`) on its timeline; it waits for a person on the board. Only for a paid
term (active, past due) where `billing` is on: the trial never stops confirmations. Orders are still counted by the
meter; the period's invoice bills the extra orders the setting let through. A change during the period applies from
then on: `billing_subscriptions.overage_carry` keeps the orders counted and the extra orders billable at the last change
(`{period_start, used, billed}`, ignored once the period changes), so lowering the setting before the period closes
doesn't drop the extra orders already confirmed, and raising it doesn't bill the ones held back
(`Invoices::billableOverage`, `overageReached`; the usage endpoint and the gate use the same rule). The check is one
cached state read (`billing-access-v4`); only with cap or block (in a paid term) it then decides **on the row, under its
lock** (#590 follow-up: race-safe) in three statements (billing polish 2026-12-22, two fewer than #598): the
subscription row is locked (`for update`, a short transaction on the shard); one statement counts the order on the meter
(idempotent: `on conflict do nothing`, the order's own `counted_at` from the insert or from its row in the same
statement, so an order already counted gets no new row version; follow-up 2026-12-22: only when the statement's
snapshot can't see a row another worker just counted, or the order is the store's history, the count is asked again in
a statement of its own) and counts the period's orders that count before it
(`UsageMeter::recordAndCountBefore`): those already let through (`billing_usage.gate` = `allowed`), those **not sent
for confirmation** (`unsent`, whenever they entered), and the undecided ones (not decided yet) that entered Trik before
it (by `counted_at`, then order id); the third writes the decision on the meter (`gate`) under the same lock. Held-back
orders (`blocked`) and undecided orders that entered after it don't count. With cap or block, an order the
confirmation engine doesn't send (not COD, the engine off, a blocked customer, an old order) is marked `unsent` by
`UsageListener::afterConfirmationStart`, a listener registered once the app has booted so it runs after the engine's
own in the same synchronous dispatch (an order the gate didn't decide was not sent). An order whose decision the gate
just wrote in this request or job is skipped without a statement (`DecidedOrders`, a scoped hint; follow-up
2026-12-22), and a decision that doesn't change `gate` (a redelivery) writes nothing. So an order not sent that entered
between an order and its decision counts against it, and no confirmation goes out past the bundle + the cap (#598
review). A decision that runs before an order's mark counts it as undecided, by when it entered. So orders confirmed at the same moment can't take more than the bundle plus the cap, and
two orders at the boundary can't both be held back while the cap still has room. Held-back orders are counted on the
meter (`used`) but not billed: the invoice, the usage figures (`overage.held_back`) and a setting change's carry use
`UsageMeter::billable()` (every counted order but the held-back ones). One workspace's cap decisions run one at a time
(a few milliseconds each); with allow nothing is locked.

## Lifecycle

```
trialing ──plan chosen, trial ends, paid──▶ active ──renewal fails──▶ past_due ──paid──▶ active
   │                                          │                         │
   └──trial ends, no plan──▶ expired          └──cancel at period end──▶ cancelled ◀──30 days unpaid
                               └──plan chosen and paid──▶ active
```

- **Trial (#150):** 14 days on Growth with 100 orders included, no charge for orders over that. It starts when the
  workspace is created (or at its first billing read for an older workspace). Reminders at 3 days and 1 day before
  the end (once each), and an email when it ends.
- **Choosing a plan** during the trial records it; the first term starts when the trial ends: charged to the saved
  method, or the invoice waits (past_due, `invoice_due` email). `start_now` ends the trial at once with a checkout;
  leaving that checkout keeps the trial, the plan chosen last is billed at its end, and a code typed there is used on that bill
  (HQ reopening an expired trial keeps that plan too).
- **Expired / limited:** the least harmful end state. Orders keep coming in and being confirmed, scheduled and running
  campaigns carry on, the app shows a banner (`access.state = limited`, `access.reason`), and **new campaigns** are
  refused with 402 `billing-required` (`reason`: `trial_ended`, `payment_overdue`, `cancelled`). The gate is
  `App\Support\Billing\BillingGate` (`AccessCache`, Generational cache `billing-access`, bumped on every change).
- **Changes (#151):** owners only (`billing.subscription.manage`; admins have `billing.subscription.view`).
  - An upgrade (a dearer monthly price, same interval) applies at once and charges
    `(new − old) × seconds left ÷ seconds in the term`, rounded down to the piastre; codes are not applied to it.
  - A downgrade or an interval change waits for the end of the term. No refunds.
  - Choosing the current plan drops a pending change. While past_due: 409 `billing-past-due` (pay first).
  - Cancel = at the end of the term; resume before then. Ended: `cancelled`, limited.
- **Dunning (#149):** a failed renewal → past_due and a `payment_failed` email; retries 1, 3 and 5 days later
  (saved method); full access for 7 days of grace, then limited; cancelled after 30 days unpaid. Paying the open
  invoice at a checkout (`POST invoices/{id}/pay`) clears it.

## Usage meter (#152, ADR 0007)

`billing_usage` has one row per (workspace, order): `insert … on conflict do nothing`, so webhook replays,
re-imports and backfills never count twice. The `OrderChanged` (created) listener records new orders; the cycle runs
`UsageMeter::reconcile()` over the period before billing it, so an order the listener missed is still billed. An
order placed more than 7 days before it entered Trik is history (the store backfill) and isn't counted. A counted
order stays counted if it is cancelled or deleted.

## Invoices (#371)

Kinds: `start` (the first term), `subscription` (each renewal: plan + last period's overage), `overage` (monthly, on
an annual plan), `proration`. Numbers `TRK-<year>-<000001>` from the catalog sequence `billing_invoice_numbers`
(unique, gaps possible). Due in 7 days. VAT is off by default (`BILLING_VAT_ENABLED`; when on, 14% on EGP
invoices whatever the declared country, rounded half up per invoice; see Currencies). Credit (granted in HQ) pays invoices first. The printable HTML view is escaped and served with a strict
CSP; it prints the organization's billing contact (email, company name, tax id) and the issuer
(`BILLING_ISSUER_NAME`, `BILLING_ISSUER_ADDRESS`, `BILLING_ISSUER_TAX_ID`). Every invoice has one currency (the
subscription's); Gulf VAT is a later owner decision (see Currencies). Plans stay per workspace; the
organization page lists every workspace's plan, usage and invoices for owners and the `billing` organization role.

## Codes (#292)

`billing_coupons` (catalog, made in HQ): percent or fixed, `once` / `repeating` (N invoices) / `forever`, optional
expiry, maximum uses and plans. They come off the plan line only. One use per workspace; redeemed in a catalog
transaction (row lock) before the workspace's subscription changes; if that change then fails, the use is given back
(`Coupons::release`). It is given back too when the code leaves the subscription before any open or paid invoice used it: another code
took its place, or the plan chosen instead is not one of the code's plans. Refusals: 422 `coupon-invalid` with `reason`
`unknown`, `expired`, `used_up`, `not_for_plan`, `already_used`, `wrong_currency` (a fixed code in another currency, #147).

## Payments (#149)

`Application\Contracts\PaymentGateway`: `checkout()` (a hosted page), `charge()` (a saved method), `parseWebhook()`
(→ paid / failed). `BILLING_GATEWAY` picks it.

- **FakeGateway** (development, CI, the System Lab): refused when `APP_ENV=production` (503 `gateway-unavailable`,
  its webhook 401, `fake-complete` 404). Its checkout URL is `{FRONTEND_URL}/settings/billing/fake-checkout?payment=<id>`,
  which calls `POST /v1/billing/payments/{id}/fake-complete`. Saved tokens starting `fake_decline` are declined. Its
  webhook is signed with `X-Fake-Signature` (HMAC-SHA256, `BILLING_FAKE_SECRET`).
- **Paymob, Fawry, InstaPay:** stubs that refuse every call, until there are merchant accounts:
  - *Paymob* (cards, wallets): Accept API intention → hosted checkout; saved-card tokens (`card_token`) for renewals;
    the HMAC on the transaction callback; amounts already in piastres.
  - *Fawry* (reference codes, cards): charge request with a signature (merchant code + secure key); card tokens for
    renewals; payment notifications v2 with their signature. A reference code is paid later: invoice stays open.
  - *InstaPay*: no merchant API for subscriptions today; at most a manual transfer with a reference that staff mark as
    paid (HQ credit), or through a gateway that offers it (Paymob).
- Checkout pages are allow-listed (follow-up 2026-12-22): the URL a gateway answers must be https on a host listed in
  `billing.checkout_hosts.<gateway>` (exact host, no port or user info; `BILLING_CHECKOUT_HOSTS_<GATEWAY>` replaces a
  list; the defaults for Paymob and Fawry are to be confirmed with the merchant accounts, InstaPay's is empty). The fake
  gateway's page must be on FRONTEND_URL's host. Anything else: the payment fails (`checkout-url-rejected`), the
  rejection is reported, the seller gets 503 `gateway-unavailable` and no URL is stored or returned.
- Webhooks: `POST /webhooks/billing/{gateway}` (throttled per IP, 600 a minute, like the payment and courier webhooks); the payment's workspace is found with the definer function
  `billing_payment_workspace(uuid)` on each shard. Settling is idempotent (a replay or a late failure after paid
  changes nothing; a success after a decline on the same checkout counts). A real gateway must report the amount and
  currency collected (`GatewayEvent::$amount`, `$currency`): a paid event that doesn't match the payment is recorded
  as failed (`amount_mismatch`) and reported. Saved tokens are encrypted at rest (`EncryptedColumns`).
- Money is never kept without a trace: a payment for an invoice that is no longer open (two checkouts, a checkout and
  a charge, or a voided start invoice) becomes credit and pays the open invoices, and so does what a payment was over the
  amount left (credit paid a part of the invoice while the payer was at the checkout); credit applied to an invoice that is
  voided goes back to the balance. A saved-method charge is not started while another for the same invoice is pending
  (15 minutes). Locks are taken in one order: the subscription, the payment, the invoice.
- The checkout call happens in the request (the seller needs the URL); renewals and retries are queued
  (`ChargeInvoice`, unique per invoice).

**Was it paid?** A checkout returns the payer to `/settings/billing?payment=<id>`, and that address proves nothing:
`GET /v1/billing/payments/{payment}` (`billing.subscription.view`) says what the gateway's signed event left (`pending`,
`paid`, `failed`, and the invoice's status).

**HQ credit and trial.** `POST …/billing/credits` and `…/billing/trial` honour an `Idempotency-Key` like every write: a
retry answers the first result and grants nothing more. HQ's screen must send one per confirmed dialog.

## Data export (#153)

Owners only (`billing.exports.create`): `POST /v1/billing/exports` (202, 3 a day, 429 `export-limit`) queues
`BuildDataExport`, a zip of CSVs (orders, order items, contacts, conversations, messages metadata without bodies,
campaigns) with a formula-injection guard, and emails a link to the requester. The file is kept 72 hours
(`BILLING_EXPORT_DISK`, default `local`), then deleted by the cycle; after that the download is 410
`export-unavailable`. **Production:** the API and the queue workers must share that disk (a shared volume or S3).

## Trik HQ

`GET /v1/admin/workspaces/{ws}/billing` (`platform.workspaces.view`): the subscription, usage, invoices, credit.
With `platform.billing.manage` (Finance, Owner), a fresh step-up code and a reason, all in the HQ audit log:
extend a trial (`billing.trial_extended`, reopens an expired one), grant credit (`billing.credit_granted`, pays open
invoices), apply a code (`billing.coupon_applied`), make and stop codes (`billing.coupon_created`,
`billing.coupon_deactivated`). With `platform.billing.currency` (owner staff only), set or clear the workspace's billing-currency override
(`billing.currency_overridden`, see Currencies).

For the refreshed HQ screens (ui-refresh H15, H16; `BillingStats`):
- `GET /v1/admin/billing/plans` also gives each plan's `subscriptions` by status and `monthly_revenue` per currency
  (minor units: the monthly price from each subscription's own terms, a yearly one at its discounted twelfth, active
  and past-due only, before codes), and `meta` adds them up. From `admin_plan_subscribers()` on every shard; lab
  workspaces left out.
- `GET /v1/admin/billing/coupons/uses` (`platform.billing.manage`): the latest redemptions (code, workspace, when) from
  `admin_coupon_uses()` on the catalog, with the staff member who applied one from HQ (`billing.coupon_applied`), null
  for a seller at checkout. "Saved so far" per use is not computed (it would need every invoice since).

## The cycle

`billing:cycle` (hourly, one server, no overlap) loops over each shard's owner connection for workspaces with work
due, skipping lab (sandbox) and suspended workspaces and those without the flag, then runs `BillingCycle` inside
each workspace: reminders, trial end, closing periods (renewal, overage, pending changes, cancel at period end),
dunning, export expiry. Each step is idempotent (invoice idempotency keys per period).

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `App\Support\Billing\BillingGate` | `restriction($workspaceId)`: null or the reason new campaigns are refused; `confirmationBlocked($workspaceId, $orderId)`: the overage setting stops a new confirmation |
| `Application\UsageMeter` | `record()`, `reconcile()`, `count()`, `billable()`, `byDay()`; the cap's `recordAndCountBefore()`, `decide()`, `markUnsent()` |
| `Application\Plans` | the catalogue (the only reader of `billing_plans` and `billing_plan_prices`), `offered($currency)`, `billingCurrency($workspaceId)`, `forSubscription()` / `snapshot()` for a subscription's own terms |
| `Application\BillingCurrencies` | the billing currency and its source (`describe()`, `describeSubscription()`, `current()`, `ofCountry()`), the payment lock, HQ's override waiting for a subscription |
| `Application\Vat` | the VAT rate of an invoice and of a currency's listed prices (`rate($currency)`) |
| `Application\CountryRuleBackfill` | moves unpaid, unlocked subscriptions to the country rule (the migration, `billing:currency-follow-country`) |
| `Application\PlanEditor` | Trik HQ's plan list and edit (audited) |
| `Application\FeaturePlans` | `App\Support\Features\WorkspacePlans` for feature flags v2: the plan of a workspace (`trial` while trialing; running subscriptions only) through the definer functions `billing_feature_plan()` / `billing_feature_plans()`; `AccessCache::invalidate()` also invalidates the workspace's feature state |
| `Application\Contracts\PaymentGateway` | a payment provider |

## Events

| Emits | Listens to |
|---|---|
| — (emails: `BillingNotice` trial_ending, trial_ended, invoice_due, payment_failed, payment_received, export_ready, plan_change_kept) | `Orders\OrderChanged` (created) → the meter, then (after the confirmation engine) the `unsent` mark with cap or block; `Workspaces\WorkspaceCountryChanged` → the billing-currency audit line |

## Decisions for Abdo

Prices (now in Trik HQ, Plans and prices, per currency: SAR, AED and USD prices are his to set); USD as the billing
currency of workspaces in other countries; the billing currency by country, locked at the first payment, overridden by
owner staff only; VAT by the invoice's currency (EGP 14% whatever the declared country; Gulf and USD 0 until Trik registers there, `billing.vat.rates`); the public list's currency by the visitor's country
(EGP when plans aren't priced in it); the trial (14 days, 100 orders); the annual discount (15%); dunning (1/3/5 days, 7 days' grace, cancel at 30);
the limited state (only new campaigns blocked); proration (upgrades now, downgrades at term end, no refunds; over the
term's real length, from its start on the anchor's day: `Subscriptions::termStart`, so a 31st anchor's February term is
28 days); VAT
(off; registration and the issuer's details are his); the meter's 7-day history rule; which gateway first.
