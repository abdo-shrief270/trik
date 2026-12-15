# MessageCosts

What WhatsApp messages cost the seller: a live meter, the free allowance, budgets with alerts and a hard stop, and the
estimate before a campaign goes out (#133, #134, #135, #136, #125, #145). Meta bills the seller directly; Trik only
counts.

**Phase:** Launch  ·  **Table prefix:** `message_costs_`

## Pricing

- **Money is integer micros of USD** (1 USD = 1,000,000): Meta's rates have four decimals, so cents are too coarse.
  The API also shows an **EGP estimate** at `MESSAGE_COSTS_EGP_PER_USD` (default 50.0), labelled `estimate: true`.
- **Rates** live in `message_costs_rates` (a catalog table: the same rows on every database; the app role can't write
  it), keyed by market, category and `effective_from`: a message is priced at the rate in effect on its day.
  Seeded from `Domain\RateCard` (Meta's per-message rates from 2026-10-01, **to confirm** against Meta's own card).
  Change one with `php artisan message-costs:rate {market} {category} {micros} --from=YYYY-MM-DD --source=…`.
- **Markets:** `egypt`, `saudi_arabia`, `uae`, `rest_of_middle_east` (BH, JO, KW, LB, OM, QA, YE), `other`, from the
  recipient's country code (`Domain\Market`).
- **Categories:** `marketing`, `utility`, `authentication`, `service`. Meta's variants fold in (`marketing_lite` →
  marketing, `authentication_international` → authentication, `referral_conversion` → service, free entry point).
- **Free:** Meta's `pricing` on the delivered status decides: `billable: false` or a `free_*` type is free, with the
  reason `entry_point` (72 h after an ad or page button), `free_tier` (the 1,000 free service messages per number per
  month), `service_window` or `free`. Without pricing (the Lab, Fake): a broadcast is marketing, another template utility,
  anything else service counted in the free tier.
- **Billed on delivery:** a message is counted once, when its status first becomes delivered or read.
- **Month boundary:** Meta resets the free tier and its monthly counts at midnight in the **WhatsApp Business account's
  time zone** (not UTC; Meta's pricing page, "Free tier"). Trik counts the workspace's month (`workspaces.timezone`):
  the same when the account was created in the workspace's zone (Africa/Cairo for Egyptian sellers); otherwise the
  first hours of a month can fall on the other side. Meta's `pricing` on each status stays the source of truth for
  what is billed.
- **A failure in costs never blocks message intake:** the counters' statement runs in a savepoint; an error is reported
  and that batch's cost is not counted.

## Counters (the hot path)

`Application\CostCounters` listens to `WhatsApp\Application\Events\MessagesDelivered`, which the webhook batch
dispatches inside its transaction with every message that became delivered. It writes **one statement per batch**
(a CTE: group, look up the rates, upsert `message_costs_daily` and `message_costs_broadcasts`, read the month's
spend against the budget). Nothing runs when nothing was delivered. A budget level crossed queues `BudgetAlertsJob`
after commit; the inbox channel gets `message_costs.changed` (no amounts).

## Budgets (#136)

A monthly budget and optional caps per category (`PUT /v1/message-costs/budget`, owners and admins). Alerts at 50, 80
and 100% of each, **once each per month** (`message_costs_alerts` is unique per workspace, month, scope and level), in
the app (`message_costs.budget_alert`) and by email to owners and admins. With `hard_stop_marketing`:
- `POST /v1/campaigns/{id}/send` refuses a marketing campaign whose estimate would pass the budget or the marketing cap:
  403 `message-budget-reached` with `scope`, `limit_micros`, `spent_micros`, `estimate_micros`;
- a scheduled marketing campaign that starts after the budget is spent fails with that code (`failure.code`);
- the remaining parts of a campaign in parts (#554) stop with that code.
Utility campaigns and replies are never blocked.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `CostMeter::read($ws)` | Today and month to date, by category, number and source; the free tier; the budget |
| `CostReport::report($ws, $from, $to)` / `total()` / `broadcasts($ids)` | Costs between two days; per campaign |
| `CostEstimate::estimate($ws, $category, $byMarket, $freeByMarket)` | A campaign's cost and its budget impact |
| `BudgetGate::marketingBlocked($ws, $estimate)` / `assertMarketingAllowed()` | The hard stop |
| `FreeAllowance::forNumbers($ws)` | Free service messages used and left this month, per number |
| `MonthSpend::of($ws)` | The month's spend in the workspace's time zone |

## HTTP (behind the `reports` feature)

| | |
|---|---|
| `GET /v1/message-costs/meter` | `analytics.reports.view` |
| `GET /v1/message-costs/rates?as_of=` | `analytics.reports.view` |
| `GET /v1/message-costs/budget` | `analytics.reports.view` |
| `PUT /v1/message-costs/budget` | `message_costs.budget.manage` (owner, admin) |

## Events

| Emits | Listens to |
|---|---|
| realtime `message_costs.changed`, `message_costs.budget_alert` | `WhatsApp\Application\Events\MessagesDelivered` |

## Tables

`message_costs_rates` (catalog), `message_costs_daily` (workspace, day, number, category, source, market),
`message_costs_broadcasts`, `message_costs_budgets`, `message_costs_alerts`. Days are the workspace's time zone.
