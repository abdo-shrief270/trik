# Billing

Plans, the order bundle, idempotent usage metering, invoices, local payment methods, the data export on exit.

**Phase:** Launch  ·  **Table prefix:** `billing_`  ·  **Feature flag:** `billing` (`FEATURE_BILLING`, default `none`)

The flag gates the seller endpoints, the hourly cycle (trial emails, invoices, charges) and the campaign gate. The
usage meter always runs, so a workspace's history is there the day billing is turned on. The public plan catalogue
and Trik HQ's billing pages are not behind the flag.

## Plans (#147, #148): in the database, edited in Trik HQ

The catalogue is the catalog table `billing_plans` (one row per plan: names in Arabic and English, monthly price,
included orders, overage price, seats, numbers, daily broadcast limit, annual discount, on sale or hidden, order,
version). Money is integer piastres (1 EGP = 100), never floats. The migration seeds the launch prices once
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
  method, or the invoice waits (past_due, `invoice_due` email). `start_now` ends the trial at once with a checkout.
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
(unique, gaps possible). Due in 7 days. VAT is off by default (`BILLING_VAT_ENABLED`, 14% when on, rounded half up
per invoice). Credit (granted in HQ) pays invoices first. The printable HTML view is escaped and served with a strict
CSP; it prints the organization's billing contact (email, company name, tax id) and the issuer
(`BILLING_ISSUER_NAME`, `BILLING_ISSUER_ADDRESS`, `BILLING_ISSUER_TAX_ID`). Plans stay per workspace; the
organization page lists every workspace's plan, usage and invoices for owners and the `billing` organization role.

## Codes (#292)

`billing_coupons` (catalog, made in HQ): percent or fixed, `once` / `repeating` (N invoices) / `forever`, optional
expiry, maximum uses and plans. They come off the plan line only. One use per workspace; redeemed in a catalog
transaction (row lock) before the workspace's subscription changes; if that change then fails, the use is given back
(`Coupons::release`). Refusals: 422 `coupon-invalid` with `reason`
`unknown`, `expired`, `used_up`, `not_for_plan`, `already_used`.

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
- Webhooks: `POST /webhooks/billing/{gateway}`; the payment's workspace is found with the definer function
  `billing_payment_workspace(uuid)` on each shard. Settling is idempotent (a replay or a late failure after paid
  changes nothing; a success after a decline on the same checkout counts). A real gateway must report the amount and
  currency collected (`GatewayEvent::$amount`, `$currency`): a paid event that doesn't match the payment is recorded
  as failed (`amount_mismatch`) and reported. Saved tokens are encrypted at rest (`EncryptedColumns`).
- Money is never kept without a trace: a payment for an invoice that is no longer open (two checkouts, a checkout and
  a charge, or a voided start invoice) becomes credit and pays the open invoices; credit applied to an invoice that is
  voided goes back to the balance. A saved-method charge is not started while another for the same invoice is pending
  (15 minutes). Locks are taken in one order: the subscription, the payment, the invoice.
- The checkout call happens in the request (the seller needs the URL); renewals and retries are queued
  (`ChargeInvoice`, unique per invoice).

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
`billing.coupon_deactivated`).

## The cycle

`billing:cycle` (hourly, one server, no overlap) loops over each shard's owner connection for workspaces with work
due, skipping lab (sandbox) and suspended workspaces and those without the flag, then runs `BillingCycle` inside
each workspace: reminders, trial end, closing periods (renewal, overage, pending changes, cancel at period end),
dunning, export expiry. Each step is idempotent (invoice idempotency keys per period).

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `App\Support\Billing\BillingGate` | `restriction($workspaceId)`: null or the reason new campaigns are refused |
| `Application\UsageMeter` | `record()`, `reconcile()`, `count()`, `byDay()` |
| `Application\Plans` | the catalogue (the only reader of `billing_plans`), `forSubscription()` / `snapshot()` for a subscription's own terms |
| `Application\PlanEditor` | Trik HQ's plan list and edit (audited) |
| `Application\Contracts\PaymentGateway` | a payment provider |

## Events

| Emits | Listens to |
|---|---|
| — (emails: `BillingNotice` trial_ending, trial_ended, invoice_due, payment_failed, payment_received, export_ready) | `Orders\OrderChanged` (created) → the meter |

## Decisions for Abdo

Prices (now in Trik HQ, Plans and prices); the trial (14 days, 100 orders); the annual discount (15%); dunning (1/3/5 days, 7 days' grace, cancel at 30);
the limited state (only new campaigns blocked); proration (upgrades now, downgrades at term end, no refunds); VAT
(off; registration and the issuer's details are his); the meter's 7-day history rule; which gateway first.
