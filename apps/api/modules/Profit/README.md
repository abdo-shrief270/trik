# Profit

True profit and ad attribution (WP25): product costs (#221), ad spend from the ad platforms or a CSV (#222), each
order's profit after every cost (#220), the profit reports (#223) and results per ad (#224).

**Phase:** Growth  ·  **Table prefix:** `profit_`  ·  **Flags:** `profit`, `ad_spend` (`none` in production, `all`
elsewhere)  ·  **Permissions:** `profit.finance.read`, `profit.costs.manage`, `profit.ad_spend.manage`

Finance data is for **owners and admins** only by default (they hold every permission). The three permissions are
deliberately not `.view` permissions, so read-only, supervisors, agents, marketers and confirmation agents don't get
them; an owner can give them to a custom role (the grant ceiling applies).

## The formula (#220)

All amounts are integer minor units of the **workspace's currency** (`workspaces.currency`).

```
profit = revenue − product cost − shipping − return shipping − COD fee − payment fee − message cost − ad spend
```

| Where the order ended | Revenue | Product cost | Shipping | Return | COD fee | Payment fee | Messages, ads |
|---|---|---|---|---|---|---|---|
| delivered | total | items × cost | yes | – | yes (COD) | yes (prepaid) | yes |
| refused at the door (`returned`) | 0 | 0 (goods come back) | yes | `return_cost`, or the outbound amount again (both ways); none once the courier's settled fee is known (it is the whole charge) | – | – | yes |
| cancelled | 0 | 0 | – | – | – | – | yes |
| still open (new → shipped) | total (expected) | yes | yes | – | yes | yes | yes, **estimated** |

- **Revenue** is the order's `total` (what the customer pays: items, shipping charged, minus discounts).
- **Product cost:** each item's quantity × its SKU's cost in effect on the day the order was placed. An item without a
  SKU, or a SKU without a cost on that day, counts 0 and marks `product_cost` missing.
- **Shipping:** the courier's own fee for the parcel when known (it includes its collection fee, so no COD fee is
  added); otherwise the setting `shipping_cost` plus the COD fee (`cod_fee_bps` of the cash collected + `cod_fee_fixed`).
- **Payment fee:** prepaid orders, `payment_fee_bps` of the total.
- **Conversion:** an amount in another currency is converted with the seller's stored rate in effect on its day, in
  integer arithmetic (`Domain\Currency::convert`: amount × rate × 10^digits(to) ÷ (10^digits(from) × 10^6)), rounded
  half away from zero to the target's minor unit, once per amount (each spend row, each line's cost), then added.
- **Message cost and ad spend** are the order's shares of its day (below).
- A cost not entered counts as 0 and is listed in `missing` (`product_cost`, `shipping_cost`, `cod_fee`, `payment_fee`,
  `fx_rate`): the profit is then **estimated**, like every open order.

### Product costs: as-of lookup, not a snapshot (#221)

A cost row is `(sku, cost, currency, effective_from)`. An order is costed with each SKU's row in effect on its placed
day, looked up when the order's day is computed. Past orders keep the cost of their time because a new cost starts on its
own date, and the computed result is stored in `profit_orders`. We chose the as-of lookup over copying the cost onto each
order because sellers usually enter costs **after** their orders exist (a pilot imports 90 days of orders first):
with a snapshot, those orders would stay at "no cost" forever, or need a separate backfill. With dated rows, entering a
cost dated back fills in the old orders it should, and a new price for the future touches nothing before it. Deleting
a cost row recomputes the days from its date.

### Sharing a day's ad spend and message costs (`Domain\DayAllocation`)

Per workspace day (its time zone), in this order, each split exactly (`Domain\Split`: no piastre lost to rounding,
remainders to the first orders by id, so a recompute gives the same result):

1. Spend of an ad goes to the orders whose conversation started from **that ad** (Meta's Click-to-WhatsApp referral,
   attributed last-touch by Channels: `ad:<source_id>`), evenly.
2. Spend left over (an ad with no such order that day, or a row without an ad id: TikTok, Google, Snapchat campaigns)
   goes to the orders from a **chat link whose UTM campaign** is the spend's campaign id or name (case-insensitive),
   evenly per campaign.
3. The rest is **blended**: spread evenly over every order placed that day.
4. The day's WhatsApp costs (`MessageCosts`, USD) are spread evenly over every order placed that day.

A day with spend or messages but no order keeps them as `unallocated_cost` on the day (the report's totals include it).

## Recomputing (bounded, queued)

The unit of work is **one workspace day**: `Jobs\RecomputeProfitDay` reads the day's orders (`Orders\OrderCostInputs`),
their attributions (`Channels\OrderSources`), costs, courier fees, spend and message costs, computes every order, then
rebuilds that day's rollup rows, in one transaction under an advisory lock per workspace day, taken before the inputs
are read (an older run can't commit over a newer one). The job is unique while
queued (`ShouldBeUniqueUntilProcessing`) and waits `PROFIT_RECOMPUTE_DELAY` (60 s), so a burst of changes to one day is
computed once. The unique lock (900 s) is taken only when a real queue holds the job (`App\Support\Queue\UniqueWhenQueued`):
with the queue off (`null`, as `trik:demo` runs) or inline (`sync`) no lock is taken or released, so a fresh demo
doesn't block the next real recompute of its days for 15 minutes (`SyncAdAccount` the same). The lock lasts the job's
delay plus 900 s (`Jobs\LockOutlastsDelay`): a backfill delays a day's job by up to 6,000 s, and a fixed lock ran out
while it waited. A day is bounded by its own orders, so each run's time and memory are too.

| Change | Days recomputed |
|---|---|
| An order created or changed (`OrderChanged`) | its placed day |
| Ad spend saved (CSV or a sync) | the days in the file or the sync |
| A product cost or exchange rate saved or deleted | days from its date that have orders, computed profit or spend, at most `PROFIT_RECOMPUTE_DAYS` (400) back; found by a queued job (`Jobs\RecomputeProfitSince`), so days never computed (orders from before `profit` was on, an import) are filled in |
| The settings | the same, from 400 days back |
| `profit:tick` (every 6 hours) | yesterday and today of each workspace with profit (the day's messages, late attributions) |
| `php artisan profit:backfill {workspace} \| --all [--days=] [--chunk=500] [--limit=100] [--stagger=60] [--after=] [--restart]` | from `--days` back (default and maximum `PROFIT_RECOMPUTE_DAYS`), the days with orders or spend: for a workspace that turned `profit` on after its orders and has had no new order, cost or rate since (nothing else would compute those days, and `profit:tick` only settles workspaces with computed days). Queued inside each workspace (`RecomputeProfitSince`); idempotent (a day's run replaces the day); `--all` reads workspace ids from the catalog in chunks, skipping suspended ones and those without `profit`. Staggered (#593 review): `--all` queues at most `--limit` workspaces a run, `--stagger` seconds apart, each one's day jobs spread over those seconds (`RecomputeProfitSince::$spread`); the next run continues after the last workspace queued (cached cursor; `--after=<id>` or `--restart` to choose) and starts its delays after the previous run's last one |

An order's first read (`GET /v1/profit/orders/{order}`) computes its day at once when it hasn't been yet.

## Ad spend (#222)

- **CSV** (`POST /v1/profit/ad-spend/import`): exports from Ads Manager, TikTok, Google Ads, Snapchat, or the seller's
  sheet. Needs a day and the amount spent; optional platform, campaign / ad set / ad ids and names, impressions, clicks,
  currency (from a column, from the spend header like `Amount spent (USD)`, or the import's). Headers in English or Arabic.
  Rows of the same platform, day and ids are added up within a file, and **replace** earlier rows on import: re-importing
  a period never counts spend twice. Up to 20,000 rows and 4 MB.
- **One source per platform and day** (`CountedSpend`, used by the day's profit, the ad results and the list's `counted`):
  when a connected account synced any row for a platform's day, that day's **CSV rows of the platform are kept but not
  counted** (the API wins: it is per ad and exact, and a campaign-level export names campaigns where the API gives ids,
  so the two can't be matched row by row). Within the counted source, **the most detailed level wins**: a campaign row
  (no ad set, no ad) doesn't count when the same source has ad-set or ad rows of that campaign that day, and an ad-set
  row doesn't count when it has ad rows of that ad set. So a campaign-level CSV plus an ad-level sync, or one export
  holding both levels, never count the same money twice. Consequence: for a platform with an account connected, spend
  from another account of that platform must come from its own connection too (a CSV for that platform's synced days is
  ignored); platforms without a connection keep using CSVs. The list (`GET /v1/profit/ad-spend`) shows `counted` per row.
- **API** (`AdSpendSource`): Meta (insights per ad and day), TikTok (integrated report, `AUCTION_AD`), Google Ads (GAQL,
  `cost_micros`, needs `PROFIT_GOOGLE_ADS_DEVELOPER_TOKEN`), Snapchat (stats per ad, micros). **All four are untested
  against the live APIs:** built from each platform's documentation and tested with HTTP fakes only. With
  `PROFIT_AD_SPEND_DRIVER=fake` (the default outside production, refused there) and in Lab workspaces, accounts read deterministic fake spend and nothing
  calls a platform.
- **Accounts** are connected with a token the seller gets from the platform (a Meta system-user token, a TikTok or
  Snapchat access token, a Google OAuth token). The token is encrypted with APP_KEY (`EncryptedColumns`), never returned
  or logged. The OAuth consent screens and token refresh are not built (they need Trik's app on each platform). A failure
  is kept on the account (`last_error`: `token-invalid`, `rate-limited`, `unavailable`, `bad-response`, `not-configured`,
  `secret-unreadable`); temporary ones retry with backoff.
- **Currencies:** each row keeps its own currency and amount, and `spend_converted` in the workspace's currency at the
  seller's stored rate of its day (`profit_fx_rates`; `PUT /v1/profit/fx-rates`). Without a rate the row isn't counted and
  the day's orders say `fx_rate` missing. WhatsApp costs (USD) without a stored USD rate use Trik's estimate
  (`MESSAGE_COSTS_EGP_PER_USD`) for EGP workspaces, marked `fx_rate` missing.

## Reports (#223, #224; Analytics module routes)

`GET /v1/analytics/profit?from=&to=&by=day|product|campaign|courier|governorate|source|agent` reads `profit_daily` only:
the rollup per day, dimension and key, rebuilt with its day. A year of a 1M-order workspace is at most 366 rows per key,
read through the primary key `(workspace_id, dimension, day, key)`, so the report's cost doesn't grow with orders.
Products get each order's parts shared by line totals (product cost is each line's own), so product rows add up to the
orders. `campaign` groups by attribution (`ad:<id>`, `chat_link:<id>`, `campaign:<id>` for WhatsApp campaigns, `none`).

`GET /v1/analytics/ads?from=&to=` (92 days at most): per ad or post, the conversations it started (Channels' ad
touches), the orders attributed to it, delivered orders and revenue (`Orders\OrderOutcomes`), its spend and ROAS =
delivered revenue ÷ spend, cost per delivered order. Ads with spend but no conversation are listed too. An ad's
`source_url` (Meta's referral) is returned only when it is an absolute `https:` link (Channels `AdSourceUrl`), else null.

**Measured** (local Postgres 19 in Docker, one workspace, PHP 8.5 CLI):
- computing one day of 3,000 orders (2 items each, a third attributed to 20 ads, 40 spend rows, 202 costs): **~0.4 s and
  19 queries** (orders, items, attributions, costs, spend, message costs, then upserts in chunks of 1,000);
- a year's report from ~850,000 rollup rows (two years × 6 dimensions × 200 keys a day, about what 1M orders a year
  produce): **5 ms** by day, **~90 ms** by product or governorate (200 keys).

## HTTP

| Route | Permission | Flags |
|---|---|---|
| `GET /v1/profit/settings`, `PUT` | `profit.finance.read` / `profit.costs.manage` | `profit` |
| `GET /v1/profit/product-costs?sku=`, `POST` (idempotent), `POST …/import` (CSV, idempotent), `DELETE …/{cost}` | `profit.finance.read` / `profit.costs.manage` | `profit` |
| `GET /v1/profit/fx-rates`, `PUT`, `DELETE …/{currency}/{day}` | `profit.finance.read` / `profit.costs.manage` | `profit` |
| `GET /v1/profit/orders/{order}` | `profit.finance.read` | `profit` |
| `GET /v1/profit/ad-accounts`, `POST` (idempotent), `DELETE …/{account}`, `POST …/{account}/sync` | `profit.finance.read` / `profit.ad_spend.manage` | `profit`, `ad_spend` |
| `GET /v1/profit/ad-spend?from=&to=&platform=`, `POST …/import` (CSV, idempotent) | `profit.finance.read` / `profit.ad_spend.manage` | `profit`, `ad_spend` |
| `GET /v1/analytics/profit`, `GET /v1/analytics/ads` | `profit.finance.read` | `profit` (+ `ad_spend`) |

## Public API (Application layer)

| Class | Purpose |
|---|---|
| `ProfitReport` | `report($ws, $from, $to, $by)` from the rollups; `order($id)` one order's profit |
| `AdResults` | `report(...)` results per ad |
| `Recompute` | queue the days a change touches (`day`, `days`, `order`, `since`, `recent`) |
| `ProfitDays` | `compute($ws, $day)` one workspace day (the job's work) |
| `ProductCosts`, `FxRates`, `ProfitSettings`, `AdSpend`, `AdAccounts` | the inputs |
| `Contracts\AdSpendSource` | a platform's daily spend (Meta, TikTok, Google, Snapchat, Fake) |

**Courier fees:** read through `App\Support\Profit\CourierFees` (order id → fee and currency). The Couriers module
binds `SettledCourierFees`: the fee of the order's shipment from an imported settlement (#202), in the settlement's
currency. After an import, Couriers publishes `SettlementImported` and the matched orders' days are recomputed. Until an
order's shipment is settled, its shipping is the `shipping_cost` setting plus the COD fee. `NoCourierFees` is only the
fallback binding.

## Events

| Emits | Listens to |
|---|---|
| (none) | `Orders\OrderChanged` (recompute the order's day), `Couriers\SettlementImported` (recompute its orders' days) |

Logs: `profit.day_computed` (workspace, day, orders, unallocated, ms), `profit.ad_synced`, `profit.ad_sync_failed`
(platform and code, never the token).

## Settings (`config/profit.php`)

| Env | Default | Meaning |
|---|---|---|
| `FEATURE_PROFIT`, `FEATURE_AD_SPEND` | `none` in production, `all` elsewhere | The flags |
| `PROFIT_AD_SPEND_DRIVER` | `none` in production, `fake` elsewhere | `none`: accounts can't be connected (409 `ad-platforms-unavailable`), CSV only; `fake` is refused in production; `live` calls the platforms with each account's token |
| `PROFIT_GOOGLE_ADS_DEVELOPER_TOKEN` | empty | Google Ads API access (empty: Google spend by CSV only) |
| `PROFIT_SYNC_DAYS` | 3 | Days each sync reads |
| `PROFIT_RECOMPUTE_DAYS` | 400 | How far back a cost, rate or settings change recomputes |
| `PROFIT_RECOMPUTE_DELAY` | 60 | Seconds a day's recompute waits to gather changes |
| `PROFIT_CSV_MAX_ROWS`, `PROFIT_CSV_MAX_KB` | 20,000, 4,096 | One import's size |

## Tables

All on the workspace's shard, under row-level security: `profit_settings`, `profit_product_costs`, `profit_fx_rates`,
`profit_ad_accounts` (tokens encrypted), `profit_ad_spend`, `profit_orders` (one row per order), `profit_daily` (the
rollups). Channels gains two partial indexes for the ad reports.

## Not done yet

- The web screens (`apps/web/layers/analytics`).
- OAuth consent flows and token refresh for the ad platforms; the live adapters need a check against each real API.
- Payment fees read from the gateways' own reports (the `payment_fee_bps` setting is used meanwhile).
- CSV exports of the profit reports (when built: through `App\Support\Csv\CsvWriter`, so SKUs and campaign names that
  look like formulas open as text).
