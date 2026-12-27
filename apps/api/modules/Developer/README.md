# Developer

The developer platform (WP24): workspace API keys with scopes (#286), webhook subscriptions (#285), the messaging API
(#146), the one-time code API (#287), developer tools (#288: the public OpenAPI document, a Postman collection, the
sandbox, the guide), REST hooks for Zapier, Make and n8n (#208) and the order-tracking data for widgets (#289, in the
Orders module). The screens are Settings › Developers in the seller app.

**Phase:** Growth  ·  **Table prefix:** `developer_`  ·  **Feature flag:** `developer_api` (`FEATURE_DEVELOPER_API`;
`none` in production, `all` elsewhere)

Seller guide: `docs/guides/{en,ar}/developer-api.md`. Contract: tags **Developer** (members' settings, `/v1/developer`)
and **Public API** (`/v1/public`, the `developerApiKey` scheme) in `packages/contracts/openapi/trik.v1.yaml`.

## Two kinds of route

| Prefix | Who | Auth |
|---|---|---|
| `/v1/developer/*` | Owners and admins (`developer.api.manage`) | The member's session or token, `X-Workspace-Id` |
| `/v1/public/*` | A developer key | `Authorization: Bearer trk_dev_…` (live) or `trk_test_…` (sandbox); the key names its workspace, `X-Workspace-Id` is ignored |

`/v1/public/openapi.json` (no key) serves `resources/openapi/public.v1.json`; `GET /v1/track/{token}` (Orders) needs
no key either. Both answer `Access-Control-Allow-Origin: *` without credentials (`cors.open_paths`,
`App\Http\Middleware\HandleCors`).

## Tables (all on the workspace's shard, row-level security)

| Table | What |
|---|---|
| `developer_api_keys` | Name, `prefix` (`trk_dev_1a2b3c4d`), `key_hash` (SHA-256, unique), `mode` (live / test), scopes, IP allow-list, per-minute limit, monthly quota, `last_used_at` / `last_used_ip` (written at most once a minute), `expires_at` (an end date, or 24 hours after a rotation), `revoked_at` |
| `developer_api_usage` | Requests per key and month (UTC), copied from the Redis counter at most once a minute per key (`greatest()`: a late copy never lowers it) |
| `developer_webhook_subscriptions` | https URL, encrypted `whsec_` secret (`EncryptedColumns`), events, `source` (`app`: made by a member; `hook`: a REST hook a key subscribed, with `key_id`), `active`, failure streak, `failing_since`, `disabled_at` / `disabled_reason` |
| `developer_webhook_deliveries` | One row per event and subscription: payload, attempts, next try, last answer (status and 1 KB), error, duration; kept 30 days |
| `developer_otp_codes` | One-time codes: phone, `code_hash` (HMAC-SHA256 of `id|code` with a pepper derived from APP_KEY), channel, attempts, `message_id` (for the SMS fallback), `expires_at`, `verified_at`; kept 7 days |

Definer functions: `developer_key_route(hash)` (the key's workspace and id, live keys only: the request finds its shard
before any workspace is active, through `ShardRouter`) and `admin_developer_usage(workspace)` (HQ: metadata only).

## Keys and scopes (`Domain\Scope`, `Application\ApiKeys`, `Http\Middleware\AuthenticateApiKey`)

Scopes: `contacts:read`, `contacts:write`, `contacts.pii`, `conversations:read`, `conversations:write`,
`messages:read`, `messages:write`, `orders:read`, `orders:write`, `templates:read`, `campaigns:read`,
`campaigns:write`, `reports:read`, `webhooks:read`, `webhooks:write`, `otp:write`. Each maps to the member permission
needed to grant it (`Scope::ALL`, plus `Scope::ALSO_NEEDS`: `orders:write` also needs `orders.orders.create` and
`orders.orders.confirm`): the grant ceiling, so an admin without `contacts.pii.view` cannot make a key that reveals
phones. The ceiling holds for the key's whole life (`KeyCeiling`, checked on every request): a key does only what the
member who made it (or last rotated it or changed its scopes) can still do; demoted, its scopes shrink; gone from the
workspace, the key answers 403 `key-suspended`. Rotating needs the same: the rotating member must be able to grant
every scope of the key, and the new key is theirs. Without `contacts.pii` phones and emails are masked everywhere a key reads them (`ApiCaller`, read by
`PersonalDataMask::reveals()`).

The middleware (`api-key:<scope>`), in order: a per-address failure limiter (30 a minute, then 429), the key's shape,
its route (definer function; the shard that answered is remembered), the feature flag (404), suspension (423), the key row inside the workspace
(`hash_equals`, live, not expired; a refusal here counts as a failure too), the IP allow-list (`ip-not-allowed`), the
maker's current permissions (`key-suspended`, `KeyCeiling`), the scope (`insufficient-scope`), the limits
per key (default 120 a minute, at most 1,200) and per workspace (600), the monthly quota (`monthly-quota-exceeded`).
At most 20 active keys per workspace. Every create, change, rotation and revocation is in the audit log (prefix only).
A rotation keeps the old key 24 hours (never longer than an earlier rotation gave it) and moves its REST hooks to the
new key; a revocation is immediate and removes them.

Sandbox (`trk_test_`): every check runs, nothing is sent (messages answer `status: sandbox`, codes are `000000`),
responses carry `Trik-Sandbox: true`. Sandbox and live idempotency keys and codes never mix.

## Webhooks (`Application\Webhooks`, `Application\Jobs\DeliverWebhooks`)

Events (`Domain\EventType`): `order.created`, `order.updated`, `order.status_changed`, `order.address_fixed`,
`order.delivery_changed`, `conversation.opened`, `conversation.assigned`, `conversation.closed`, `message.received`,
`contact.created`, `contact.updated`, `campaign.started`, `campaign.completed`, `campaign.failed`,
`campaign.cancelled`, `automation.run_completed`, `automation.run_failed`, and `ping` (tests). Wildcards `order.*`
and `*` are expanded when saved.

Payload `{id, type, created_at, workspace_id, data}`, signed like the store webhooks
(`App\Support\Webhooks\WebhookSignature`: `Trik-Signature: v1=HMAC-SHA256(secret, "<ts>.<body>")`, receivers refuse
timestamps more than 5 minutes away), sent by `App\Support\Webhooks\WebhookSender` (shared with Commerce): `SafeUrl`
(https, port 443, public addresses, checked again on every attempt: DNS rebinding), no redirects, answers read up to
1 MB (`ResponseLimit`), 10 s timeout. Retries after 1 min, 5 min, 30 min, 2 h, 6 h and 12 h, then `failed` (replay
from the log). A subscription failing 10 attempts in a row for 72 hours is switched off (`disabled_reason: failing`) and
the owners get a queued email (`WebhookDisabledNotice`); switching it back on clears the streak. Lab workspaces and
workspaces without the flag send nothing. Whose turn it is (`App\Support\Webhooks\AddressTurns`, shared with Commerce): one worker at a time per
address, in the order the events happened, also after a worker was killed; an address that is away rests a minute; a slow one comes last.

Which subscriptions want an event is a cached index per workspace (`Generational`, `developer-webhooks`): an event
nobody subscribed to costs one cache read (rebuilt at least every 10 minutes). REST hooks of a key without
`contacts.pii` (after `KeyCeiling`) get phones and emails masked, and stop when the key expires or its maker leaves. A
webhook made in the app reveals phones and emails only when the member who made it (or last changed its address)
holds `contacts.pii.view`.

## Event sources

Outbound events come from in-process events through `App\Support\Events\EventPublisher` (after commit), so the outbox
(#29) can take them over without changing this module: `Application\Listeners` maps `OrderChanged`,
`OrderDeliveryChanged`, `ConversationAssigned`, `CustomersWrote` (opened), `MessagesLogged` (inbound only) and the
generic `App\Support\Events\IntegrationEvent` (published by Inbox for open/close, Contacts for `contact.*`, Campaigns
for `campaign.*` and Automations for `automation.*`).

| Emits | Listens to |
|---|---|
| Outbound webhooks (above) | `OrderChanged`, `OrderDeliveryChanged`, `ConversationAssigned`, `CustomersWrote`, `MessagesLogged`, `IntegrationEvent`, `MessageStatusChanged` (failed one-time codes, for the SMS fallback) |

## Messaging API (`Application\ApiMessaging`, #146)

`POST /v1/public/messages`: a text inside the 24-hour window or an approved MARKETING / UTILITY template, from a
chosen, the conversation's or the default number. Refused for blocked customers, without consent, in quiet hours
(marketing) and past the budget's hard stop, like campaigns and automations. Queued through
`WhatsApp\SendMessage::fromNumber` and marked automatic. The message row keeps the sending key's id
(`whatsapp_messages.api_key_id`, also for one-time codes), so its cost can be split per key. `Idempotency-Key` required (`App\Support\Http\KeyIdempotency`,
shared with the store API, scoped per workspace and key mode).

## One-time codes (`Application\OneTimeCodes`, #287)

`POST /v1/public/otp` sends a 6-digit code (10 minutes, 5 attempts) through an approved AUTHENTICATION template
(`WhatsApp\SendMessage::secret`: the message log keeps a copy with dots, the real one travels in an encrypted job) or
by SMS (`App\Support\Messaging\SmsSender`, through the encrypted `SendCodeBySms` job). No SMS provider is connected yet, and the
fake sender is not `usable()` in production: there `channel: sms` answers 409 `sms-unavailable` and `sms_fallback` is dropped
(a sandbox key's code is never sent, so it still works). With a provider, `sms_fallback` replaces the code of a failed
WhatsApp send with a new one by SMS. Limits: one
code a phone every 30 s and 5 an hour (advisory lock per phone), 30 a minute per key, and per caller IP across every
key and workspace 30 sends and 60 checks a minute (`developer.otp.per_ip_per_minute`,
`verify_per_ip_per_minute`; 429 `rate-limited`). The code is never logged.

The sending is stored with the code (`StoredJobs`), so a code that was accepted is sent although the process died right after it; never after its life. **By SMS at most once:** the row says that the code
went to the gateway (`sms_claimed_at`) before it does. A worker killed there, or a gateway without a clear answer, isn't repeated: the code is good if it arrived, and a new one can be asked for after 30 seconds. An
SMS provider throws `SmsNotTaken` for what it surely didn't take; only that is tried again.

## Developer tools (#288)

- `scripts/developer/public-api.py` generates `apps/api/resources/openapi/public.v1.json` (only the public paths and
  what they reference) and `docs/api/trik-public-api.postman_collection.json` from the contract; `--check` fails when
  they are stale. `TrackingAndDocumentsTest` checks the document's paths against the contract.
- Code samples (curl, JavaScript, PHP) and the Zapier, Make and n8n setup are in the seller guide.

## Scheduled work

| Command | When | What |
|---|---|---|
| `developer:sweep` | every minute | On each shard: wakes the delivery job for workspaces with deliveries due (a retry's time, a lost push) |
| `developer:sweep --prune` | daily at 04:50 | Deletes delivery logs older than 30 days and one-time codes older than 7 days, in batches |

## Configuration (`config/developer.php`)

Keys: 20 per workspace, 24 h rotation overlap, 120 requests a minute per key (`DEVELOPER_API_REQUESTS_PER_MINUTE`, at
most 1,200), 600 per workspace (`DEVELOPER_API_WORKSPACE_REQUESTS_PER_MINUTE`), 20 allow-list entries. Webhooks: 20
subscriptions per workspace, 10 s timeout, 1 MB answers, the backoff above, 100 deliveries per job, disabled after 10
failures over 72 h, logs kept 30 days. Messages: 60 a minute per key (`DEVELOPER_API_MESSAGES_PER_MINUTE`). Codes: 6 digits, 600 s, 5 attempts, 5 per phone an hour, 30 per key a minute,
30 s between resends, kept 7 days.

## HQ

`GET /v1/admin/workspaces/{workspace}/developer` (`platform.diagnostics.view`): keys (prefix, scopes, limits, requests
this month and last) and webhooks (host only, failures). Never a key, a secret or a full address.

## The public REST resources (#284)

Each module owns its public controller (`modules/<Module>/src/Http/PublicApi`) and its routes under
`/v1/public/...` with `api-key:<scope>` (no member session, no `throttle:api`: the key's own limits apply). They share
`App\Support\Developer\PublicInput` (the caller, unknown fields and filters refused with 422 `unknown-fields`,
`updated_since`) and present records with `PublicContact`, `PublicOrder` and the existing presenters. Each route also
carries its module's own feature flag after the key (`feature:contacts`, `inbox`, `orders`, `campaigns`, `reports`: 404
where it is off, as in the app). Filtering customers by `phone` needs `contacts.pii` (403 `pii-required`, as
`PersonalDataMask::guardPhoneSearch()` for members), and a sandbox find-or-add without it answers the same for a known
and an unknown number.

| Resource | Routes | Scope |
|---|---|---|
| Customers | `GET contacts`, `GET contacts/{id}`, `POST contacts` (find or add by phone, idempotent), `PATCH contacts/{id}` | `contacts:read` / `contacts:write` |
| Conversations | `GET conversations`, `GET conversations/{id}`, `POST …/assign`, `POST …/close` | `conversations:read` / `conversations:write` |
| Messages | `GET conversations/{id}/messages` | `messages:read` |
| Orders | `GET orders`, `GET orders/{id}`, `POST orders` (source `chat`, idempotent), `PATCH orders/{id}` (address, flag, note), `POST orders/{id}/cancel` (store rules: 409 `invalid-transition`) | `orders:read` / `orders:write` |
| Templates | `GET templates` (the number's, from the provider) | `templates:read` |
| Campaigns | `GET campaigns`, `GET campaigns/{id}`, `POST campaigns/{id}/start` (a draft, now or at `schedule_at`) | `campaigns:read` / `campaigns:write` |
| Reports | `GET reports/dashboard`, `GET reports/funnel` | `reports:read` |

Phones and emails are masked without `contacts.pii`. A sandbox key (`trk_test_`) validates and answers without
writing. Assigning through the API needs a teammate who can see conversations (422 `assignee-cannot-view`) and is
recorded as a person's assignment with the reason `api`; closing and assigning send the usual events with `by: api`.
Polling triggers for Zapier, Make and n8n use `updated_since` and the records' ids for dedupe.

## Not done here

The embeddable order-tracking widget and a Zapier / Make app listing (an owner step) are to do.
