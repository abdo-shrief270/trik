# Analytics

Reports: pilot results (#345), the confirmation report (#142), the owner dashboard, funnel, agent performance, campaign
results and costs (#140, #141, #143, #144, #145), CSV exports and scheduled reports (#227), the daily digest (#226).
Every CSV is written through `App\Support\Csv\CsvWriter`: each text cell, headers included (names, SKUs, workspace
and campaign names), that starts with = + - @, a tab or a carriage return opens as text in a spreadsheet, never as a
formula; numbers stay numbers.

**Phase:** Launch  ·  **Table prefix:** `analytics_`

## Pilot results

One page per seller that proves the promise, or doesn't. Every number comes from the **cash-on-delivery orders' own
statuses** (`Orders\Application\OrderStats`), which follow the store: nothing is estimated.

- **Go-live:** the date the seller sets (`PUT /v1/analytics/pilot`), or the first WhatsApp confirmation
  (`Confirmation\Application\ConfirmationStats::firstRunAt`).
- **Baseline:** orders placed in the `baseline_days` (default 90: what the store backfill imports) before go-live.
  **After:** orders placed since.
- **Rates** (fractions, null when there's nothing to measure, never 0):
  - confirmation = confirmed ÷ (confirmed + cancelled), where *confirmed* means reached confirmation or beyond;
  - cancellation = cancelled ÷ (confirmed + cancelled);
  - refusal = refused ÷ (delivered + refused): **refused at the door**, the pilot's promise.
  Orders still open, or still on the road, don't count yet (they'd flatter every recent day).
- **Time to confirm:** the median from order to confirmation, where Trik recorded the moment (`confirmed_at`).
- Days and weeks are **Cairo** days and weeks (Monday).

| | |
|---|---|
| `GET /v1/analytics/pilot` | `analytics.reports.view`: go-live, baseline, after, the change in points, the last 60 days |
| `PUT /v1/analytics/pilot` | `analytics.reports.manage`: `live_at` (null: first confirmation), `baseline_days` (14–180) |
| `GET /v1/analytics/pilot/weekly.csv` | `analytics.reports.view`: one row per week from the start of the baseline (UTF-8 with BOM for Excel; formula-looking cells neutralised) |
| `php artisan analytics:pilot-report [--out=]` | Every pilot (a go-live set, or confirmations sent) in one CSV, for the weekly pilot review |

Owners and admins see the results; agents don't.

**Accuracy:** delivered and refused come from the store. Shopify reports a delivery on the fulfillment
(`shipment_status` / `displayStatus` = delivered, mapped since this module); a refusal reaches Trik when the store records
it (EasyOrders statuses, or a courier integration later). Until then a refused Shopify order stays "shipped" and isn't
counted at the door.

## Confirmation report (#142)

`GET /v1/analytics/confirmation?from=YYYY-MM-DD&to=YYYY-MM-DD` (`analytics.reports.view`, behind `orders`) covers COD
orders placed between two days of the shop's own time zone: the last 30 by default, a year at most. It comes from
`Orders\Application\ConfirmationStats` and returns:
- **Totals:** placed, confirmed, cancelled, still open.
- **Rates:** the confirmation rate (confirmed out of confirmed plus cancelled) and the cancellation rate.
- **Time to confirm:** the median, the p90, and the share confirmed within an hour.
- **Who confirmed:** the last move to confirmed per order, by channel: `whatsapp` (the customer) or `agent`.
- **Why cancelled:** the last cancellation per order, by `reason_code`. Cancellations from before reason codes count as
  `unspecified`, except the engine's old `customer_cancelled` note.
- **A daily series.**

The web app's page is `/reports/confirmation`, linked from Results.

## Reports (behind the `reports` feature)

Every range is in **the workspace's time zone**: `from`/`to` are days (the last 30 by default, a year at most).

| | Permission | |
|---|---|---|
| `GET /v1/analytics/dashboard?source=` | `analytics.reports.view` | Today, 7 and 30 days: orders, rates, revenue (confirmed and delivered, minor units), message costs; open, unread and overdue conversations now |
| `GET /v1/analytics/funnel?by=source\|governorate\|courier\|agent` | `analytics.reports.view` | placed → contacted (WhatsApp confirmation sent) → confirmed → shipped → delivered / refused, cancelled |
| `GET /v1/analytics/agents` | `analytics.performance.view` | Per agent: conversations, first response median, overdue, messages, confirmations, confirmed revenue |
| `GET /v1/analytics/campaigns`, `/campaigns/{id}/results?days=` | `analytics.reports.view` | Newest first, 100 a page (`cursor`; `meta.totals` of the first page is the whole period; the CSV and the scheduled report have every campaign). Sent, delivered, read, failed, replies, opt-outs, orders within `days` (default 7) of delivery, revenue, cost, cost per order |
| `GET /v1/analytics/costs` | `analytics.reports.view` | Message costs by category, number, source, market and day |
| `GET /v1/analytics/exports/{report}` | `analytics.reports.view` | CSV of dashboard, funnel, agents, campaigns or costs (UTF-8 BOM, formula-looking text neutralised; 20 a minute) |

**Agent performance:** supervisors, owners and admins (who have `analytics.reports.view`) see every agent; agents and
confirmation agents see **only their own row** (`scope: own`). Satisfaction is null until ratings exist. Confirmed
revenue follows the commission decision (2026-12-18): everyone's with `team.commission.view_all` (owners, admins,
supervisors); anyone else (read-only, a custom role) gets it on their own row only, `confirmed_revenue_minor: null` on
the others, and an empty `confirmed_revenue` in the CSV export. Scheduled report emails keep everyone's (their
recipients are chosen by someone who manages reports).

**Campaign attribution:** an order counts for a campaign when the same phone placed it within `days` after the message
was delivered (last touch is not modelled: two campaigns to one phone both count it).

## Organization report across brands (#372)

`GET /v1/organization/reports/brands` and `.csv` (`X-Organization-Id`, `organization.reports.view`: owners and admins).
`OrganizationReport` takes the organization's workspaces the viewer belongs to **and** may see reports in
(`analytics.reports.view` there; the others are counted as `hidden`), and reads them in one read-only organization
context (`TenantContext::runReadOnly`): one funnel query grouped by workspace (`OrderReports::funnel(…, 'workspace')`)
and one message-cost total per brand. Per brand: orders by stage, contacted / confirmed / delivered / refused rates and
message costs; then the total. Days in `timezone` (default Africa/Cairo). The funnel also groups by `branch` (#291).

## Daily digest (#226)

At 09:00 workspace time (`ANALYTICS_DIGEST_HOUR`), yesterday's numbers by email. Owners and admins get it unless they
turn it off; other members with `analytics.reports.view` opt in (`GET/PUT /v1/analytics/digest`). One email per member
per day (`analytics_digest_sends`), none on a quiet day. The email's unsubscribe link goes to the web app's
`/unsubscribe?u=…&w=…&signature=…`, which posts the same query to `POST /v1/analytics/digest/unsubscribe` (no sign-in;
a signature over path and query); the `List-Unsubscribe` header points there too (one click).

**Weekly instead (ui-refresh A12).** `analytics_digest_preferences.frequency` is `daily` (default) or `weekly`. The
unsubscribe call with `{"frequency": "weekly"}` in its body keeps the digest on, weekly ("send it weekly instead");
without it (the one-click header's body) it turns it off. `PUT /v1/analytics/digest` takes `frequency` too. Weekly
members get one email on Saturday (when the digest of Friday runs) with the seven days Saturday to Friday
(`DailyDigestNotice::$weekly`); daily members keep theirs. The same `analytics_digest_sends` row (member and day)
keeps it once.

## Scheduled reports (#227)

`GET/POST /v1/analytics/schedules`, `PATCH/DELETE /v1/analytics/schedules/{id}` (`analytics.reports.manage`: owners and
admins). Weekly (Monday 09:00, last week) or monthly (the 1st, last month), the CSV attached, to members who may see
reports (checked again on every run). 20 per workspace.

`php artisan analytics:tick` runs every 15 minutes: queues each workspace's digest once its hour has passed, and the
due schedules (System Lab workspaces get neither: the tick skips them and a scheduled report's job does too), then, on a
shard's first tick of the day, prunes the run logs after 60 days. The campaign results' attribution SQL names the
workspace in every table it reads (not row-level security alone).

## Tables

`analytics_pilots`: per workspace, `live_at` and `baseline_days`. `analytics_digest_preferences`,
`analytics_digest_runs`, `analytics_digest_sends`, `analytics_report_schedules`.
