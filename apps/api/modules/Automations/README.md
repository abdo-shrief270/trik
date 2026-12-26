# Automations

Rules, flows and journeys (WP21: #245, #240), keyword and FAQ answers (#131) and the recipe library (#130). The
seller app's screens are `apps/web/layers/automations` (list, builder, runs).

**Phase:** Growth  ·  **Table prefix:** `automations_`  ·  **Feature flag:** `automations` (`FEATURE_AUTOMATIONS`;
`none` in production, `all` elsewhere)

## The model

An automation is a **trigger**, optional **entry conditions** and **steps**. Sellers edit a **draft**; **publishing**
checks it in full and freezes it as a numbered **version** (`automations_versions`). A run keeps the version it
started with, so editing or republishing never changes a customer's journey half-way. Older versions can be restored
(published again as a new version).

```
draft ──publish──▶ active ◀──resume── paused
  ▲                  │  └──pause──────▲
  └── edit (draft) ──┘                │
active / paused / draft ──archive──▶ archived   (live runs end: exit_reason "archived")
```

Pause stops new runs (live runs carry on); archive ends them too.

### Definition (`Domain\Definition`)

```json
{
  "trigger":    {"type": "keyword", "keywords": ["السعر", "price"], "match": "word"},
  "conditions": [{"field": "contact.language", "op": "eq", "value": "ar"}],
  "exit":       {"on_order": true},
  "settings":   {"purpose": "utility", "cooldown_minutes": 0, "once_per_contact": false},
  "steps": [
    {"id": "answer", "type": "send_text", "text": {"ar": "…", "en": "…"}},
    {"id": "wait",   "type": "wait", "minutes": 1440},
    {"id": "check",  "type": "branch", "condition": {"field": "contact.orders", "op": "gt", "value": 0}, "then": "thanks", "else": null},
    {"id": "thanks", "type": "send_template", "template": {"name": "review_request_ar", "language": "ar", "params": ["{{contact.first_name}}", "{{order.number}}"]}}
  ]
}
```

- **Limits:** 64 KB, 50 steps, 10 conditions, 30 keywords, waits from 1 minute to 90 days, texts up to 1,024
  characters, 10 template parameters.
- **Graph:** steps go on to `next` (default the next in the list; `null` ends). A branch goes to `then` / `else`.
  `stop` and `handoff` end the run. On publish: every reference exists, there is no loop (a run takes each step at most
  once), and every step can be reached from the first.
- **Drafts** may be incomplete (no trigger or steps yet, a `next` to a step still to add) but not wrong: each value is
  checked when saved.
- **Variables** (`Domain\Placeholders`): `contact.name`, `contact.first_name`, `order.number`, `order.total`,
  `order.status`, `order.tracking_url` (the courier's), `order.tracking_page` (Trik's own, the courier's while `customer_pages` is off), `order.tracking_number`, `order.courier`, `cart.url`, `cart.total`, `keyword`.
  Any other `{{…}}` is refused. A template step whose variable is empty fails (`missing-variable`) rather than send a
  half-filled message.
- **Conditions** (`Domain\Condition`): `contact.language`, `contact.tag` (has / not_has), `contact.tier`,
  `contact.orders`, `contact.marketing_consent`, `contact.attribute.<key>` (custom fields: eq, neq, contains, exists,
  not_exists; compared folded), `order.status`, `order.total` (piastres), `order.payment` (cod / prepaid),
  `conversation.window_open`, `time.business_hours` (the Team module's working hours).

### Triggers (`Domain\TriggerType`)

| Trigger | Starts when | Key (one run per key) |
|---|---|---|
| `keyword` | a customer's message matches a keyword (exact, word or contains) | `msg:<message>` |
| `message_received` | any customer message no keyword rule answered (`new_conversation_only` optional) | `msg:<message>` |
| `campaign_reply` | a customer replies within `within_hours` (default 72) of a campaign message | `msg:<message>` |
| `order_created`, `order_confirmed`, `order_shipped`, `order_delivered`, `order_cancelled` | `OrderChanged` | `order:<id>:<trigger>` |
| `order_refused` | the order is returned without having been delivered | `order:<id>:order_refused` |
| `order_out_for_delivery`, `order_delivery_failed` | the courier's tracking (Couriers, via `OrderDeliveryChanged`; #568): out for delivery, a failed attempt | `order:<id>:<trigger>:<event>` (each attempt and each delivery round its own run) |
| `cart_abandoned` | an open cart with a phone is `after_minutes` old (15 minutes to 7 days; the minute tick) | `cart:<id>` |
| `contact_tagged` | a person (or the inbox's rules) adds the tag to the customer's conversation | `tag:<tag>:<customer>:<minute>` |
| `customer_inactive` | the customer's last order was `days` ago (7 to 365; the tick, once a day in the workspace's time zone, page by page) | `inactive:<customer>:<date>` |

### Steps (`Domain\StepType`)

| Step | Does | Needs from the publisher |
|---|---|---|
| `send_text` | a free text, only inside the 24-hour window (`window-closed` otherwise) | — |
| `send_template` | an approved MARKETING or UTILITY template (the only way outside the window) | — |
| `wait` | waits (the minute tick wakes it) | — |
| `branch` | goes to `then` or `else` by a condition | — |
| `tag` | adds or removes a conversation tag | `inbox.conversations.reply` |
| `assign` | assigns the conversation to a person and/or a team (`source` auto, reason `automation`) | `inbox.conversations.assign` |
| `handoff` | assigns, leaves a note for the team, and ends the run | `inbox.conversations.assign` |
| `set_field` | sets a custom field on the customer | `contacts.contacts.update` |
| `create_note` | an internal note on the conversation (written as the publisher, `[automation name]` first) | `inbox.conversations.reply` |
| `webhook` | POSTs JSON to a public https address, once | — |
| `stop` | ends the run | — |

**The publisher's ceiling:** an automation acts with the permissions of the person who published it (403
`missing-permission` with `permission`, `step` and `path` otherwise), so `automations.automations.manage` is no way
round the inbox or contacts permissions. Messages need nothing more: sending them automatically is what the
permission is for. A webhook payload carries the customer's phone only if the publisher had `contacts.pii.view`
(`automations_versions.publisher_pii`). **The ceiling is checked again when each step runs:** a publisher who lost the
permission (a new role) or left the workspace fails the step (`publisher-missing-permission`, the run fails and the
automation shows it as `last_error`: someone who still holds it publishes again), and the webhook stops carrying the
phone.

### Segment conditions (#75, #124)

`contact.segment` (`member` / `not_member`, a segment id) holds when the customer is in the dynamic segment now
(`RunFacts` asks Contacts' `Segments::contains`, once per run step). Publishing checks the segment exists in the
workspace (and that `crm` is on). Customer merges (#273) move runs to the merged customer; a live run of the source in an
automation where the target already has one ends (`exited`, `merged`).

## The engine

- **Entering** (`Application\Enrollment`), each check in order, the reason recorded nowhere but returned: the feature,
  the automation active, the trigger, the customer (blocked customers never enter), the entry conditions, then under a
  per-customer advisory lock: `once_per_contact`, `cooldown_minutes`, and **at most
  `automations.max_runs_per_contact_per_day` (10) runs a customer a day across all automations** (the storm guard).
  The run is inserted with `insert … on conflict do nothing` on two unique indexes: one run per automation and trigger
  key (a webhook delivered twice, a retried job) and one live run per automation and customer.
- **Running** (`Application\RunEngine`, job `AdvanceRun`, unique per run while queued): up to `steps_per_job` (25)
  steps a job, each in its own transaction with the run row locked. **Each step is recorded once**
  (`automations_run_steps`, unique `(run_id, step_id)`), in the same transaction as what it did: a message is queued
  (the outbox) with its step row, so a retried job finds the row and moves on; nothing is sent twice. A webhook is the
  exception (an outside call can't share a transaction): its row is written `pending` first, the call made after the
  commit, then the row updated; a job that died in between marks it `failed` (`outcome-unknown`) rather than call
  twice. Only the answer's status is used: it is asked for uncompressed and cut past `webhook_max_response_bytes`
  (64 KB); a cut answer with a 2xx status counts as delivered. A job whose tries are spent fails its run (`error`)
  rather than leaving it for the tick to wake again and again.
- **Waits** are rows: `status = waiting`, `next_at`. `automations:tick` (every minute, on each shard's owner
  connection) reads due runs through a partial index (`next_at where waiting`), at most `automations.tick_limit`
  (2,000) a shard, plus runs left `running` for `stuck_minutes` (10) by a dead worker (their `updated_at` moved on as
  they are picked up, so the oldest never crowd out the rest), and queues `AdvanceRun` inside each workspace. The
  scheduled triggers (abandoned carts, win-backs) are queued too, one `RunScheduledTrigger` job per automation (unique
  while queued): carts a batch (`scheduled_batch`, 500) a tick; a win-back day is claimed by its first page and goes
  on page by page, each page queueing the next. Suspended workspaces wait.
- **Exits:** with `exit.on_order`, the customer's next order ends their live runs (`exited`, `ordered`); runs started
  by that same order carry on. Abandoned-cart runs end when the cart is bought before a message goes
  (`cart-completed`). `stop` and `handoff` end a run.
- **Failures:** a failed step fails the run (`error` with the code) and sets the automation's `last_error` (shown in
  the list). Skips are not failures: the run goes on.
- **History:** finished runs are deleted after `automations.keep_days` (90) by `automations:tick --prune` (daily).

A run sends at most `max_messages_per_run` messages. A template step's approval is looked up before its transaction
(`Messaging::prefetchTemplate`: it may ask the provider when the number's cached list lacks it), so the provider is never
called while the run's row is locked. Abandoned carts are read by (update time, id) from `cursor_key` (Commerce's
`AbandonedCartPages`): carts updated at the same moment at a batch boundary are never skipped. A key that no longer
matches `cursor_at` (the release before moves only that one) is not read. Run history and test
runs mask customers' names (`M•••`, `Domain\NameMask`) for people without `contacts.contacts.view`.

### What every message respects (`Application\Messaging`)

- **Blocked customers:** nothing (`contact-blocked`).
- **The 24-hour window:** free texts only inside it (`window-closed`); templates outside it.
- **Consent:** the text's `settings.purpose`, or the template's own category as WhatsApp has it, decides (`opted-out`).
  A STOP stops both.
- **Quiet hours** (Campaigns' `campaigns.quiet_hours`, the workspace's time zone): marketing waits until they end (the
  step is retried then); utility goes.
- **The marketing budget's hard stop** (#560): a marketing template over the cap is skipped
  (`message-budget-reached`).
- **Cost:** each step records its estimate in USD micros (`cost_micros`): 0 for texts and for utility templates inside
  the window, else the rate card's price for the customer's market. Run detail and stats sum it, with an EGP estimate.
- **Number:** the step's `number_id`, else the number of the customer's conversation, else the workspace's default.
  Messages are marked `automatic` (they answer nothing: the conversation still waits for a person).

## Keyword and FAQ answers (#131)

On the inbound hot path, per webhook batch:

1. `Listeners::customersWrote` (at the end of the batch) checks the flag (cached) and reads the workspace's published automations
   from a Generational cache (`automations-index`: one query on a miss, none on a hit; bumped when an automation is
   published, paused, resumed, archived or its priority changes). Keywords are folded once, when the index is built.
2. Each message is folded (`Domain\TextNormalizer`: NFKC; diacritics, Quranic marks, tatweel and invisible marks
   removed; أ إ آ ٱ → ا, ة → ه, ى → ي; Arabic-Indic and Persian digits → 0-9; punctuation to spaces; lower case) and
   matched in PHP (`Domain\KeywordMatcher`). Stop words never match.
3. **Priority:** the lowest-`priority` keyword rule that matches answers, and only it. `message_received` automations
   run only when no keyword rule answered. A keyword answer replaces the Team module's **welcome** message for that
   message (`App\Support\Automations\KeywordAnswers`); the **away** message still goes, so the customer knows when a
   person will reply.
4. One `HandleInbound` job per customer whose message matched, in the customer's line (WhatsApp README, "Message order"): their messages are answered in order. It skips customers **in the middle of a
   confirmation** (a run pending, sent, awaiting their address or the change, escalated by their reply in the last day,
   or an open address request: `Confirmation\Application\ActiveConfirmations`, one query), so an automation never
   hijacks a confirmation.

**Query budget:** the WhatsApp module's `BatchProcessingTest` (a 3-message batch) went from 16 to 17 queries (budget
under 19): the index read on a cold cache. With the index cached a batch with no match adds no query; a match adds one
job.

Review follow-ups (2026-12-22):
- The Persian yeh and kaf (ی ک, as a Persian or Urdu keyboard types them) fold into ي ك (index cache `automations-index-v2`;
  a change bumps the previous key too, for the release still rolling out).
- A "message received" automation held back for a keyword or button answer (`fallback` in the match) starts when that
  answer's run doesn't (blocked, once per customer, cooldown, the daily limit, its conditions, a run for an earlier
  message still live). A retry of the job finds this message's own run by its trigger key: still answered.
  `KeywordAnswers::answers()` takes the customer (optional): with it, a rule answers only when its run would start (`Enrollment::wouldStart`) or
  started in the last two minutes (this message's own); without it (Team today) any matching rule answers, as before.
  Team passing `$wrote->contactId` is a one-line follow-up in its module.

## Button and list replies (#66)

The `button_reply` trigger starts when a customer taps a reply button or chooses a list row (or a template's quick
reply): `reply_ids` names the ids it answers (up to 30; none for any). It answers ahead of keyword rules for that
message. The run's context keeps `reply_id`, and the `message.reply_id` condition (`eq`, `neq`, `in`) branches on it.
The id comes from `LoggedMessage::$replyId` through Inbox's `CustomerWrote`.

## Recipe library (#130)

`Domain\RecipeLibrary`: confirmation follow-up, abandoned cart, shipping updates, review request, re-order, welcome,
after-hours, and three FAQ answers (price, delivery, returns), with names, descriptions and copy in Arabic and English.
`POST /v1/automations/recipes/{key}/install` copies one into a draft (its templates' `_ar` or `_en` versions, matching
the Template library's names). Every recipe is valid and a marketer can publish it (tested).

## API

All under `/v1/automations`, behind `feature:automations`. Problem codes in brackets.

| Method | Path | Permission | Does |
|---|---|---|---|
| GET | `/` | view | list (cursor, `status`; archived only when asked) |
| POST | `/` | manage | create a draft (`automation-limit`, 200 not archived) |
| GET | `/recipes` | view | the recipe library |
| POST | `/recipes/{key}/install` | manage | a recipe as a draft (`recipe-not-found`) |
| GET / PATCH / DELETE | `/{id}` | view / manage / manage | read (with the draft), edit, archive (`automation-archived`) |
| POST | `/{id}/publish` | manage | publish (`definition-invalid`, `missing-permission`, `active-limit`) |
| POST | `/{id}/pause`, `/{id}/resume` | manage | (`automation-not-active`, `automation-not-paused`) |
| GET | `/{id}/versions` | view | versions, newest first |
| POST | `/{id}/versions/{n}/restore` | manage | publish an older version again (`version-not-found`) |
| POST | `/{id}/test` | manage | test run against a customer: what each step would do, nothing sent (`contact-not-found`, `not-published`) |
| GET | `/{id}/runs`, `/{id}/runs/{run}` | view | run history (`status`, `contact_id`), a run's steps with codes and cost |
| GET | `/{id}/stats` | view | flow analytics (#253): runs by status and exit, per step reached / done / skipped by code / failed, cost |

**Permissions** (`automations.automations.view`, `automations.automations.manage`): owners and admins (everything);
marketers view and manage; supervisors and read-only members view. Agents and confirmation agents have neither.
Phones in run history are masked without `contacts.pii.view`. Every change is in the workspace audit log
(`automation.created`, `updated`, `published`, `restored`, `paused`, `resumed`, `archived`).

## Settings (`config/automations.php`)

| Key | Default | Meaning |
|---|---|---|
| `max_runs_per_contact_per_day` | 10 | runs a customer can start a day, all automations together |
| `max_automations` | 200 | automations a workspace keeps (not archived) |
| `max_active` | 50 | active at once |
| `max_messages_per_run` | 10 | messages a run may send (`AUTOMATIONS_MAX_MESSAGES_PER_RUN`); the sending step past it fails the run, `message-cap-reached`, audited `automation.message_cap_reached` |
| `steps_per_job` | 25 | steps a job takes before queueing the rest |
| `tick_limit` | 2000 | runs the tick wakes per shard a minute |
| `stuck_minutes` | 10 | a run `running` this long is picked up again |
| `scheduled_batch` | 500 | abandoned carts read a tick, win-back customers a page |
| `webhook_timeout` | 10 | seconds |
| `webhook_max_response_bytes` | 65536 | the most of a webhook's answer read (only its status is used) |
| `keep_days` | 90 | finished runs kept |

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `InboundMatches` (as `App\Support\Automations\KeywordAnswers`) | whether a keyword rule answers a text (Team's welcome message) |
| `Automations` | create, install, update, publish, restore, pause, resume, archive |
| `Enrollment::enter()` | start a run (all the guards) |
| `RunEngine::advance()` | take a run's next steps |
| `DryRun`, `FlowStats`, `AutomationPresenter` | the test run, analytics, API shapes |

## Events

| Emits | Listens to |
|---|---|
| — | `Inbox\Application\Events\CustomersWrote` (keywords, any message, campaign replies) |
| | `Orders\Application\Events\OrderChanged` (order triggers, exit on order) |
| | `Inbox\Application\Events\ConversationTagged` (`contact_tagged`; tags an automation adds are ignored) |

Reads through other modules' Application classes only: `Contacts` (ContactDirectory, ContactConsents, ManageContact,
ContactProfile, CustomerValues, ContactAttributes), `Inbox` (ConversationReader, ConversationActions, ConversationTags),
`WhatsApp` (SendMessage, NumberTemplates, NumberDirectory, CampaignRecipients), `Orders` (OrderReader), `Commerce`
(AbandonedCarts), `Confirmation` (ActiveConfirmations), `Campaigns` (CampaignClock), `MessageCosts` (BudgetGate,
RateCatalog, LocalEstimate), `Team` (working hours).

## Tables (all RLS, on the workspace's shard)

`automations_automations`, `automations_versions`, `automations_runs`, `automations_run_steps`. Created in one
migration (new tables: no locks on existing ones).

## Not done yet

Forms in flows (#249); surveys and NPS (#255); retargeting audiences (#241); coupons
(#242); triggers for payments, low stock, ad clicks, comments and
pipeline stages; steps that create or change orders or hand over to an AI agent; signed webhook payloads; A/B splits
and goals; per-step rate limits other than the daily cap.

## The list (W41)

- `GET /v1/automations/summary?days=30` (`automations.automations.view`): every automation's runs (completed, failed),
  messages sent and estimated cost over the window, in two grouped queries on the `(workspace_id, created_at)` indexes
  (`Application\AutomationSummary`). An automation with nothing in the window is absent.
- `GET /v1/automations?sort=priority`: lower priority first, then newest (cursor on `priority`, `id`).

## Two people on one automation

Every automation has a `revision` (a hash of its name, description, priority and draft). A save, publish or restore may
send the one it was made on (`expected_revision`): when someone changed the automation meanwhile, 409
`automation-changed` with it as it is now (`current`), and nothing is saved. Checked under the row's lock; not sent: not
checked.
