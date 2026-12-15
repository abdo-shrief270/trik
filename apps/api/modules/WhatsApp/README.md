# WhatsApp

Connected numbers, sending, templates, media and webhook intake — behind one provider contract,
so the MVP runs on a BSP (360dialog, [ADR 0009](../../../../docs/architecture/adr/)) and later
moves to Trik's own Meta Cloud API access without feature code changes.

**Phase:** Launch · **Table prefix:** `whatsapp_`

## Providers

| Provider | `provider` value | Webhook | Auth | Missing capabilities |
|---|---|---|---|---|
| 360dialog (MVP) | `360dialog` | per number: `POST /webhooks/whatsapp/360dialog/{number}` | `D360-API-KEY` per channel; webhook secret header set by Trik | `number_info` |
| Meta Cloud API | `meta_cloud` | one per app: `GET/POST /webhooks/whatsapp/meta_cloud` | bearer token; `X-Hub-Signature-256` with the app secret | `configure_webhook` (set in the Meta dashboard) |
| Fake (not in production) | `fake` | per number, like 360dialog | none | — |

Moving a number to another provider = update its `provider` and `credentials`. Nothing else changes.

Every adapter passes the same suite: [`tests/Feature/ProviderContractTest.php`](tests/Feature/ProviderContractTest.php).
To add a provider: implement `WhatsAppProvider` (+ a `WebhookAdapter`), register both in `config/whatsapp.php`,
add it to the `providers` dataset and its fake API to `tests/Fixtures/ProviderFixture.php`.

## Phone numbers (`Domain\PhoneNumber`, #91)

Stored as international digits (wa_id). `fromString()` reads local numbers (`010…` takes the default country code),
`+20…`, `0020…`, spaces, dashes, brackets and direction marks, and Arabic-Indic (`٠١٢`) or Persian (`۰۱۲`) digits, also
mixed in one number (they used to be dropped). `searchPrefix()` does the same for a partial number typed in a search box
(at least 4 digits); `westernDigits()` converts the digits only.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `Contracts\WhatsAppProvider` | send (text, template, buttons, media), mark read, templates, media download, number info, webhook setup |
| `Contracts\WebhookAdapter` | verify a delivery, normalise it to `InboundMessage` / `StatusUpdate` |
| `ProviderRegistry` | the adapter for a connected number |
| `ConnectNumber` | connect a number with provider credentials (pilot onboarding) |
| `SendMessage` | log as queued and send on the queue with retries (records `sent_by`; `automatic: true` for messages Trik sends on its own, carried on `LoggedMessage` and stored on the message: `automatic` in the API, #553) |
| `OutgoingMessages` | request rules and builder for outgoing messages, shared by every endpoint that sends |
| `MessageHistory` | a customer's messages across the workspace's numbers (the inbox); `latestMatches()` the newest message matching a search per phone (`whatsapp_search_message_matches`, a definer function on the active workspace, for the inbox snippet, #548) |
| `SendBroadcast` / `CancelBroadcast` / `BroadcastStats` | queue (streamed), stop, and count a broadcast (Campaigns) |

## Events

| Emits | Listens to |
|---|---|
| `MessagesLogged` (conversation messages written, either direction; **inside** the transaction, for set-based listeners: the inbox, and stop words in Contacts) | — |
| `MessageReceived` (once per message; redeliveries dropped) | — |
| `MessageStatusChanged` (sent → delivered → read, or failed; never backwards) | — |

## Storage (shaped for [ADR 0010](../../../../docs/architecture/adr/0010-scale-path-30k-messages-per-second.md))

| Table | What | Partitioned |
|---|---|---|
| `whatsapp_numbers` | connected numbers, encrypted credentials | no |
| `whatsapp_webhook_events` | raw deliveries; dropped after `WHATSAPP_WEBHOOK_RETENTION_MONTHS` | monthly |
| `whatsapp_messages` | conversation messages (inbox), both directions | monthly |
| `whatsapp_broadcast_sends` | campaign sends, one row per contact; kept apart from conversations | monthly |
| `whatsapp_broadcast_stats` | counters per broadcast and status (#354) | no |
| `whatsapp_inbound_keys` | de-duplication of inbound provider ids (pruned after 30 days) | no |

`php artisan whatsapp:maintain` (scheduled daily) creates partitions three months ahead, drops expired ones,
prunes keys and complains if rows ever land in a `_default` partition.

## How a webhook flows

1. The controller finds the workspace with a narrow `SECURITY DEFINER` function (no cross-workspace reads),
   activates it, verifies the signature/secret, stores the raw payload and answers `200`.
2. `ProcessWebhookEvents` (one per workspace at a time) drains pending deliveries **500 at a time** with
   `SKIP LOCKED`. A batch costs a fixed number of queries whatever its size: one de-duplication insert,
   one message insert, one `UPDATE … FROM (VALUES …)` per table for statuses.
3. A delivery that fails is retried on its own, the rest go through; after 5 attempts it is parked.
4. Events: `MessageReceived` / `MessageStatusChanged` per conversation message,
   `BroadcastProgressed` per broadcast per batch (never per campaign message).

## Broadcasts

`SendBroadcast` queues one template to many numbers: `handle()` for a list, `stream()` for chunks (an audience read
from the database, flat memory: 100,000 contacts in one transaction, 1,000 rows per insert). The daily cap (#424) is
checked under a per-workspace lock and a broadcast over it is refused whole (403 `broadcast-daily-cap`); a
disconnected number is 409 `number-disconnected`. Nothing is half-queued.

Sending is `DrainBroadcast`: up to `WHATSAPP_BROADCAST_DRAINS` (default 8) jobs per broadcast, each claiming 200 queued
sends at a time (`FOR UPDATE SKIP LOCKED`, then a 5-minute lease in `lease_until`), so parallel drains never take the
same send and a crashed one's come back. Each job keeps to the number's messages-per-second limit
(`WHATSAPP_DEFAULT_MPS`, Meta's default 80) and continues a second later when it hits it; a retryable provider error
leases that send for its backoff. A send goes out only if it is still `queued` right then (the same update counts the
attempt), so `CancelBroadcast` (every queued send → `cancelled`, one statement) stops a broadcast at once. A full batch
queues the next run. A run takes no new send after `WHATSAPP_BROADCAST_RUN_SECONDS` (30) and queues a fresh one, so the
worker's timeout (60 s) never kills it mid-batch. Sending is at most once: a send whose worker died while it was at the
provider (attempt counted, no outcome) is never sent again; the next run marks it `failed` (`send-outcome-unknown`). A
suspended workspace's sends wait unclaimed until it is reactivated. `resume()` queues drains again (Campaigns does it for a broadcast that stopped moving). At the
Scale stage the Go dispatcher (#97) takes over sending from the same table.

**Counters (#354):** `whatsapp_broadcast_stats` keeps, per broadcast, how many sends are in each status now (`queued`,
`sent`, `delivered`, `read`, `failed`, `cancelled`). Every writer moves them with its own change, one statement per
batch (`BroadcastCounters`): the insert, each drain run, each webhook batch (from `RETURNING old/new`), cancel and the
sweep. `BroadcastStats` reads them (and the daily cap's use) for other modules; reports never count the sends table.

Workers must listen on `WHATSAPP_QUEUE` (default `default`).

## HTTP API (`/v1`, signed in, `X-Workspace-Id` required)

| Method | Path | |
|---|---|---|
| GET / POST | `/whatsapp/numbers` | list / connect |
| GET / POST | `/whatsapp/numbers/{id}/messages` | message log / send (`type`: text, template, buttons, media) |
| GET / POST / DELETE | `/whatsapp/numbers/{id}/templates[/{name}]` | templates |

### Template sends from people (`NumberTemplates`, `TemplateSendLimit`)

A template sent through the API (`POST /whatsapp/numbers/{id}/messages`) or the inbox is checked before it is queued
(confirmations and campaigns don't pass here):

- **Approved on the number, in exactly that language code** (`en_US` is not `en-us`: Meta matches it exactly), else
  422 `template-not-approved` (Meta would fail it later with 132001). Templates live at the provider, read page by
  page up to the 6,000 Meta allows a WABA (Meta: Graph cursors, 250 a page; 360dialog: `limit`/`offset`, 1,000 a page,
  until `total`): every listing asks it and caches an index (name, language, status, category: no components)
  5 minutes per number, so the send after a pick reads the cache; a name the cache doesn't show as approved is looked up again at most every 30 s, one lookup per number at a
  time (concurrent sends wait for it and read its result). Creating or deleting a template through Trik forgets the
  entries of the workspace's numbers on that WABA.
- **Time budget.** A send's lookup gets 10 s in all (`NumberTemplates::SEND_BUDGET_SECONDS`: the providers stop
  paging and shorten their timeouts at the deadline), because it runs under Idempotency's 60 s lock; past it, or with
  the provider down, 503 `templates-unavailable` (Retry-After 30, not stored: the retry runs the check again). The
  listing gets 20 s (Octane stops a request at 30 s) and answers the same 503 when the provider is slow, down or
  throttling.
- **Category**: the inbox sends marketing and utility only (422 `template-category-not-allowed` for authentication);
  the API takes every category.
- **`template-sends` limit** per workspace (`TEMPLATE_SENDS_PER_MINUTE`, default 120): 429 `rate-limited` with
  Retry-After. Applied in the controllers, after the workspace check; Idempotency doesn't store a 429.
- The inbox also needs `whatsapp.templates.view` for a template (403 `missing-permission`).

Values Trik fills in itself (the confirmation's customer name, order number and amount) go through
`OutgoingMessages::cleanTemplateText` (no new lines or tabs, at most 4 spaces in a row: Meta's 132018); values from
people are refused with 422 instead. The Lab provider (`LabProvider::APPROVED`) has the confirmation templates with
their bodies and buttons, and refuses any other name like Meta does (132001).

## Not yet

- In-app embedded onboarding (360dialog Integrated Onboarding / Meta Embedded Signup) — pilot numbers are connected with `POST /whatsapp/numbers`.
- Per-number send rate limits and cost import (#330).
- Endpoint paths for 360dialog templates, media and webhook config follow its v2 docs; check them against a sandbox key once the partner agreement (#328) is signed.
