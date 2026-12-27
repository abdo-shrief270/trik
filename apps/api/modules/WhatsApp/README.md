# WhatsApp

Connected numbers, sending, templates, media and webhook intake — behind one provider contract,
so the MVP runs on a BSP (360dialog, [ADR 0009](../../../../docs/architecture/adr/)) and later
moves to Trik's own Meta Cloud API access without feature code changes.

**Phase:** Launch · **Table prefix:** `whatsapp_`

## Providers

| Provider | `provider` value | Webhook | Auth | Missing capabilities |
|---|---|---|---|---|
| 360dialog (MVP) | `360dialog` | per number: `POST /webhooks/whatsapp/360dialog/{number}` | `D360-API-KEY` per channel; webhook secret header set by Trik | `number_info` |
| Meta Cloud API, Trik's app | `meta_cloud` | one for every number: `GET/POST /webhooks/whatsapp/meta_cloud` | bearer token; `X-Hub-Signature-256` with Trik's app secret | `configure_webhook` (set in the Meta dashboard) |
| Meta Cloud API, the seller's app | `meta_cloud` | one per app and workspace: `GET/POST /webhooks/whatsapp/meta_app/{app}` | system user token with `appsecret_proof`; `X-Hub-Signature-256` with that app's secret | the same (`OwnMetaApp` sets the address) |
| Fake (not in production) | `fake` | per number, like 360dialog | none | — |
| Lab (System Lab and test numbers only) | `lab` | per number | none | never calls WhatsApp |

Template edits (`template_edits`: change a submitted template in place) are Meta's only; 360dialog answers
`UnsupportedCapability` (the template manager says 422 `template-edit-unsupported`: delete and create it again).

Moving a number to another provider = update its `provider`, `external_id` and `credentials` (`ConnectNumber`'s `replaces`). Nothing else changes.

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
| `Contracts\WhatsAppProvider` | send (text, template, buttons, lists, link buttons, product cards, media, reactions), mark read, templates, media download (`downloadMedia(id, maxBytes)`: a fresh lookup, the size checked before and after) and upload (`uploadMedia`), number info, webhook setup |
| `Contracts\SendsConcurrently` | what a provider needs beside it to have many campaign messages on their way at once (Meta, 360dialog) |
| `Contracts\WebhookAdapter` | verify a delivery, normalise it to `InboundMessage` / `StatusUpdate` |
| `ProviderRegistry` | the adapter for a connected number |
| `CampaignRecipients::recent(phones, since)` | the last campaign message sent, delivered or read to each phone since a time (Automations' "campaign reply" trigger) |
| `ConnectNumber` | connect a number with provider credentials, or turn a connected one into the same phone on another provider or app (`replaces`) |
| `OwnMetaApp` | a number on the seller's own Meta app: connect, add the app, replace token or secret, move, new verify token |
| `MetaApps` | the seller's apps: what the API says about them (`describe()`), saved and dropped with their numbers |
| `NumberDirectory` | the active workspace's numbers for other modules: active, phone digits, the default number, default teams, `businessPhones()` (connected business numbers' phones, never the test number: Billing's country check in HQ) |
| `SendMessage` | log as queued and send on the queue with retries (records `sent_by`; `automatic: true` for messages Trik sends on its own, carried on `LoggedMessage` and stored on the message: `automatic` in the API, #553; `apiKeyId`: the developer API key that sent it, stored as `api_key_id` for the per-key cost split) |
| `OutgoingMessages` | request rules and builder for outgoing messages, shared by every endpoint that sends |
| `MessageComposer` | builds what an agent sends (#65, #66): feature flags, stored files (`media.file_id`), reactions and quoted replies by Trik's message id, product cards from Commerce's catalogue |
| `MessagePresenter` | messages in the API shape with their files and the messages they quote, for a whole page in two queries |
| `MessageHistory` | a customer's messages across the workspace's numbers (the inbox); `latestMatches()` the newest message matching a search per phone (`whatsapp_search_message_matches`, a definer function on the active workspace, for the inbox snippet, #548) |
| `SendBroadcast` / `CancelBroadcast` / `BroadcastStats` | queue (streamed), stop, and count a broadcast (Campaigns) |

## Events

| Emits | Listens to |
|---|---|
| `MessagesLogged` (conversation messages written, either direction; **inside** the transaction, for set-based listeners: the inbox, and stop words in Contacts) | — |
| `MessageReceived` (once per message; redeliveries dropped) | — |
| `MessageStatusChanged` (sent → delivered → read, or failed; never backwards) | — |
| `MessagesDelivered` (every message and broadcast send that **became** delivered or read in a batch, with Meta's `pricing`; **inside** the transaction, once per batch: MessageCosts prices them in one statement) | — |

## Storage (shaped for [ADR 0010](../../../../docs/architecture/adr/0010-scale-path-30k-messages-per-second.md))

| Table | What | Partitioned |
|---|---|---|
| `whatsapp_numbers` | connected numbers, encrypted credentials | no |
| `whatsapp_meta_apps` | sellers' own Meta apps: app id, encrypted app secret and verify token | no |
| `whatsapp_webhook_events` | raw deliveries (`only_statuses`: nothing but statuses in it); dropped after `WHATSAPP_WEBHOOK_RETENTION_MONTHS` | monthly |
| `whatsapp_messages` | conversation messages (inbox), both directions | monthly |
| `whatsapp_broadcast_sends` | campaign sends, one row per contact; kept apart from conversations | monthly |
| `whatsapp_broadcast_stats` | counters per broadcast and status (#354) | no |
| `whatsapp_early_statuses` | statuses that came before their message's id was stored; a row lives for seconds, at most about 10 minutes (one that names a single message still to be tried again: until that is settled, two hours at most) | no |
| `whatsapp_reactions` | jobs a batch set off, between its commit and the queue; a row lives for milliseconds, longer only when a worker was killed | no |
| `whatsapp_inbound_keys` | de-duplication of inbound provider ids (pruned after 30 days) | no |

`php artisan whatsapp:maintain` (scheduled daily) creates partitions three months ahead, drops expired ones,
prunes keys and complains if rows ever land in a `_default` partition.

## How a webhook flows

1. The controller finds the workspace with a narrow `SECURITY DEFINER` function (no cross-workspace reads),
   activates it, verifies the signature/secret, stores the raw payload and answers `200`. What Meta sends to Trik's own address
   takes a **short way** (`MetaIntake`): the API's worker (`bin/frankenphp-worker.php`) asks it before a request is built, and it stores the
   delivery with one statement (`whatsapp_webhook_accept`, a narrow definer function: it finds the workspace by the number and gives back only
   its id). It only ever says yes: a wrong signature, too many of them, a body that is too large and an account's news go the usual way, which knows
   how to refuse. `WHATSAPP_SHORT_INTAKE=false` turns it off.
2. `ProcessWebhookEvents` drains a workspace's pending deliveries **500 at a time**: customers' messages one batch at a
   time per number, statuses beside them in any order (see "Message order"). A batch costs a fixed number of queries whatever its size: one de-duplication insert,
   one message insert, one `UPDATE … FROM (VALUES …)` per table for statuses. For messages the texts of the statements are fixed, too, so the
   session keeps their plans (see "What a message costs").
3. A delivery that fails is tried twice at once, then again on its own (30 seconds later, then minutes), and the rest go through; after 5 attempts it is parked.
4. Events: `MessageReceived` / `MessageStatusChanged` per conversation message,
   `BroadcastProgressed` per broadcast per batch (never per campaign message).
5. **What the batch sets off is stored with it** (`Reactions`, `App\Support\Queue\BatchJobs`): the events are published at the end of the batch's transaction, and the jobs their listeners queue (`HandleReply`,
   automations, routing, the AI agent…) are written into `whatsapp_reactions` instead of the queue. Right after the commit they go to the queue in one step and the row is deleted. A worker killed in between
   leaves the row, and the number's next worker queues it first, seconds later. A job is queued once: Redis remembers the row's id for ten minutes. A listener that throws is reported and loses only its own
   changes and jobs. So a listener of `MessageReceived`, `MessageStatusChanged` or `CustomersWrote` queues a job, and leaves everything slow or visible to others to it. With the `sync` queue the events are published after the commit.

### Statuses that come before their message

WhatsApp can report on a message before Trik has stored its id (`provider_message_id`): a status and the answer to the send take different roads, and the
Go dispatcher writes outcomes in batches. Such a status matches no row. It is kept in `whatsapp_early_statuses`, in the batch's own transaction, and
`ApplyEarlyStatuses` applies it 2 seconds later (one job per workspace for all of them), or `whatsapp:sweep` within a minute or so, in the same way as any other.

- **Whoever stores ids knows nothing of this.** The job looks which kept statuses have a message by now, so it doesn't matter whether a PHP drain, a single send
  or `whatsapp_dispatch_finish` stored the id, who committed first, or who died in between. Looking for kept statuses while storing an id would need a lock against
  the status arriving at that moment, in every writer, and the Go function can't price a message.
- **Once each:** a status is deleted in the transaction that applies it, two runs never take the same one, and a status still only moves a message forward.
- **Statuses of messages Trik didn't send** (the seller's phone app, another platform, an old number) can't be told apart one by one. They are kept only while Trik
  sends from that number: a single message in the last 3 hours, or a campaign with sends waiting or that moved in the last 10 minutes. Otherwise one statement
  per batch finds that out and nothing is written. What was kept and has no message after 10 minutes (`LIFE_MINUTES`) is deleted, right after a last look. Only one that names a
  single message that is still queued stays: its next try can come later than that (a paused number, workers that were away), and must know that WhatsApp has it.
- **Kept:** the number, WhatsApp's message id (it encodes the customer's phone, as in the raw deliveries), times, price category and error. No phone or text of its own.
- **When the answer never came** (a timeout, a worker killed with it; a campaign gives such a send up as `send-outcome-unknown`), the status says itself whose it is: Trik sends the id of its own row along
  (`biz_opaque_callback_data`, `Domain\SendTag`; Laravel and the Go dispatcher alike), and Meta puts it into every status of that message
  ([reference](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/status)). A status with it that has no message is always kept, and
  `LateReceipts` gives a message that **failed without an id** WhatsApp's id and counts it as sent; from there the statuses move it on to delivered or read, with its cost and the campaign's counters. A single
  message is asked for by its own job before it is sent **again**: one that WhatsApp reported on isn't. Only in its own workspace, and from the number that sent it.
  Meta alone: 360dialog doesn't document the field, so its numbers go without it, and nothing links the status to the message there. Meta's page doesn't say which statuses carry it; a `failed` one is read the same way if it does.

Measured on 2026-12-25 on the shared server (one worker, batches of 500 campaign statuses, 6,000 a run): about 2,750 a second before and
2,650 after for messages with an id (the runs differ by more than that); 2,400 when every one is early, then 3,400 a second in the job; looking at 6,000 that have no message takes 70 ms.

### What a message costs

Most batches are of one or two messages, so what counts is what a batch costs whatever its size. Measured on 2026-12-27 with batches of about 1.6 messages, per message:

| | Before | Now |
|---|---|---|
| Statements, accepting it and the drain together | 19.3 | 13.4 |
| Trips to PostgreSQL | 52 | 13.4 |
| Plans made | 16 | about 2 (the statements that have nothing to plan) |
| Laravel, accepting it | 4 statements, the whole framework | 1 statement, before a request is built |
| PostgreSQL for a receipt (batches of about 10) | 2.2 ms, a third of it planning | 1.0 ms |
| PostgreSQL's CPU, planning alone | 11.6 ms, 4.0 ms | 4.0 ms, 0.3 ms |
| The API's CPU; the worker's | 6.6 ms; 9.1 ms | 3.3 ms; 4.0 ms |

(A shared, busy server with small limits: compare the columns, not the milliseconds. What a real run carries is in [ADR 0017](../../../../docs/architecture/adr/0017-go-services-first-step.md).)

Where it went, and what keeps it there:

- **One trip for a query** (`ATTR_DISABLE_PREPARES`, `config/database.php`): PDO prepared, executed and deallocated each one.
- **Kept plans** (`App\Support\Database\Kept`): planning a statement on a partitioned table with row-level security took longer than running it. A kept statement has one
  text: lists go in as one array or JSON value, columns by name, the status in a partial index's condition as a literal. A plan is at most 30 seconds old, because it is
  made for the table as it was (this month's part is empty on its first day).
- **A plan is made for the shop that is active at that moment**, and a worker serves them all. One made in an empty shop read all of a big one's sends for each receipt (300 ms instead of 13).
  So the receipts' updates and the campaigns' counters keep a plan for each workspace, and the look-ups of contacts and of open confirmations are planned each time. `KeptPlansTest` runs the drain in an empty shop, then in a big one, and
  counts the rows PostgreSQL reads.
- **The session is told its workspace only when that changed**, never trusting what a transaction set.
- **Live updates:** one call to Centrifugo for a batch on a connection that stays open, and the badges only when they changed.
- **A listener isn't built for nothing.** Building the confirmation engine took 0.7 ms for each batch. A listener of `MessagesLogged`, `MessageReceived` or `CustomersWrote` is a static method or a closure
  that looks first whether there is anything to do.
- `BatchProcessingTest` fails when one message costs another statement, another number of them than a hundred do, or one that is planned each time. The load test's table says what an event costs, in numbers that
  don't depend on the machine.

What was tried and didn't pay: fewer btree indexes (an index costs a message a few microseconds; the two on `whatsapp_webhook_events` that hold only what waits, and those of `whatsapp_messages`, all have a reader),
row-level security itself (about 5 µs a statement once its plan is kept), opcache and its compiler for the workers. What is left in PostgreSQL is mostly the writing itself: about 4.5 kB of WAL and 27 records for a message, a third of
the message insert for the words' search index (GIN), and `inbox_conversations`, whose `last_message_at` is in two or three indexes, so its update can't be HOT.

## Message order

A customer who sends 1, 2, 3, 4 is shown and answered in that order, and replies to one customer leave in the order they were written, on any
number of workers.

| Where | How | Limit |
|---|---|---|
| **Taking messages in** | One batch at a time per number (`NumberLock`, held until what the batch sets off is queued; see "When a worker is killed"). A worker that finds a number taken goes on to other work; the holder looks for more after it let go, so nothing waits for the minute sweep. Deliveries with only statuses (`only_statuses`, `DeliveryKind`) take no lock. The order is `created_at`, the moment a delivery was accepted, to the microsecond, whether Laravel or the Go writer stored it | A worker killed in the middle frees its number at once; the next one goes on within about 4 s |
| **The thread** | A message is stored at the time WhatsApp says it was written (`created_at`; `received_at` too), and ids follow the arrival. Threads, cursors, searches and exports sort by the two. Open screens hear where a late one belongs (`late_message_at` in `conversation.updated`) | WhatsApp's times are whole seconds: within one second, the order of arrival |
| **What a message sets off** (buttons, address replies, automations, the welcome message, the AI agent) | One line per customer (`App\Support\Queue\Turns`): a job runs when the ones before it are done, and what it queues itself goes right behind it. A job out of turn is put aside, no worker waits | A job that keeps failing holds the customer's next ones for 60 s, then they go; its retry comes late |
| **A button pressed earlier, delivered later** | Compared with the time of the last answer (`confirmation_runs.answered_at`, `couriers_rescues.answered_at`): it doesn't undo it | - |
| **Replies** (`SendOutgoingMessage`) | One line per number and customer, in the order they were written | One that keeps failing holds the next for 10 minutes (five or six tries, so WhatsApp being slow or down for some minutes loses nothing), is marked failed (`send-overtaken`) and never sent. With nothing behind it, it has all its tries. One whose worker was killed comes back after 65 s and is sent, unless it is stored as sent already; when it isn't back after 75 s, the line goes on without it. A pause Meta puts on the number (a campaign's, as a rule, also one the Go dispatcher sends) spends neither the hold nor a try: the line waits, until `whatsapp:sweep` fails what is queued for two hours |

### When a worker is killed

SIGKILL, out of memory, the server's restart: the worker says nothing, and its job comes back after a minute (`App\Support\Queue\RecoveringRedisQueue`): too long for a chat.

- **The number is free at once.** `NumberLock` is an advisory lock of the worker's PostgreSQL session: it ends with the process, after the open transaction was rolled back or
  committed. No time runs out, so a slow worker never loses its number. PostgreSQL notices also in the middle of a statement (2 s) and when the whole machine is gone (a minute):
  `server_options` in `config/database.php`.
- **A worker that only lost its connection** (PostgreSQL started again, a failover) loses the number, too. It stores nothing more of that batch, and never reads on the new session Laravel opens for it: it would
  lock the oldest deliveries without having the number, and who has it by then would skip those and store the later ones first. It takes the number again from the start, or leaves it to who has it. What it had
  stored already is complete: the next worker queues what it set off (`whatsapp_reactions`), and it queues nothing twice.
- **Somebody comes back.** Whoever stores a delivery queues the drain's job and the same job once more with 3 seconds' delay (`ProcessWebhookEvents::wake()`, at most one per workspace). That
  second look queues the next one as long as something waits, so neither the next message nor `whatsapp:sweep` is needed. It takes only what nobody has tried yet.
- **A message that is in the log is sent, or says why not.** The sending of a single message is stored with it (`App\Support\Queue\StoredJobs`, table `queue_stored_jobs`) and queued right after the commit. A process that is
  killed in between (a request, a worker), or a Redis that is away, leaves the row: the customer's next message takes it along, before itself, and otherwise `queue:resume-stored` queues it within a minute. Once,
  whoever finds it. **Too late** is decided by the job, whatever kept it (`send-too-late`, failed and never sent):

  | Message | Not sent any more after |
  |---|---|
  | A one-time code | its life (10 minutes) |
  | An answer by Trik itself: the welcome and away message, the AI agent's | 10 minutes: the chat has gone on, or the shop is open again |
  | Everything else: a person's reply, order confirmations and reminders, deposit and payment links, delivery news, automations, the API | 2 hours, as `whatsapp:sweep` has it |
- **What the batch set off isn't lost** (step 5 above). The jobs take their places in their customers' lines all together, before the first can run, so the second message's never comes before the first one's.
- **Beside v1.12.0 and before** (a deploy, a rollback): a note in Redis is their lock, with its name and time, so the two never take the same number. A number whose worker of *that* release was
  killed still waits up to 75 s, and so does one of this release's for a worker of that one.

Limit: a reaction that ran and whose worker was killed before it could say so runs again (as every job): each looks at what it finds, so an order isn't confirmed twice and the AI agent answers once, but a
menu or a question can come twice.

**Developers' webhooks** go out one at a time per subscription, in the order things happened; one that failed comes again after newer ones (its `data` has the time).

What can't be guaranteed:
- **WhatsApp doesn't promise the order of its deliveries.** When 2 arrives before 1, 2 is answered first (Trik doesn't wait to see whether something is missing); 1
  still goes to its place in the thread, and the buttons above can't undo the newer answer.
- **The order in which WhatsApp delivers our messages to the phone.** Trik sends the second only after WhatsApp accepted the first.
- **Campaign messages** and replies to the same customer are not in one line, nor are chats on two of the shop's numbers, nor the away notice in a
  conversation that was open already.
- **While receiving moves between Laravel and the Go services,** a delivery that still waits in Redpanda is stored after a newer one Laravel stored itself: ADR 0017, 4, says how to switch.
- A delivery that fails twice (a fault of ours) doesn't hold up the customer's later ones.

A new job that answers a customer implements `InOrder` with `WaitsItsTurn` (`JobsInOrderTest`). The lines need the Redis queue; `sync` keeps the order by itself.

Measured on 2026-12-25 on the shared server (one worker, batches of 500, existing conversations): 1,400 messages a second (365 ms a batch, two thirds of it in
PostgreSQL), 4,400 statuses a second (115 ms, 70% in PostgreSQL), 2,300 of the usual mix (three statuses to a message). Before: 500, 1,400 and 850; most of
that time went into building listeners that had nothing to do. On 2026-12-27, with kept plans, 6,000 waiting messages took one worker 2.5 s instead of 3.4 s.

## Broadcasts

`SendBroadcast` queues one template to many numbers: `handle()` for a list, `stream()` for chunks (an audience read
from the database, flat memory: 100,000 contacts in one transaction, 1,000 rows per insert). The daily cap (#424) is
checked under a per-workspace lock and a broadcast over it is refused whole (403 `broadcast-daily-cap`); a
disconnected number is 409 `number-disconnected`. Nothing is half-queued.

Sending is `DrainBroadcast`, one job for every 2,000 sends and at most `WHATSAPP_BROADCAST_DRAINS` (default 8). A run (`Sending\BroadcastRun`) has **many calls to WhatsApp on
their way at once**, so one worker keeps an ordinary number's own rate (76 a second: 95% of Meta's 80) instead of waiting for one answer after the other (about six a second until v1.13.0). It is
a loop that never waits for an answer:

1. **Begin** a tenth of a second's worth (8 of an ordinary number) in one statement: still `queued`, nobody's (`FOR UPDATE SKIP LOCKED`), the attempt counted, a lease of 2 minutes. Parallel drains never
   take the same send. Blocked customers are failed here (one query for all of them); nothing is begun for a disconnected number or a suspended workspace.
2. **Call** each at its own moment on the number's clock (`SendRate::moments()`), over connections that are kept (curl_multi, `Sending\OpenCalls`). The **window**, how many calls may be open: the number's rate × the
   time WhatsApp takes to answer (measured, the last answers count most) × 1.5, at least 8 and **never more than 100 in a worker**: about 18 at 150 ms, 100 from about 0.9 seconds on. While WhatsApp fails it shrinks with each failure.
3. **Write down** what came back, many outcomes and the counters in one transaction, a tenth of a second after the first at the latest (`Sending\BroadcastSends::finish()`). While PostgreSQL is away or starts again, a run and `SettleOpenCalls` keep them for ten
   seconds, and so do sends that are handed back (only while they have the very lease they were begun with: said twice, it never frees what another worker calls). A value it doesn't take
   costs only its own message. Redis isn't needed for it: what an answer says about the number (`Answers::tell()`) comes after. A run that breaks off, because Redis or PostgreSQL is away, waits for
   its last answers itself, and so does a worker that ends by an exception.

| What | How |
|---|---|
| **At most once** | A send that was begun and has no outcome is *in doubt*: never sent again. When a worker is killed that is every call it had open (about 12 at 150 ms, 100 at most) and up to a tenth of a second's more that were begun and never went out; once their 2 minutes are over they are failed with `send-outcome-unknown`. A worker that is stopped (a deploy, its hour, its memory) leaves none: it writes its last answers down first, as it does before a job that takes minutes (`LongQueue`); one that is killed because another job passed its time leaves them. The same at once when WhatsApp gives **no clear answer** (below) |
| **curl never repeats a request** | When a kept connection closes without an answer, curl sends the same POST again by itself, and the customer would get the message twice. It is asked right before each request goes out (`OpenCall::leaves()`), and the second time is refused |
| **Cancel, suspension, disconnect** | `CancelBroadcast` turns every queued send into `cancelled` in one statement. What was already begun still goes out (a tenth of a second's worth), what is on its way ends, and their outcomes are written over `cancelled` |
| **Throttle, hold** | No call after the answer that says so; what was begun and not called is handed back and counts no attempt. Other workers see it within 50 ms |
| **Right of way** | A run ends after a second when somebody waits (below) and doesn't wait for its open calls: they stay open in the worker process, and `SettleOpenCalls` writes their answers down between the next jobs, each in its own workspace, and before the worker ends |
| **Its time** | A run begins nothing after `WHATSAPP_BROADCAST_RUN_SECONDS` (30) and queues a fresh one. The last run comes back for what waits for its next try, or is held by somebody else |
| **An outcome names its attempt** | A late one never touches a newer attempt; `sent` still corrects a send that was given up as unknown meanwhile |

A provider that can't have many calls open (Fake, Lab) sends one by one in the same loop: `Contracts\SendsConcurrently` is Meta's and 360dialog's. `resume()` queues drains again (Campaigns does it for a broadcast
that stopped moving).

**Campaigns wait behind everything else, on the same workers** (`App\Support\Queue\CampaignQueue`). A worker of `--queue=default` serves two kinds of queues:

- Its own queues first: customers' messages, order confirmations, team replies and the rest.
- When nothing is due there, the campaigns. Each has a queue of its own, `campaigns:<workspace>:<campaign>`, for its drains and for the jobs that write its audience
  (`StartCampaignJob`, `ContinueCampaignJob`). The seller served least recently is next, so one with many or big campaigns gets no more than the others.
- A run that has the worker looks twenty times a second whether something waits there or for another campaign. After one second it makes way (as many runs as jobs wait); when nothing waits it goes on for its 30
  seconds. It waits for no answer then, so a customer's message waits for about a second at most, also while WhatsApp is slow or hangs.
- Where the workers' own queues are never empty, each worker still gives campaigns a turn every 10 seconds.

The server needs no setting for it and no other worker: more `WORKER_REPLICAS` serve both. HQ › Health shows the campaigns' queues as one row, `campaigns`. After going back to v1.11.0 or before
nobody reads those queues; the tick wakes each campaign after five minutes, or half an hour when it had been woken shortly before.

**Counters (#354):** `whatsapp_broadcast_stats` keeps, per broadcast, how many sends are in each status now (`queued`,
`sent`, `delivered`, `read`, `failed`, `cancelled`). Every writer moves them **in the transaction of its own write**, one statement per
batch (`BroadcastCounters`): the insert, the outcomes of a drain, each webhook batch (from `RETURNING old/new`), cancel and the
sweep. So a worker killed at any moment leaves them right. Until v1.11.0 a drain wrote them at the end of its run: a killed worker lost up to 30 seconds of them, `queued` stayed too high
and the campaign was "sending" for ever. `whatsapp:sweep` finds those (sends queued by the counters, none in the table, nothing moved for two minutes) and `RecountBroadcast`
counts the sends again while it holds the counters' row, which every writer needs before it can commit. `BroadcastStats` reads them (and the daily cap's use) for other modules; reports never count the sends table.

Workers must listen on `WHATSAPP_QUEUE` (default `default`); the campaigns' queues come with it.

**Go in front (ADR 0017), off in production.** `services/webhook-intake` and `services/message-writer` can take step 1 over for Trik's own Meta address:
the writer stores deliveries through `whatsapp_ingest_store()` (checks that the number is the workspace's, connected and on Trik's app; a second try stores
nothing), and `php artisan whatsapp:wake` queues `ProcessWebhookEvents` for the workspaces that function names with `NOTIFY`. From step 2 on nothing
changes. `only_statuses` marks deliveries with nothing but statuses. A change to `MetaDelivery::split()`, `meta()` or its limits changes
the Go intake and `packages/contracts/fixtures/meta-webhook.json` with it: `MetaWebhookFixtureTest` holds both to the file.

## HTTP API (`/v1`, signed in, `X-Workspace-Id` required)

| Method | Path | Permission | |
|---|---|---|---|
| GET / POST | `/whatsapp/numbers` | numbers.view / manage | list (with health, `meta.limit`) / connect by hand (402/409 over the limit) |
| PATCH / DELETE | `/whatsapp/numbers/{id}` | numbers.manage | label, colour, default team (#267) / disconnect |
| PUT | `/whatsapp/numbers/{id}/own-app` | numbers.manage | the seller's own Meta app: add, replace, move to it (feature `own_meta_app`) |
| POST | `/whatsapp/numbers/{id}/own-app/callback` | numbers.manage | a new verify token, and the address set at Meta again (feature `own_meta_app`) |
| GET / POST | `/whatsapp/numbers/{id}/health` | numbers.view / manage | health panel / refresh now (once a minute) (#54) |
| POST | `/whatsapp/numbers/{id}/alerts/{alert}/dismiss` | numbers.view | hide a health alert for yourself (stored server-side, `whatsapp_number_alert_dismissals`; the panel marks it `dismissed`, the list's `recent_alerts` stops counting it) |
| POST | `/whatsapp/numbers/{id}/test-message` | numbers.manage | send a test text; the delivery back verifies the webhook (#48) |
| GET / POST | `/whatsapp/numbers/{id}/messages` | numbers.view / messages.send | message log / send (`type`: text, template, buttons, media, list, cta_url, product, products, reaction) |
| GET / POST / DELETE | `/whatsapp/numbers/{id}/templates[/{name}]` | templates.view / manage | the provider's templates (raw); POST and DELETE need an `Idempotency-Key` |
| POST, GET | `/whatsapp/onboarding`, `/whatsapp/onboarding/{id}` | numbers.manage | start the signup / read it (feature `whatsapp_onboarding`) |
| POST | `/whatsapp/onboarding/{id}/complete` | numbers.manage | finish it: `state` + the provider's ids |
| POST | `/whatsapp/test-number`, `/whatsapp/test-number/inbound` | numbers.manage | the test number (#268) / "a customer writes" |
| GET / POST | `/whatsapp/templates` | templates.view / manage | the template manager (#52): list / create (draft or `submit`) |
| GET / PATCH / DELETE | `/whatsapp/templates/{id}` | templates.view / manage | read / edit (and resubmit) / delete (`Idempotency-Key` required) |
| POST | `/whatsapp/templates/{id}/submit` | templates.manage | submit for review (`Idempotency-Key` required: a retry never submits twice) |
| GET, POST | `/whatsapp/template-library`, `/whatsapp/template-library/{key}/use` | templates.view / manage | ready templates (#53) / copy one as a draft |

## Connecting a number (#48, #330)

`OnboardNumber` + one `Application\Contracts\OnboardingProvider` per provider (config `whatsapp.adapters.*.onboarding`):

| Provider | Launch | Complete with | What Trik checks and does |
|---|---|---|---|
| 360dialog | `redirect` to the Hub's partner permission page (`D360_PARTNER_ID`) | `client_id`, `channel_id` from the redirect | the channel is the partner's and that client's (Partner API, with the partner credentials from the vault); creates the channel's API key |
| Meta | `embedded_signup` config (`META_APP_ID`, `META_ES_CONFIG_ID`) for the web app's FB SDK | `code`, `waba_id`, `phone_number_id` | exchanges the code (app secret), the number is in that WABA, subscribes the app, registers the number (a random PIN, kept encrypted) |
| Fake | `instant` | `outcome` (success, cancelled, rejected, number_registered, token_invalid), `phone` | nothing leaves Trik |

- `POST /whatsapp/onboarding` stores the session with a random 48-character `state` (only its SHA-256 is kept) that
  expires after `whatsapp.onboarding.expires_minutes` (60). The state goes to the provider and must come back:
  a different one is 403 `onboarding-state-invalid` and changes nothing (CSRF). The session is the workspace's (RLS):
  another workspace gets 404 even with the state.
- Complete runs in one transaction with the session locked: `ConnectNumber` (credentials encrypted, `EncryptedColumns`),
  the webhook set up, the number's health read. A replay of a completed session answers the same number (200);
  a failed one answers 409 `onboarding-closed` with its `failure_code`.
- Stable failure codes: `onboarding-cancelled` (409), `onboarding-rejected` (422), `number-registered-elsewhere` (409,
  on WhatsApp in another account/BSP), `onboarding-token-invalid` (422), `number-connected-elsewhere` (409, another Trik
  workspace), `onboarding-expired` (410), `plan-number-limit` (402), `number-limit` (409). A provider that is down or
  throttling answers 503 `onboarding-provider-unavailable` and the session stays pending (retry).
- Audited: `whatsapp.number_connected`, `whatsapp.onboarding_failed`.
- **Webhook check:** `webhook_verified_at` is set by the first delivery for the number (any status or message);
  the Fake provider simulates one at once; `POST /numbers/{id}/test-message` makes one for real providers.
- The WABA id and the phone number id stay readable (webhook routing needs them); the tokens are in `credentials`.

## A seller's own Meta app

Feature `own_meta_app` (off in production until HQ turns it on). What Meta allows, with links, and what is not confirmed:
[`docs/integrations/own-meta-app.md`](../../../../docs/integrations/own-meta-app.md). Before it, a number connected by hand sent and never received: its deliveries are signed
by the seller's app, and Trik checked them with its own app's secret (401).

- **One row per app and workspace** (`whatsapp_meta_apps`), shared by the workspace's numbers on that app; `whatsapp_numbers.meta_app_id` points at it.
  The app secret and the verify token (made by Trik) are in its `credentials`, encrypted; the access token and its `appsecret_proof` stay in the
  number's, so a send reads one row as before. The row goes with its last connected number.
- **Connect** (`POST /whatsapp/numbers` with `credentials.app_id` and `app_secret`): `OwnAppChecks` asks Meta, then `ConnectNumber` saves, then the callback
  address is set at Meta (the app's own address and fields, and the account's override; an address of another tool on the app is left alone).
  `own_app.callback` is `manual` with `callback_error` (`app`, `account`) when Meta refused one: the seller pastes the address and the verify token.
  Every refusal has a stable code (`own-app-…`) and saves nothing. Meta's own messages are never repeated: they can quote a token.
- **Webhooks** (`WebhookController::ownApp`): the address finds the app and its workspace (definer function), the signature is checked with that app's secret only
  (an empty or unreadable one never verifies, and never falls back to Trik's), and only that workspace's connected numbers on that app are taken from
  the payload. Another seller's number or account in it is dropped, with 200: a signature proves the sender, not whose number it names. An unknown address answers
  as a wrong signature does (401). Bad calls count per address and caller together, and unknown addresses per caller: Meta calls from the same few IPs
  for every seller, so one app that keeps calling after it was disconnected holds up nobody else, Trik's shared address included.
- **One workspace per account and app**: Meta keeps one address for that pair, so a second workspace on both is refused (409 `own-app-account-elsewhere`), after
  Meta agreed they are theirs. Two workspaces may share an app for different accounts; the app's own address stays the first one's.
- **The verify token** is only in the answer that made it, until Meta's handshake confirmed the address; then `POST …/own-app/callback` makes a new one.
- **`own_app.state`**: `waiting` until the first signed delivery that names the number (an account event doesn't count), then `receiving`
  (`whatsapp.number_receiving` on `inbox:{workspace}`).
- **Existing numbers** connected by hand keep sending. `needs_own_app` marks the ones nothing ever arrived for (not those from Trik's own signup): the app shows a
  notice with one form (the app id and secret; the token stays).
- **Replace**: a new secret counts for every number on the app (their proofs are renewed in the same transaction); Meta repeats what was refused in between.
- **Move**: from Trik's app (it keeps receiving there until its own app delivers once), from 360dialog (only the same phone), and back through the signup
  (`MetaApps::numberWithPhone`): always the same number here. Leaving an app queues `ReleaseMetaCallback` (encrypted), which takes Trik's address off the
  account at Meta if it is still ours.
- **Rollback to v1.8.0**: these numbers keep sending; their address answers 404 and Meta repeats for up to 7 days. An app left behind by a number v1.8.0
  disconnected is dropped by `whatsapp:maintain`.
- Audited: `whatsapp.number_connected` (`via: own_app`), `whatsapp.own_app_updated` (which values, never the values), `whatsapp.own_app_callback_renewed`.
  30 checks an hour per workspace (`OwnMetaApp::CHECKS_PER_HOUR`).

## Number health (#54)

`NumberHealth` keeps per number: `quality_rating`, `messaging_tier`, `throughput_level`, `name_status`,
`account_status`, `policy_flags`, `health_checked_at`, `health_error`.

- Refreshed hourly (`whatsapp:health`, every shard, a `RefreshNumberHealth` job per number in its workspace; test and
  Lab numbers skipped), by `POST …/health`, when a number connects, and by Meta's account webhooks
  (`phone_number_quality_update`, `account_update`, `phone_number_name_update`), routed by WABA
  (`whatsapp_webhook_route_waba`, a definer function) to each workspace with a number on it.
- **Alerts** (`whatsapp_number_alerts` + `whatsapp.number_alert` on `inbox:{workspace}` + an email to the owners,
  queued after commit): `quality_dropped`, `number_flagged`, `number_restricted`, `name_declined`, and
  `tier_limit_near` at 80% of the tier (unique customers in template and broadcast messages in 24 hours; checked after
  a broadcast is queued and at each refresh; once in 20 hours). The owners' emails and the workspace's name come from
  `Workspaces\Application\WorkspaceDirectory`. Each member can dismiss an alert for themselves
  (`whatsapp_number_alert_dismissals`, per user, on the shard).
- **No provider call inside a transaction**: `ConnectNumber`, `OnboardNumber::complete()` and `NumberHealth::refresh()`
  ask the provider first and save in a short transaction afterwards (onboarding completions are serialised by a lock
  per signup, 409 `onboarding-in-progress`; 409 `number-connect-in-progress` keeps the signup pending).
- **The tier feeds the daily broadcast cap** (#554): `DailyBroadcastLimit::tierLimit()` takes config
  `whatsapp.tier_limits` for the number if set, else the stored tier (`TIER_250` → 250 … `TIER_UNLIMITED` → none).

## Send rate and retries (#330)

- Per number: `SendRate::messagesPerSecond()` (80, or 1,000 when Meta reports `HIGH` throughput; `WHATSAPP_DEFAULT_MPS`). The number has **one clock** for everybody who sends from it, every worker and
  every single message: each takes its own moment there, 95% of the rate apart (`SendRate::moments()`; in Redis, by Redis's own time). A campaign books at most a quarter of a second ahead, so a reply comes that soon, and a
  moment missed by more than 40 ms is lost, not made up for.
- A throttle (HTTP 429 or Meta codes 4, 80007, 130429, 131056) pauses the **whole number**: the provider's Retry-After
  when it sends one (1–600 s), else 2, 5, 15, 30, 60 s by attempt; a pause is never shortened. Single sends
  (`SendOutgoingMessage`) and broadcast drains wait it out without calling the provider, and a single send spends no try on it (only
  131056, too many messages to one customer, does). A 5xx or timeout backs off
  only that message (2^attempt, at most 60 s). A campaign's message is given up after five tries, but never because the *number* was throttled: all that were on their way meet that together.
- **No clear answer** (`ProviderRequestFailed::$mayHaveArrived`): the request left, then a timeout, a lost connection, or a 5xx that isn't the API's own error (a gateway's page; 503 too: it may have
  passed the request on). The customer may have the message, so a **campaign** fails it with `send-outcome-unknown` and never sends it again. What WhatsApp certainly didn't take is tried again: never
  connected, throttled, or the API's own error with a 5xx or a code worth a retry. `packages/contracts/fixtures/whatsapp-send-answers.json` holds this and the Go dispatcher to the same answers.
  **Order confirmations, replies and everything else through `SendOutgoingMessage` are sent again** after the same answers, as ever: one that never arrives is worse there than one that arrives twice.
- **An outage doesn't use up a campaign** (`CampaignHold`): after eight failures in a row the number's campaigns wait 2 seconds, then one call at a time is a probe and each failed one doubles the wait, up to a minute.
  It costs the customers who were being called when it began: about 12 at 150 ms an answer.
- **On Meta a receipt puts such a send right**, in PHP and in Go: see "Statuses that come before their message". On 360dialog it stays "may have arrived".

### Campaigns through the Go dispatcher (`Application/Dispatcher`, ADR 0017)

Where the feature `go_dispatcher` is on (off by default; numbers on Meta or 360dialog, and only with `REDPANDA_PROXY_URL`), a drain job plans instead
of sending. `BroadcastHandover` leases the campaign's next sends (`WHATSAPP_DISPATCH_WINDOW_SECONDS`, 20, of them at the number's rate), fails those to
blocked customers, adds the personal links and writes `whatsapp.send_batch.v1` records to `trik.whatsapp.sends`; it comes back every 5 seconds until
nothing is queued. `services/dispatcher` sends them and writes outcomes and counters through the `whatsapp_dispatch_*` functions
(migration `2026_12_31_002100`), so the campaign page, the tick, the reports and the webhooks work as before.

- **A send belongs to whoever holds its exact `lease_until`.** Every claim writes a new one, and the dispatcher's begin asks for it; a run in PHP claims and begins in one statement. Two senders,
  a late record or a hung worker can't both send it. A send that was attempted and has no error is in doubt and never claimed again.
- **One clock per number:** `whatsapp_number_pace` (`NumberPace`) once a number has been handed over; `SendRate` then uses it instead of the one in Redis.
- **The switch may turn in the middle of a campaign**, both ways. Runbook: `docs/runbooks/dispatcher.md`.

## Several numbers (#267) and the test number (#268)

- `label`, `color` and `default_team_id` per number (`PATCH`); a new conversation on the number starts in that team
  (`RecordConversationActivity`). The inbox filters by `number` (also in saved views).
- Limit: the plan's `numbers` where billing is on (402 `plan-number-limit`), else `WHATSAPP_MAX_NUMBERS` (20,
  409 `number-limit`); checked under a per-workspace lock when a number connects. Test and Lab numbers don't count.
- **Test number:** one per workspace (`is_test`, provider `lab`, label "Test number"), allowed outside the sandbox
  because it is a test number; `test: true` in every resource (numbers, templates, health). Nothing it sends leaves
  Trik; templates on it are approved at once; `POST /whatsapp/test-number/inbound` plays a customer through the real
  webhook intake. Never the default number, never in the health job.

## Template manager (#52) and library (#53)

`whatsapp_templates` keeps Trik's copy of each template (fields + Meta components, status, rejection reason, library
key). `TemplateReview::check()` runs Meta's rules before a submission (422 `template-invalid` with `problems`:
variables in order and not at the edges, examples, lengths, buttons, header format); a draft is only held to the field
limits. Status follows `message_template_status_update` webhooks (pending, approved, rejected, paused, disabled,
flagged, in_appeal) with a suggested fix for Meta's common rejection reasons (`TemplateReview::suggestion()`, Arabic and
English). Edit and resubmit edits the template in place where the provider can (Meta); delete removes it at the
provider (every language of the name). Templates made through `/numbers/{id}/templates` are tracked too.
`TemplateLibrary` holds 11 templates in Egyptian Arabic, Gulf Arabic and English (confirmation, address request, six
shipping updates, review request, re-order, abandoned cart) with the variables Trik's flows fill; the confirmation is
`LabProvider::APPROVED` word for word.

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

**Languages in other modules' settings** (`TemplateLanguages`): Confirmation, Couriers and Selling refuse a template named
with a language it isn't approved in (422 `template-language-not-approved`, with `approved_languages`), only when Trik
knows it: approved in another language and not in this one, on every number that may send it. Only what the request changes
is checked, against the number's last list of templates (the picker's, 5 minutes): never a provider call. An unknown name, a
template in review and a number without a recent list are accepted.

## Media, reactions and interactive messages (#65, #66)

Behind the flags `media` (files, reactions, quoted replies) and `interactive_messages` (lists, link buttons, product
cards); reply buttons and media links work as before. Everything but a template is a session message (the 24-hour
window applies, 409 `window-closed`).

- **Inbound files.** The webhook batch never downloads: it stores the message with `attachment_status: downloading` and
  queues one `FetchInboundMedia` per 10 files after its commit (still a fixed number of queries per batch). The job
  asks the provider for a fresh download URL (they last 5 minutes), checks the size before and after (the kind's
  limit), stores the file through Media (scanned there) and sets `attachment_id`. Provider media ids expire (Meta: 30
  days): an unknown id is `expired`; over the limit `too_large`; an outage retries (5 tries, 30 s to 30 min) and ends
  `failed`. It publishes `message.attachment` on `inbox:{workspace}`. With `media` off, files stay `not_downloaded`.
- **The message API.** Every message has `attachment` (the stored file, or why there is none) and `quoted` (the message
  a reply quotes or a reaction is on). Inbound `content` adds `location`, `contacts` (phones and emails masked without
  `contacts.pii.view`), `reaction` and `reply` (`{id, title, description}` of a reply button, list row or template quick
  reply: the id Automations' `button_reply` trigger and `message.reply_id` condition use).
- **Outbound files.** `media.file_id` names an upload (`POST /v1/media`); the send waits on the queue while it is being
  scanned (up to 15 minutes, then fails `media-scan-failed`), fails `media-quarantined` / `media-scan-failed` /
  `media-deleted`, uploads it to the provider once per number (`uploadMedia`, the id reused for 25 days) and sends it
  by id. A WebM recording ffmpeg could not convert goes as a document.
- **Reactions and quoted replies** name the customer's message by Trik's id (`reaction.message_id`,
  `reply_to_message_id`): only that customer's messages (422 otherwise).
- **Interactive** (`Domain\Messages`, WhatsApp's limits checked before anything is queued): `buttons` (1-3, title 20,
  id 256, text or image header), `list` (1-10 sections, 10 rows in all, row id 200, title 24, description 72, button 20,
  body 4,096), `cta_url` (https only, button 20), `product` (a Meta catalogue card when the number has a `catalog_id`
  (`PATCH /whatsapp/numbers/{id}`), the product's SKU as retailer id; otherwise a link button to its page with its
  picture, name and price), `products` (a catalogue list, up to 30, needs `catalog_id`).
- **Selling in chat** (`chat_commerce`, WP23): `product` refuses a product out of stock (422 `out-of-stock` with in-stock
  `alternatives`) and sends a built-in product, one without an https page, or `product.action: add_to_cart` as a card
  with an "Add to cart" button (`trik:s1:add:<product>`; the Selling module handles the tap); `products` takes
  `collection_id` instead of `product_ids`, leaves out what is out of stock, and without a Meta catalogue sends the first
  10 as a list whose rows add to the customer's cart (no more 422 `catalog-not-connected` there).

## Not yet

- Media header samples are passed through as given (an upload handle or URL): Trik doesn't upload them to Meta's
  resumable upload API yet.
- Cost import (#330).
- Location and contact cards sent by agents, and stickers from the web app (the API sends any stored WebP as a sticker).
- Product cards from Meta catalogues need the catalogue linked to the WABA in Meta Commerce Manager (an owner step) and
  the SKUs in Trik's catalogue to match the catalogue's retailer ids.
- Endpoint paths for 360dialog's Partner API, templates, media and webhook config follow its v2 docs; check them against a sandbox key once the partner agreement (#328) is signed.
