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
  (409 `number-disconnected`), audience (422 `campaign-audience-empty`), daily cap (403 `broadcast-daily-cap`: bigger
  than the cap, or starting today and bigger than what is left today, UTC), billing (402 `billing-required` with a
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
  - *Never stuck:* the cap, the number or an empty audience refusing at that point roll everything back and the
    campaign ends `failed` with `failure.code` / `failure.detail`; the provider being down retries the job.
  - *Once:* the row lock and the state check inside it (two ticks, a retried job and the send's own job at once).
  - *Memory:* flat; tested with 100,000 contacts (under 16 MB, 100 insert statements).
- **Tick** (`campaigns:tick`, every minute, one server, over `Shards::shardOwners()`, suspended workspaces skipped):
  queues `StartCampaignJob` (unique per campaign) for due campaigns; completes a sending campaign once nothing of it is
  queued; queues its drain jobs again when its counters haven't moved for 5 minutes with messages still queued.
- **Cancel:** a draft or scheduled campaign never starts; a sending one stops at once (`CancelBroadcast`: every queued
  message becomes `cancelled` in one statement, and a drain checks each message is still queued right before sending it).
- **Lab:** campaigns in System Lab workspaces send through the lab provider (the `ProviderRegistry` fence): they never
  reach WhatsApp. The Lab has a "Customer replies إيقاف" scenario (stop word → marketing and utility opt-out).
- **Messaging tier:** Meta's per-number tier (1K/10K/100K unique customers a day) isn't stored yet (360dialog has no
  number info); the workspace's daily broadcast cap (#424, default 10,000) stands in for it.

### Defaults Abdo may change

| What | Default | Where |
|---|---|---|
| Quiet hours | 22:00–09:00 | `CAMPAIGNS_QUIET_HOURS` (`off` turns them off) |
| Their time zone | the workspace's (settings, #92; default Africa/Cairo) | `CAMPAIGNS_TIMEZONE` only when no workspace is active |
| Quiet hours apply to | marketing only | `CampaignClock` |
| Schedule ahead | 30 days | `CAMPAIGNS_MAX_SCHEDULE_DAYS` |
| Daily cap | 10,000 broadcast messages a workspace a day (UTC), HQ overrides | `BROADCAST_DAILY_CAP` |
| Parallel drain jobs per broadcast | 8 | `WHATSAPP_BROADCAST_DRAINS` |
| Consent re-check per message | none (frozen at start) | `StartCampaign` |
| Who | owners and admins (`campaigns.campaigns.*`), not agents | `WorkspaceRole` |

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

`stats` (null until started) are WhatsApp's counters per broadcast: `queued`, `sent`, `delivered`, `read`, `failed`,
`cancelled` (where each message is now), `total`, and `reached` (at least sent / delivered / read).

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `Campaigns` | create and edit drafts |
| `SendCampaign` / `StartCampaign` / `CancelCampaign` | the moves above |
| `CampaignPreview` | the wizard's review step |
| `CampaignTick` / `CampaignProgress` | the scheduler's work for one workspace |
| `CampaignPresenter` | the API shape, with counters (one query a page) |

## Events

| Emits | Listens to |
|---|---|
| — (audit log entries) | — (reads WhatsApp's counters, which `BroadcastProgressed`'s batch moves) |
