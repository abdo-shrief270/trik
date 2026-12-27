# Campaigns

Broadcasts, segments, cost estimate before sending, frequency caps, attribution.

**Phase:** Launch  ·  **Table prefix:** `campaigns_`

## Campaigns v1 (#123, #126, #354)

One approved template from one connected number to every contact the consent rules allow, now or at a set time.
Behind the feature flag `campaigns` (`FEATURE_CAMPAIGNS`, default `none`), with the consent API (Contacts).

### States

```
draft ──send──▶ scheduled ──start──▶ sending ──nothing queued──▶ completed
  │                │  ▲ (quiet hours: start moved)  │
  │                │  └──────────┘                  │
  └──cancel──▶ cancelled ◀──cancel───────────────────┘
                   │
                   └──start refused──▶ failed (failure: code + detail)
```

`CampaignStatus::canMoveTo()` is the state machine; `CampaignLifecycle` moves a campaign (row locked) and writes each
move to the workspace audit log: `campaign.created`, `updated`, `scheduled`, `deferred`, `started`, `completed`,
`cancelled`, `failed` (after the commit: the log is in the catalog, campaigns on the workspace's shard).

### Rules

- **Templates:** approved on the campaign's number in exactly that language, category MARKETING or UTILITY (never
  AUTHENTICATION), checked through WhatsApp's `NumberTemplates` on create, on edit, on send and again at the start
  (Meta can pause or re-categorise a template). The category as WhatsApp has it decides the audience (`ConsentRules`):
  marketing → contacts who opted in; utility → existing customers except those who opted out. A STOP opts a customer
  out of both (#127).
- **Send** (`idempotency:required`) checks what it can and refuses with problem+json, leaving the draft as it was:
  template (422 `template-not-approved` / `template-category-not-allowed`, 503 `templates-unavailable`), number
  (409 `number-disconnected`), audience (422 `campaign-audience-empty`), daily limit (403 `broadcast-daily-cap` only
  when the limit is 0: then no part can ever go; a bigger campaign is sent in parts, below), billing (402 `billing-required` with a
  `reason`: the trial ended without a plan, a payment overdue past its grace period, or a cancelled plan; Billing's
  `App\Support\Billing\BillingGate`, only where the `billing` feature is on). Then `scheduled` at `schedule_at` (default
  now, at most 30 days ahead).
- **Quiet hours (#126):** marketing never starts between 22:00 and 09:00 in the workspace's time zone (its settings, default
  Africa/Cairo), nor starts when it would run into
  them (estimated at the number's rate, 80 messages a second): the start moves to 09:00 and
  `deferred_for_quiet_hours` is set. Checked on send and again at the start. Utility is not held back.
- **The start** (`StartCampaign`, queued by send for "now" and by the tick for due ones): one transaction locks the
  campaign, streams `ContactConsents::audience()` (1,000 contacts per query) into `SendBroadcast::stream()` and moves the
  campaign to `sending` with its frozen `audience_count`.
  - *Frozen audience:* the queued `whatsapp_broadcast_sends` rows are the snapshot (no separate audience table written
    then read back). Consent-correct at the start; not re-checked per message: the window is the send itself (100,000
    contacts ≈ 21 minutes), a contact who replies STOP already got this campaign's single message, and later campaigns
    leave them out.
  - *Over the daily limit:* the start reserves the day's limit under the workspace's advisory lock (`DailyBroadcastLimit`),
    sends what fits (part 1) and stores the rest in `campaigns_pending_recipients` (phone and contact, in order); see
    "Sending in parts".
  - *Never stuck:* a limit of 0, the number or an empty audience refusing at that point roll everything back and the
    campaign ends `failed` with `failure.code` / `failure.detail`; the provider being down retries the job.
  - *Once:* the row lock and the state check inside it (two ticks, a retried job and the send's own job at once).
  - *Memory:* flat; tested with 100,000 contacts (under 16 MB, 100 insert statements).
- **Sending in parts (over the daily limit):** the daily broadcast limit is the plan's (Starter 10,000, Growth 50,000,
  Pro 250,000, from the subscription's own terms where billing is on), 50,000 without a plan or with billing off
  (`BROADCAST_DAILY_CAP`), an HQ override instead of either (#424), and never more than WhatsApp's tier for the number
  when known (`whatsapp.tier_limits`, a hook: not filled yet). The day is the workspace's (midnight in its time zone).
  - A start with nothing left today moves to the next day's start (`scheduled`, `deferred_for_daily_limit`); marketing
    then also waits for the end of quiet hours.
  - A start over what is left sends what fits and keeps the rest: the campaign stays `sending` with `part`,
    `parts_estimated`, `remaining_count` and `next_part_at` (the next day's start, after quiet hours for marketing).
  - The tick queues `ContinueCampaignJob` when `next_part_at` is due: `CampaignParts` re-checks the template (and the
    number), takes the day's limit under the same lock, re-checks consent for each stored recipient
    (`ContactConsents::allowedAmong`), sends up to the limit and deletes what it took, in one transaction: run twice,
    it sends once. A limit used up by other campaigns moves the part to the next day (`campaign.part_deferred`).
  - A disconnected number, a template no longer approved or a limit of 0 stops the remaining parts
    (`campaign.remaining_stopped`, `failure` set; what was sent stays) and the campaign completes.
  - **A big start goes in steps (#554):** when the audience is bigger than what is left today, `StartCampaign`
    writes it to `campaigns_pending_recipients` a chunk per transaction (`campaigns.start.chunk`, 5,000), outside the
    broadcast lock, with the cursor in `prepare_state`; the campaign stays `scheduled` (parts are only taken from a
    `sending` campaign, so a half-written audience never goes out). Each job run works `campaigns.start.budget_seconds`
    (40, less when others wait for the worker: `CampaignQueue`) and is released to go on (`StartOutcome::Preparing`); a preparation older than `campaigns.start.prepare_minutes`
    (60) starts over. Then one short transaction under the row and broadcast locks takes today's part from the written
    rows (consent re-checked) and moves to `sending`. Nothing left today: deferred to tomorrow and the rows dropped.
    Cancel and failure drop them too. An audience that fits today and is at most `campaigns.start.single_max` (25,000)
    still starts in one transaction; a bigger one goes in steps too.
  - **A big day's part is queued in chunks:** at most `campaigns.start.queue_chunk` (25,000) recipients per transaction,
    so the workspace's broadcast lock is never held for a whole part. While more of today's part is left the campaign
    is `part_filling` with `next_part_at` now: `ContinueCampaignJob` (queued at once by the start) goes on a chunk per
    transaction for `budget_seconds`, then is released (`StartOutcome::Filling`); a lost job is resumed by the tick.
    The chunks are one part (`campaign.part_continued` audits each later chunk); `skipped_count` counts the
    recipients left out of any chunk.
  - `parts.skipped_recipients` (`skipped_count`): recipients frozen at the start but left out of a later part (opted
    out, blocked or deleted since).
  - `POST /campaigns/{id}/cancel-remaining` drops the parts not sent yet (`campaign.remaining_cancelled`); cancelling
    the campaign drops them too. The campaign completes once nothing is queued and nothing is waiting.
  - The preview shows the limit (`daily_cap`: cap, used, remaining, `source` override / plan / default / meta_tier,
    `plan`, `timezone`, `resets_at`) and the split ("part 1 of N", per day, when the last part goes).
- **Tick** (`campaigns:tick`, every minute, one server, over `Shards::shardOwners()`, suspended workspaces skipped):
  queues `StartCampaignJob` (unique per campaign) for due campaigns; completes a sending campaign once nothing of it is
  queued and no part is waiting; queues the next part when it is due; queues its drain jobs again when its counters
  haven't moved for 5 minutes with messages still queued (`ResumeBroadcastDrain`, unique per broadcast and slot: a
  broadcast stalled through a long outage doesn't pile up drains). `--limit` (1,000) campaigns per shard, taken in
  turns across workspaces (each one's first, then each one's second…, the order rotating every minute): one busy
  workspace can't starve the others.
- **Cancel:** a draft or scheduled campaign never starts; a sending one stops at once (`CancelBroadcast`: every queued
  message becomes `cancelled` in one statement, and a drain begins only what is still queued, a tenth of a second's worth at a time).
- **Lab:** campaigns in System Lab workspaces send through the lab provider (the `ProviderRegistry` fence): they never
  reach WhatsApp. The Lab has a "Customer replies إيقاف" scenario (stop word → marketing and utility opt-out).
- **Messaging tier:** Meta's per-number tier (1K/10K/100K unique customers a day) isn't stored yet (360dialog has no
  number info); the workspace's daily broadcast limit stands in for it, and `whatsapp.tier_limits` is the hook for it.

### Defaults Abdo may change

| What | Default | Where |
|---|---|---|
| Quiet hours | 22:00–09:00 | `CAMPAIGNS_QUIET_HOURS` (`off` turns them off) |
| Their time zone | the workspace's (settings, #92; default Africa/Cairo) | `CAMPAIGNS_TIMEZONE` only when no workspace is active |
| Quiet hours apply to | marketing only | `CampaignClock` |
| Schedule ahead | 30 days | `CAMPAIGNS_MAX_SCHEDULE_DAYS` |
| Daily broadcast limit | the plan's (10,000 / 50,000 / 250,000), else 50,000; HQ overrides; the workspace's day | Trik HQ plans, `BROADCAST_DAILY_CAP` |
| Over the limit | send what fits today, the rest in parts on the next days | `StartCampaign`, `CampaignParts` |
| Consent re-check | per later part (the first part is frozen at its start) | `CampaignRecipients::take` |
| Parallel drain jobs per broadcast (one for every 2,000 messages) | 8 at most | `WHATSAPP_BROADCAST_DRAINS` |
| Who | owners and admins (`campaigns.campaigns.*`), not agents | `WorkspaceRole` |
| Message budget (#136) | with the seller's hard stop on, a marketing send whose estimate passes the budget or the marketing cap is refused (403 `message-budget-reached`), a scheduled start fails and the remaining parts stop with that code; the preview's `cost_estimate` shows the cost by market and the budget impact (#125) | `MessageCosts\Application\BudgetGate`, `CampaignCost` |

### Dynamic segment audiences (#75, #124)

A campaign may name a segment (`segment_id`, the `crm` feature; another workspace's or a deleted one answers 422). The
audience is then the opted-in customers (as before) who are in the segment: the preview count, the cost estimate and
the frozen audience all filter through Contacts' `Segments` (per page of 1,000 ids, the per-row form). A segment
deleted later matches nobody.

## HTTP API (`/v1`, signed in, `X-Workspace-Id`, feature flag `campaigns`)

| Method | Path | Permission | |
|---|---|---|---|
| GET | `/campaigns` | `campaigns.campaigns.view` | newest first (cursor), `status` filter, live `stats` |
| POST | `/campaigns` | `campaigns.campaigns.create` | a draft: `name`, `number_id`, `template {name, language, components?}` |
| GET | `/campaigns/{id}` | `campaigns.campaigns.view` | with live `stats` |
| PATCH | `/campaigns/{id}` | `campaigns.campaigns.create` | drafts only |
| POST | `/campaigns/{id}/preview` | `campaigns.campaigns.view` | audience count, daily cap, duration, quiet hours, when "send now" starts |
| POST | `/campaigns/{id}/send` | `campaigns.campaigns.send` | `schedule_at?`; `Idempotency-Key` required; 202 |
| POST | `/campaigns/{id}/cancel` | `campaigns.campaigns.cancel` | |
| POST | `/campaigns/{id}/cancel-remaining` | `campaigns.campaigns.cancel` | a sending campaign's parts not sent yet; 409 `campaign-no-remaining-parts` |
| GET | `/campaigns/{id}/clicks` | `campaigns.campaigns.view` | clicks on its tracked links, newest first (cursor): link, contact id and name, when (#128) |

**Tracked links (#128):** `tracked_links` on create and on a draft's update (up to 3: `url` https, `place` `button` or
`body`, `position`) are checked against the approved template: a button must be a URL button whose URL is
`<CHAT_LINKS_URL>/r/{{1}}`, a body link a `{{n}}` variable of the template's body. At send time every recipient gets
their own link (the Channels module personalises the message through `App\Support\Messaging\PersonalLinks`); a click
records the contact id, never the phone. Clicks and attributed orders come from `Channels\Application\ClickToChatResults`.

`stats` (null until started) are WhatsApp's counters per broadcast: `queued`, `sent`, `delivered`, `read`, `failed`,
`cancelled` (where each message is now), `total`, and `reached` (at least sent / delivered / read).

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `Campaigns` | create and edit drafts |
| `SendCampaign` / `StartCampaign` / `CancelCampaign` | the moves above |
| `CampaignParts` / `CampaignRecipients` / `AudienceSplit` | the later parts of a campaign over the daily limit |
| `CampaignPreview` | the wizard's review step |
| `CampaignTick` / `CampaignProgress` | the scheduler's work for one workspace |
| `CampaignPresenter` | the API shape, with counters (one query a page) |

## Events

| Emits | Listens to |
|---|---|
| — (audit log entries) | — (reads WhatsApp's counters, which `BroadcastProgressed`'s batch moves) |

## Failures by cause (W32)

`GET /v1/campaigns/{campaign}/failures` (`campaigns.campaigns.view`): the failed sends grouped by cause, biggest first,
each with its codes (`WhatsApp\Application\BroadcastFailures`: one grouped query on `(broadcast_id, status)`, the
monthly partitions pruned by the campaign's creation). Causes: `not_on_whatsapp`, `marketing_limit`, `opted_out`,
`window_closed`, `rate_limit`, `template`, `media`, `account`, `blocked`, `not_sent`,
`may_have_arrived` (no clear answer from WhatsApp: never sent again), `other`.
`Application\CampaignDirectory::names` gives names and creators to the notifications feed.
