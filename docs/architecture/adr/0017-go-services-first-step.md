# ADR 0017: The Go services at a peak of 15,000 events a second

- **Status:** Accepted
- **Date:** 2026-12-25
- **Related:** ADR 0010 (scale path: this is its "Launch" stage on the way to "Scale", with the dispatcher brought forward), ADR 0006 (event log), ADR 0015 (shards), #33, #95, #96, #97, #353

## Context

The owner expects a peak of **15,000 events a second, in and out together**. Every message sent comes back as about three statuses, so we plan for
**about 3,750 sends and 11,250 incoming events a second** (an assumption: a peak made of customers writing would be all incoming). ADR 0010 starts the Go
services above about 500 deliveries a second and its "Scale" stage above about 10,000. Measured before: Laravel's
intake takes about 125 requests a second per vCPU, and a campaign's drain sends one message at a time.

## Decision

```
Meta ─► edge ─► webhook-intake ─► Redpanda (trik.whatsapp.deliveries, …statuses) ─► message-writer ─► whatsapp_webhook_events ─► Laravel drains, 500 at a time
                                                                                       └─ NOTIFY ─► whatsapp:wake ─► the drain's job
Laravel (plans a campaign's batch) ─► Redpanda (trik.whatsapp.sends) ─► dispatcher ─► Meta
```

1. **The business rules stay in Laravel, once.** Go takes over receiving, storing and sending; it doesn't decide anything about a message. The
   writer stores *deliveries* in batches (`whatsapp_webhook_events`), and `ProcessWebhookEvents` applies them as today. Writing messages and
   statuses straight from Go would copy the inbox, contacts, cost and automation rules. It is done only if the load test shows that the drain is the limit. At 11,250 events a second
   that is likely for *statuses* (three of every four events, with the fewest rules), so they are measured first and on their own.
2. **Intake: Trik's own Meta address only** (`POST /webhooks/whatsapp/meta_cloud`), where the volume is. It checks the signature over the raw
   body and answers 200 only once Redpanda has the delivery on disk (`acks=all`). Otherwise 503: Meta sends it again. Everything else (the `GET`
   handshake, a seller's own app, 360dialog, the lab) stays with Laravel, so the intake knows one secret, no database and no `APP_KEY`.
3. **Nothing lost, nothing doubled.** Delivery is at least once. The intake gives each part an id (UUIDv7) and a time; both are the row's primary key, so
   the writer's second try inserts nothing. News about an account that several workspaces share becomes a row in each: its id is made from the record's id and the
   workspace, the same at every try (with the record's own id only the first workspace would get it). Redpanda offsets are committed after the database commit. Meta's own repeats are stopped where they are today
   (`whatsapp_inbound_keys`, statuses only move forward). A status that is applied before the dispatcher has stored its message's id is kept in PostgreSQL
   (`whatsapp_early_statuses`) and applied by Laravel seconds later: a table and a job, because it holds for every sender and in whichever order the two
   commit. The dispatcher knows nothing of it. A Go service that applies statuses one day has to do the same.
4. **Order: what a customer writes 1, 2, 3, 4 is stored 1, 2, 3, 4.**
   - The key is the phone number id (`waba:<id>` for account news): one number's deliveries are on one partition of a topic.
   - The intake gives a record its time and id at the moment it puts it into the producer's queue, one record at a time. Both only go up, also when the clock is
     set back, and the producer never lets a later record of a partition pass an earlier one, retries included.
   - The writer stores a partition's records in the order of their offsets and commits offsets only after the database's commit. Whoever goes on after a kill,
     a rebalance or an outage starts with the earliest that isn't stored. A record that can't be stored goes to `.dead`; the ones behind it go on.
   - `created_at` is the time of accept, to the microsecond and different for every record of an intake; the id sorts the same way. Laravel stores its own
     deliveries with the same precision: the two receive for one number at the same time while it moves to its seller's own Meta app.
   - The drain takes a number's messages in that order, one batch at a time (the WhatsApp module's README, "Message order").
   - **Several intakes:** each has its own clock and queue. Two deliveries of one number that reach two intakes within the same few milliseconds can be stored in
     either order. Meta sends them at the same time then, so there is no right order in their arrival: the customer's own time in the message decides, in the
     drain. On more than one server the clocks must be synchronised.
   - **More partitions** move numbers to other partitions, and a new one could overtake what waits in an old one. Do it only with nothing waiting: stop
     `webhook-intake` (Meta sends again what it can't deliver), wait until `trik_writer_lag_records` is 0, add them, start it. 12 per topic at the start is more
     than one server needs, so that this isn't needed soon.
   - **Back to Laravel** has the same trap: what waits in Redpanda would be stored after what Laravel stores itself. Stop the intake, wait for lag 0, then switch.
5. **A database role per service, without table rights:** `trik_ingest` for the writer (route, insert) and `trik_dispatch` for the dispatcher (the number's
   encrypted credentials, begin, finish, release, pause). Each may only execute its own narrow `SECURITY DEFINER` functions, with the workspace passed explicitly
   and checked against the number. They are two because the dispatcher must read credentials and nothing else may; it gets them only for active numbers that were
   handed to it. `trik_app` and row-level security are unchanged. No other definer function may be open to `PUBLIC` (five were).
6. **Sending is at most once**, as `DrainsBroadcastSends` is now. Laravel claims, leases, leaves out blocked customers and personalises, then hands over the
   batch (the begin looks at the block list once more: a batch can wait behind the number's other campaigns). The dispatcher counts the attempt in the database *before* the call and writes the outcome after it. A send that was begun and has no
   outcome is "in doubt" and never sent again. No access token goes through Redpanda, and no phone number: the database gives it with the begin.
   - **The lease is the claim's name.** A send belongs to a record only while its `lease_until` is, to the microsecond, the one the record holds; every claim,
     begin and retry writes a new one. So a record read twice, one whose publishing seemed to fail, and a PHP run that hung find nothing to begin.
   - **No answer means in doubt**, also a 5xx (503 too: a proxy says it when a request it passed on was cut) from a gateway that doesn't carry the API's own error. PHP's drain retried both, which could send a message twice;
     since 2026-12-26 it follows the same rule (`packages/contracts/fixtures/whatsapp-send-answers.json` holds both to it), and holds a number's campaigns after eight failures in a row as the dispatcher does. Single messages are still tried again.
   - **The rate and the pauses are in PostgreSQL** (`whatsapp_number_pace`), not in Redis: each sender of a number (the dispatcher, a PHP drain, one message of
     an agent) takes the number's next free moment from its row, at 95% of Meta's rate. A Redis password would have opened the queues and sessions to the
     dispatcher. A number that was never handed over has the same clock in Redis; one that was keeps its row, also with the switch off.
   - **One dispatcher per number:** the partition gives it, and the row names the holder: another one waits until a second after the last moment taken.
   - **Laravel hands over 20 seconds of a campaign at a time**, so little is in Redpanda at a cancel or a switch-off, and no lease (5 minutes) ends in the queue.
   - **A campaign doesn't fail a reply:** the reply takes its moment from the same row, and a pause of the number costs it no try, however many come (only
     `whatsapp:sweep` gives up what is queued for two hours).
7. **Off by default, reversible at any moment.** One switch for receiving (the edge) and one for sending (Laravel: the feature `go_dispatcher`, everyone or
   picked workspaces). Off means today's path, and what is already in Redpanda is still drained. `production/compose.yml` starts the new containers only with the profile `go`.
   - **The switch for receiving restarts nothing:** the edge reads two small files for each request (`infra/edge/Caddyfile`, `infra/production/go-services.sh receive`). To give it back to
     Laravel, the edge holds new deliveries for a moment, waits until the intake has nothing in hand and nothing waits in Redpanda, and only then lets them go to Laravel. If that takes more
     than 4 seconds nothing changes. Tested with messages flowing: no failed call, no message out of order.
   - **When the intake doesn't answer, Laravel does *not* take over by itself.** The edge can't know whether what the intake accepted a moment ago is stored yet; a newer message that Laravel stores
     directly would come before it, and "cancel" before "confirm" is worse than late. So the edge holds a delivery for 5 seconds (a restart takes one or two), then answers 502, and Meta sends it again
     (for up to 7 days). A person can decide otherwise (`receive laravel --lost`).
   - **Going back to a release without these services:** `deploy.sh` first gives receiving back and refuses while the dispatcher is on. That release stores whole seconds, and next to the intake it would
     order messages of one second wrongly.
8. **One Go module** (`services/go.mod`) with one binary per service and shared parts in `services/internal/platform`.
9. **Customers' messages don't wait behind statuses.** A delivery with nothing but statuses goes to a topic of its own, `trik.whatsapp.statuses`, and the writer reads
   the two topics in two independent lanes. Between a status and a message there is no order to keep: a status only moves one sent message forward. The rows are
   marked (`only_statuses`), by Laravel's own path too, so the drain takes messages in order and statuses beside them. If the drain is the limit, a Go service that applies statuses reads that topic
   in its own group, and the writer runs without that lane; nothing before it changes.
10. **Waking the drain:** the insert names its workspaces with `NOTIFY` in the same transaction. `php artisan whatsapp:wake`, a small process of the API's image, listens
   and queues the same unique `ProcessWebhookEvents` job as Laravel's own path. Go never writes a Laravel job. A lost notification costs a minute or two: `whatsapp:sweep`.

## Records

`trik.whatsapp.deliveries` and `trik.whatsapp.statuses`: key = phone number id or `waba:<id>`; value = the part's JSON exactly as Laravel's `MetaDelivery::split()` builds it; headers `id`
(UUIDv7), `received_at` (RFC 3339, UTC, microseconds), `v` = `1`. One HTTP delivery with several numbers makes several records, all acknowledged before the 200.
Redpanda has a user for each service with the rights it needs and no more (`infra/production/redpanda/setup.sh`), on an internal network without a port on the server.
The topics must have `write.caching=false` (otherwise Redpanda may answer before the disk has it) and `max.message.bytes` of 8 MiB (Redpanda's 1 MiB would refuse
Meta's larger deliveries, again and again). `services/topics.sh` sets both, and keeps records 3 days, dead ones 14: they are customers' messages. It also closes their files every 6 hours (`segment.ms`): only closed files are deleted, and
a quiet topic would otherwise keep its records for two weeks more.

`trik.whatsapp.sends`: key = number id; value: `packages/contracts/events/whatsapp.send_batch.v1.schema.json`. A record is worthless after 5 minutes (its lease),
so the topic keeps an hour.

A record that can't be handled goes to the same topic's `.dead`, with its reason in a header. It never blocks the partition.

## Proof before it is switched on

On machines that aren't production, in two steps:

1. **3,000 deliveries a second for 10 minutes:** the first step, on one server.
2. **The peak: 15,000 events a second for 10 minutes** (about 3,750 sends against a fake Graph API, 11,250 incoming), then the time until everything is
   processed. Redpanda takes the peak; the database may fall behind it, but customers' own messages must not wait behind campaign statuses.

How to run it: [`docs/runbooks/load-test.md`](../../runbooks/load-test.md).

Both: ack p99 under 50 ms, every acknowledged delivery processed exactly once and in order, also when each service, Redpanda and PostgreSQL is
killed under load. The results, and the servers it took, go into this file: production has 4 vCPUs, shared with another product.

**What one CI machine carries** (2026-12-25, GitHub's runner: 4 CPUs and 15 GB for everything, the fake Meta too; 120 seconds a run, 240 the one with kills; three workers). **Not the proof:** no
run reached 3,000 deliveries a second. In all of these, also with each service, Redpanda and PostgreSQL killed on the way, no message was lost, doubled or out of order, nobody got a campaign message twice, and the
counters and the cost meter agreed. The average includes ten slow seconds at the start; an ack's time runs from when the delivery was due.

| Asked for, a second | All events: average (best seconds) | Campaign messages reached | Ack p50 / p95 / p99 | From the 200 to the inbox, p50 / p95: messages; receipts |
|---|---|---|---|---|
| 1,500 customers' messages | 1,437 (1,501): all of it | – | 11 / 19 / 30 ms | 0.1 / 0.7 s |
| 3,000 customers' messages | 1,533 (1,953): half | – | a minute behind | 66 / 113 s |
| 380 campaign messages, 1,140 receipts, 380 messages | 1,309 (1,911) | 232 of 380 | 33 / 754 / 1,115 ms | 0.7 / 18 s; 0.5 / 19 s |
| 608, 1,824, 600 | 2,427 (2,995) | 469 of 608 | 13 / 84 / 212 ms | 0.7 / 5 s; 0.7 / 6 s |
| 608, 1,824, 600, five kills | 2,165 (3,025) | 394 of 608, kills included | 11 / 57 / 202 ms, without the 20 s after each kill | 0.3 / 6 s; 0.2 / 6 s |
| 760, 2,280, 750 | 1,536 (2,516) | 233 of 760 | 10 / 23 / 23 s | 15 / 48 s; 5 / 42 s |

GitHub's machines are not all equally fast (380 did worse than 608 here), so these are orders of magnitude. All four CPUs were busy in each, so the 50 ms and the first step need a bigger machine. What it says about where the work is:

- **About 1.5 to 2.5 CPUs for each 1,000 events a second.** 15,000 may need 25 to 40, if it grows evenly, which only the real test can show.
- **PostgreSQL takes the most** (1.3 to 1.6 CPUs), then the three workers together and the edge (0.4 to 1.0 each); the intake, Redpanda, the writer and the dispatcher need about half a CPU together.
  Redpanda is nearly empty all the time and the rows wait in PostgreSQL: the drain is the limit, as expected.
- **Customers' messages wait when the CPUs are full, and the code gives them no right of way.** While the machine keeps up, both kinds are there within a second. Behind, both wait for the same thing, a free worker: their 95th
  percentiles are nearly the same in every run, and messages wait just as long with no receipts at all (the row of 3,000). So the cause is the lack of CPU. But there is one queue for everything, a job takes one batch of a
  number's messages and one of receipts in turn, and a second worker in the same workspace may only take receipts (the number's messages have one worker at a time). Far behind, messages wait longer (p50 15 s against 5 s). If the first step's table
  shows it too, let a job take all waiting messages before receipts, or give them workers of their own, before thinking of a Go service that applies statuses.
- **Campaigns slow down when deliveries pile up:** Laravel plans them on the same workers. They finished 50 to 150 seconds late. After PostgreSQL was killed they stood still for up to a minute.
- **The edge gave way first:** with 256 MB and many open connections it stopped answering, for every site behind it.
- Receipts that came before their message's id: 110 to 2,600 of up to 440,000 receipts, never more than about 210 in the table (0.6 MB).

**What one rented server with 8 CPUs carries** (2026-12-26, Hetzner CCX33: 8 dedicated CPUs, 32 GB, the fake Meta on the same machine; v1.11.0, five workers, 300 seconds a run). Not the
proof of the peak: that takes much bigger servers. In every run no message was lost, doubled or out of order.

| Asked for, a second | All events: average (best seconds) | Campaign messages reached | Ack p99 | Customers' messages from the 200 to the inbox, p95 | CPUs of 8 |
|---|---|---|---|---|---|
| 1,500, five kills | 1,232 (1,497), kills included | 281 of 304 (without the minute after a kill) | 21 ms | 0.4 s | 5.8 |
| 2,300 | 2,218 (2,290) | 443 of 456 | 35 ms | 0.3 s | 7.1 |
| 3,000 | 2,850 (2,976) | 580 of 608 | 54 ms | 0.9 s | 7.3 |
| 3,800 | 3,603 (3,760) | 723 of 760 | 84 ms | 2.5 s | 7.4 |
| 5,000 | 4,501 (4,902) | 879 of 988 | 166 ms | 10.1 s | 7.6 |
| 6,000 | 5,023 (5,825) | 983 of 1,216 | 363 ms | 13.8 s | 7.6 |

- **All goals held at 2,300 a second; to about 3,800 it is slower but good; above, chats are late.** Overloaded, it gets slower and loses nothing.
- PostgreSQL takes 2.4 to 2.9 CPUs in every run, the edge 0.9 to 1.4 (from 3,000 asked for), the workers 1.0 to 1.4. The more waits, the bigger the batches and the cheaper an event: 2.3 CPUs for each 1,000 a second at 3,000, 1.4 at 5,000 (without
  the fake Meta). 15,000 may need 20 to 35 CPUs, if one PostgreSQL can take them.
- After PostgreSQL was killed, campaigns stood still for 40 seconds.

**The same server without the Go services** (v1.11.0, `WAY=laravel`, 180 seconds, customers' messages only, so without the cheaper receipts):

| Asked for, a second | Average | Ack p99 | To the inbox, p95 | CPUs of 8 |
|---|---|---|---|---|
| 300 | 292 | 14 ms | 0.06 s | 4.6 |
| 600 | 583 | 97 ms | 0.3 s | 7.3 |
| 1,000 | 827 | 32 s | 1.6 s | 7.6 |
| 1,500 | 856 | over 2 minutes | 1.6 s | 7.6 |
| 2,000 | 836 | over 4 minutes | 1.4 s | 7.6 |

Laravel's end is at about 850 messages a second; what comes on top waits at Meta. Nothing was lost. A worker sends about six campaign messages a second. Two workers, as in production, with 10 campaign messages and 50
customers' messages a second: the messages waited 20 seconds (p50) and a minute (p95), with 2 of 8 CPUs busy, and 2 of 1,794 people got
the campaign's message twice (the fake Meta fails some answers on purpose). This run's script woke more campaign jobs than production does, so it may overstate the wait. v1.12.0 ended both: campaigns have queues
of their own (in CI, p95 from 105 seconds to 0.8), and a send without a clear answer isn't tried again. Not measured again on this server.

**Laravel alone after the work on what a message costs** (2026-12-27; the WhatsApp module's README, "What a message costs"). GitHub's runners, 4 CPUs for everything, the fake Meta too; ten sellers, customers' messages
only, 120 seconds, four workers, no kills. Not the machine of the tables above, so compare the two halves, not these numbers with those. Each run is listed, because the runners differ; the "after" runs are of three states of the
work, the last of each row of 300, 400 and 600 is the final one.

| Asked for, a second | Before: carried | Ack p99 | To the inbox, p95 | CPU for 1,000 messages | After: carried | Ack p99 | To the inbox, p95 | CPU for 1,000 messages |
|---|---|---|---|---|---|---|---|---|
| 200 | all | 49, 57, 346 ms | 0.10 to 0.22 s | 14.6 to 16.2 s | all | 15 ms | 0.08 s | 12.7 s (a slow runner) |
| 300 | all, 284, 250 | 124 ms, 3 s, 20 s | 0.3 to 1.2 s | 12.1 to 14.3 s | all | 563, 8, 486 ms | 0.47, 0.02, 0.29 s | 8.0, 5.8, 6.4 s |
| 400 | 226, 306 | over 30 s | 1.2, 0.7 s | 16.0, 11.9 s | all | 11, 42, 30, 246, 8 ms | 0.03 to 0.14 s | 5.1 to 6.0 s |
| 500 | – | – | – | – | all | 66 ms | 0.10 s | 6.8 s |
| 600 | 259 | over 2 minutes | 0.8 s | 10.7 s | all | 97, 14, 14 ms | 0.33, 0.05, 0.05 s | 6.1, 5.1, 5.0 s |
| 800 | – | – | – | – | 764 | 1.1 s | 2.7 s | 4.6 s |

- **The end of the same machine went from about 250 to 300 messages a second to about 750.** 600 were carried with an ack p99 of 14 ms in two of three runs; before, 200 were at the edge. In every run nothing was lost, doubled or out of order. On the rented
  server with 8 CPUs it wasn't measured again. Two runs at 300 had a p99 around half a second with half of the CPUs idle: the runner's disk or neighbours, as in one of 200 before.
- **Measured again by the reviewer** (the same settings, 21 runs): 600 a second were carried in four of four runs (ack p99 14, 80, 88, 963 ms), before 232 and 295 in two; 400 in four of four (22, 30 ms, 1.7, 2.2 s), before
  261, 295 and once 383. CPU for 1,000 messages at 400 and more: 5.0 to 8.0 s, before 9.4 to 14.0; at 200: 7.8 to 9.4 s, before 11.7 to 16.8. **The slow answers are the runner's disk:** in runs that wrote down what PostgreSQL waited for, each
  sample over 80 ms but two waited for one write of the WAL (up to 2.5 s, all sessions behind it), and runs without such a write had a p99 of 8 to 22 ms. Laravel before the change has the same. On a server it depends on the disk.
- **CPU for a message, in the final state at 400 and 600 a second:** PostgreSQL 1.8 ms (before 4.0 to 6.1), the API 0.9 (3.2 to 5.2), the workers 1.5 (2.7 to 4.6). Per message, whatever the machine: about 2 plans instead of 8 to 12, planning
  0.1 ms instead of 2, WAL the same (4.6 kB, 27 records).
- **With the Go services** (300 campaign messages, 900 receipts, 300 messages asked for) PostgreSQL's CPU for an event stayed within the spread of the runners: 0.9 to 1.3 ms before (three runs), 1.0 to 1.3 after (four). Planning fell from 0.35 to 0.45 ms an event to 0.07 in
  the final state, but the batches there are large and most of the time is the writing itself.
- **The next limit is still PostgreSQL**, now by writing, not by planning, and the workers beside it. What would take it further, in this order: more messages in a batch (a drain that waits 50 to 100 ms, at the price of that delay), the API and the workers on a machine of their
  own, a second shard (ADR 0015). The words' search index is a third of a message's insert; to fill it later, in the background, is worth a decision when it is needed.

**Laravel's campaigns with many calls on their way at once** (2026-12-27, GitHub's runner: 4 CPUs for everything, the fake Meta too; two workers, as in production; 60 seconds a run). Before: v1.13.0. In every run nobody
got a message twice, the counters agreed, and no number passed 77 a second.

| Asked for, a second | Campaign messages a second, before → after | Customers' messages to the inbox, p95, before → after | Workers' CPU together, before → after |
|---|---|---|---|
| One campaign (76), 10 customers' messages | 11 → 72 | 0.97 → 0.72 s | 0.07 → 0.32 |
| One campaign, 60 customers' messages | 6 → 46 | 0.03 → 0.06 s | 0.44 → 0.51 |
| One campaign, answers in a second, one in 200 never | 2 → 70 | 1.41 → 0.57 s | 0.05 → 0.40 |
| Four sellers (304), 20 customers' messages | 10 → 58 | 1.01 → 0.89 s | 0.12 → 0.46 |
| One campaign, two workers and PostgreSQL killed (120 seconds, three runs) | 11 → 48 to 68 | 1.01 → 0.79 to 0.99 s | 0.10 → 0.26 to 0.42 |

A killed worker leaves what it had on its way as "may have arrived", never sent again: 7 to 22 customers each time (one message at a time: 1 or 2). PostgreSQL's kill cost 29 and 30 more in the first two runs, because a connection that came back without its
workspace lost the workers' answers; with that fixed, none in the third.
Four more runs with 20 customers' messages a second, 120 seconds each: 64 and 66 a second with the same three kills, 67 and 73 without any. On Meta's numbers a receipt then settles who has the message (`LateReceipts`).

For each message PostgreSQL runs 0.33 statements on the sends' table where it ran 2.3, and writes 2 rows of it where it wrote 3.9 (both measured, one campaign).

With four sellers a run sends 74 messages in its second: the number's own rate, and a worker serves one campaign at a time. Half of the two workers' time goes to receipts, which go first: 7,444 jobs of 33 ms with 7 or 8 deliveries in each. So
the next steps there are fewer and bigger receipt jobs, and one worker that sends for several numbers at once.

A number sends 80 messages a second, or 1,000 after Meta raises it: 3,750 a second needs at least 47 ordinary numbers, or 4 raised ones.

Measured while building the dispatcher (2026-12-25, a shared 4 vCPU server, PostgreSQL in memory with 1.5 CPUs, so only an order of magnitude): one dispatcher with
2 CPUs sent 4,850 messages a second for 62 numbers through a provider answering in 150 ms, with 40 begin and 65 finish calls a second; one Laravel planner handed
over 7,700 a second for a raised number (1,770 before PostgreSQL had statistics of the table).

## Consequences

- One more system to run, watch and back up around (Redpanda, single node at first: a lost disk loses what isn't stored in PostgreSQL yet, normally under a second).
- The writer or the database may be away for 3 days, the topics' retention, before anything is lost. Whoever is erased in Trik in that time stays in the topics until it is over.
- The peak very likely needs more than one server. Which ones is decided from the measurements.
