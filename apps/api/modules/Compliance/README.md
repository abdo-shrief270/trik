# Compliance

Privacy requests, retention and policy guardrails: the privacy requests store platforms send (Shopify's mandatory
webhooks, #333), customers' own requests recorded by the seller (#293, flag `data_requests`), and retention periods with
a daily purge (#294, flag `retention`).

**Phase:** Launch  ·  **Table prefix:** `compliance_`

## How a privacy request runs

1. A platform webhook arrives (`POST /webhooks/shopify/compliance`, see the Commerce README) and `RecordPrivacyRequest` stores it
   **once per delivery** in each workspace concerned: kind, origin, and the subject (phones, order ids, store), **encrypted**.
   Audited as `compliance.request_received`.
2. `ProcessPrivacyRequest` (queue, 5 tries with backoff) widens the subject through every registered
   `App\Support\Privacy\PersonalDataSource` until it stops changing (a store → its order ids → their phones), then:
   - `data_request`: asks each source to **export**; the result is kept encrypted for **30 days** (`compliance:prune` drops it
     daily) for the store owner to download. Audited as `compliance.data_exported`;
   - `customer_redact`, `shop_redact`: asks each source to **redact**, in one transaction. Audited as `compliance.data_redacted`
     with the counts per source.
   Once done, the request no longer names anyone (the subject is cleared).

| Kind | Sources do |
|---|---|
| Orders | Exports the subject's orders from that source. Redaction anonymises the customer on those orders (name, phone, address, note, and free-text `reason`s in the timeline through the narrow `orders_redact_event_reasons()`, as the timeline is append-only); items, amounts and dates stay for the seller's books. Chat orders are the seller's own records and are not touched by a store's request. |
| Contacts | Exports the contact; redaction clears the name. The phone stays: it is the seller's own WhatsApp conversation with the person. |
| Commerce | Redaction deletes raw store deliveries about the subject; `shop_redact` deletes the store record (with its deliveries and order versions). A `customer_erase` also deletes the store webhook deliveries in and out that name the phone. |
| Messages (WhatsApp) | Exports the latest 5,000 messages with the number (and how many campaign sends); `customer_erase` deletes them and the campaign sends. |
| Conversations (Inbox) | Exports the conversations with their internal notes; `customer_erase` deletes them (notes and assignment history cascade). |
| Automation runs | Exports the runs with the automation's name; `customer_erase` deletes them. |
| Developer logs | Exports one-time codes sent to the number (when and how, never the code) and how many webhook deliveries named it; `customer_erase` deletes both. |
| Address requests (Confirmation) | `customer_erase` also clears the phone kept on confirmation runs. |

**Finding a number in free text** (stored webhook payloads, delivery bodies): `App\Support\Privacy\PhoneInText`
(follow-up 2026-12-22) matches the number as written (`+20 101 234 5678`, `0020-…`, `010 1234 5678`, `(010) 1234-5678`,
a JSON-escaped tab) on token boundaries, so run-together digits (an order number, a timestamp) never match. The same
pattern works in PHP (`matches()`) and in PostgreSQL (`payload::text ~ ?`, `pattern()`). Commerce's webhook-log erasure
(today: every digit stripped, the national digits anywhere) and Developer's delivery erasure (today: the unspaced number
only) are to move to it; those modules belong to other follow-up tracks.

### Direct requests (#293, flag `data_requests`)

`POST /v1/compliance/requests` (owners and admins, `compliance.requests.create`, `Idempotency-Key`) records a customer's
own request: `data_request` (their data) or `customer_erase` (to be forgotten). `DirectRequests`:

- **verifies the requester:** `whatsapp_chat` means the request came from the same number on WhatsApp, and that number
  wrote to the workspace in the last 30 days (checked; 422 `requester-not-verified` otherwise). `email`, `document` and
  `in_person` need a `reference` (how it was checked). The method, reference and the check are stored encrypted;
- **is idempotent:** an HMAC of the workspace and the number (`subject_hash`, cleared once done) finds an open request
  of the same kind, which is returned (200) instead of a second one; an advisory lock covers a double submit;
- **has a deadline:** `due_at` = now + `COMPLIANCE_SLA_DAYS` (30). The list shows `overdue` and `meta.overdue`;
  `compliance:prune` logs `compliance.requests_overdue` with the count (never who) every day;
- runs in the same `ProcessPrivacyRequest` as store requests (the workspace's shard, one transaction, contacts last).

**Erasure** (`customer_erase`, `DataSubject::$erase`): the contact is deleted (its consents and events cascade);
messages, conversations (with notes and assignment history), automation runs, campaign sends and store webhook logs
naming the number are deleted; orders are **anonymised and kept** for the books (amounts, items, dates) and moved to the
workspace's erased-customer placeholder contact (`ContactDirectory::erasedPlaceholder()`: phone `0`, blocked, no name),
because orders must reference a contact. Invoices and message costs never name customers. **Opt-outs outlive the
erasure** (owner decision 2026-12-18): before the contact goes, each opt-out it had becomes a "do not message" tombstone
(Contacts' `OptOutTombstones`, `contacts_optout_tombstones`: the number sealed with `TOMBSTONE_KEY`, the purpose, the
source, the day; no readable data; in production an erasure fails and is retried while that key is missing), so the number comes back opted out if it is imported or created again, and campaigns,
automations and back-in-stock alerts skip it. A customer who never opted out leaves nothing. Raw WhatsApp webhook events
(partitioned, dropped after 2 months by `whatsapp:maintain`) are not searched.

A module joins by implementing `PersonalDataSource` and registering it in its provider:
`app(PersonalDataRegistry::class)->register(MySource::class)`.

## HTTP

| | |
|---|---|
| `GET /v1/compliance/requests` | `compliance.requests.view`: requests, status and counts, never the subject |
| `GET /v1/compliance/requests/{id}/export` | `compliance.requests.export`: the data export, as an attachment, `no-store`; the download is audited |
| `POST /v1/compliance/requests` | `compliance.requests.create`, flag `data_requests`: a customer's own request (above); 201, or 200 with the open one |
| `GET /v1/compliance/retention` | `compliance.retention.view`, flag `retention`: the periods, limits, what is never purged, the last run |
| `PUT /v1/compliance/retention` | `compliance.retention.manage`, flag `retention`: change them (audited `compliance.retention_changed`) |

Owners and admins have every permission; read-only members see retention; agents none.

## Retention (#294, flag `retention`)

Per workspace (`compliance_retention`), every period `null` (kept) by default:

| Setting | Limits | Purges, when older |
|---|---|---|
| `conversations_days` | 30 to 3,650 | messages and internal notes (the conversation row stays; its preview is cleared); the AI agent's copies: customer text, replies and corrections on its answers (the answer rows stay for the results), hand-off summaries, voice note transcripts |
| `media_days` | 7 to 3,650 | image, video, audio, document and sticker messages: the media reference is removed, the message stays marked `expired` |
| `logs_days` | 7 to 3,650 | campaign sends (not queued ones), finished automation runs, processed store webhook deliveries, finished outbound webhook deliveries, the assignment timeline, the AI actions log |

**Never purged** (the books and the law): orders, invoices, payments, deposits, subscriptions, message costs, contacts,
consents, "do not message" tombstones (only the workspace's deletion removes them), audit logs, privacy requests. Erasing a customer is a privacy request, not retention.

`compliance:retention` (daily 05:10, one server) lists, per shard on the owner connection (ids only), the workspaces with
a period and queues one `PurgeRetainedData` each, inside the workspace (unique per workspace). The job checks the flag
and deletes set-based, in batches of `compliance.retention.batch` (5,000) rows, at most `max_batches` (20) per kind a
day (partitioned tables by `(id, created_at)`); what is left goes the next day. `last_run_at` and `last_result` (rows
per kind) are kept on the settings. Defaults in `config/compliance.php`.

## Tables

`compliance_requests`: one row per request per workspace, unique per (origin, delivery); `subject`, `export` and
`verification` encrypted; `requested_by`, `due_at`, `subject_hash` for direct requests.
`compliance_retention`: one row per workspace (RLS), the periods and the last run.

## Not yet

A form in the web app to record a customer's own request (`POST /compliance/requests` works; the page lists, exports and
sets retention); a customer asking through a public form (today the seller records it);
purging raw WhatsApp webhook events by customer (they age out in 2 months).
