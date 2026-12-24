# Risk

Refusal risk score (#115): how likely a COD order is to be refused at the door, 0–100, with plain reasons. Later: deposit
rules, a shared risk network (opt-in).

**Phase:** Launch → Scale  ·  **Table prefix:** `risk_`  ·  **Feature flag:** `risk` (`FEATURE_RISK`, default `none`)

## The score (rules-v1)

Only the **seller's own data** (row-level security keeps every query in the workspace): the customer's history with this
seller, and the order itself. A baseline plus explainable rules; the reasons' points sum to the score, clamped to 0–100.

| Rule | Points (default) |
|---|---|
| baseline | 20 |
| `refused_before`: earlier orders refused at the door (returned) | +25 each, 2 counted |
| `cancelled_before` | +10 each, 2 counted |
| `unreachable_before`: earlier orders where the customer never answered the WhatsApp confirmation | +10 each, 2 counted |
| `delivered_before` | −10 each, 3 counted |
| `first_order` with this seller | +15 |
| `high_value`: COD ≥ 2× the seller's usual (median of their last 500 COD orders); half at 1.5×. Under 20 orders: ≥ a fixed amount per currency (`RiskScorer::HIGH_VALUE`: 3,000 EGP, 500 SAR, 40 KWD…) | +15 |
| `address_incomplete`: address confidence under the threshold (#110; a third when it is close: ≥ ⅔ of it). Before it is scored: no governorate and not deliverable (a third with a governorate) | +15 |
| `address_flagged` by an agent | +10 |
| `late_night`: placed 00:00–06:00 in the workspace's time zone (Cairo by default) | +5 |
| `prepaid` | keeps 30% of the score |

Sellers change any weight (−50…50) and the **threshold** (default 70) with `PUT /v1/risk/settings`; open orders are scored again.
Product category isn't scored yet: there is no product catalogue in Trik.

## When

`RiskListener` on `Orders\OrderChanged`: a new order, an edit (address, flags, an unanswered confirmation), and when an order
ends (delivered, refused, cancelled), the same customer's open orders. Finished orders keep their last score.
`risk:rescore [workspace…]` scores open orders after turning the feature on.

Each score is stored in `risk_assessments` (score, reasons, the inputs it read, model version) and on
`orders_orders.risk_score` (the board's `min_risk` filter). The first time an order reaches the threshold, a `risk_flagged` entry
lands on its timeline.

## HTTP

| | |
|---|---|
| `GET /v1/orders/{order}/risk` | `orders.orders.view`: score, threshold, flagged, top 3 reasons and all of them, each with Arabic and English text |
| `GET /v1/risk/settings` | `risk.settings.view` |
| `PUT /v1/risk/settings` | `risk.settings.manage`: threshold, weights |

Owners and admins manage the settings; agents see each order's risk.

## Public API

| Class | Purpose |
|---|---|
| `Domain\RiskScorer` | Pure rules: `RiskInput` + `RiskWeights` → `RiskScore` |
| `Application\ScoreOrder` | Scores an order inside its workspace and stores the result |
| `Application\RiskReasons` | Reason codes → Arabic / English text |

## Acting on the score (#190)

Confirmation's `RiskActions` reads the score (scoring the order then if it has none) against the seller's three lines in
Settings › Confirmation (`risk_actions`: deposit, call, hold; flag `risk_actions`, and `risk` must be on). The score
itself is unchanged.

## Estimate before the order exists (W7)

`POST /v1/risk/estimate` (`orders.orders.create` and `contacts.pii.view`, flag `risk`, 60 a minute): the phone, the amount, how it is paid and
optionally the address so far. The same rules and the seller's own weights (`ScoreOrder::estimate`), from the
customer's history with this seller; nothing is stored. The answer has the score, the threshold, the reasons and the
history counts, so it says whether a number is a customer: people who see masked phones get 403 `pii-required`, as for
any lookup by phone (#85).
