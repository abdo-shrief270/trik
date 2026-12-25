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
Meta ─► edge ─► webhook-intake ─► Redpanda (trik.whatsapp.deliveries) ─► message-writer ─► whatsapp_webhook_events ─► Laravel drains, 500 at a time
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
   the writer's second try inserts nothing. Redpanda offsets are committed after the database commit. Meta's own repeats are stopped where they are today
   (`whatsapp_inbound_keys`, statuses only move forward).
4. **Order:** the key is the phone number id (`waba:<id>` for account news), so one number's deliveries stay on one partition.
5. **A database role per service, without table rights:** `trik_ingest` for the writer (route, insert) and `trik_dispatch` for the dispatcher (the number's
   encrypted credentials, begin, finish, release, pause). Each may only execute its own narrow `SECURITY DEFINER` functions, with the workspace passed explicitly
   and checked against the number. They are two because the dispatcher must read credentials and nothing else may; it gets them only for active numbers that were
   handed to it. `trik_app` and row-level security are unchanged. No other definer function may be open to `PUBLIC` (five were).
6. **Sending is at most once**, as `DrainsBroadcastSends` is now. Laravel claims, leases, leaves out blocked customers and personalises, then hands over the
   batch (the begin looks at the block list once more: a batch can wait behind the number's other campaigns). The dispatcher counts the attempt in the database *before* the call and writes the outcome after it. A send that was begun and has no
   outcome is "in doubt" and never sent again. No access token goes through Redpanda, and no phone number: the database gives it with the begin.
   - **The lease is the claim's name.** A send belongs to a record only while its `lease_until` is, to the microsecond, the one the record holds; every claim,
     begin and retry writes a new one. So a record read twice, one whose publishing seemed to fail, and a PHP run that hung find nothing to begin.
   - **No answer means in doubt**, also a 5xx (503 too: a proxy says it when a request it passed on was cut) from a gateway that doesn't carry the API's own error. PHP's drain retries both, which can send a message twice.
   - **The rate and the pauses are in PostgreSQL** (`whatsapp_number_pace`), not in Redis: each sender of a number (the dispatcher, a PHP drain, one message of
     an agent) takes the number's next free moment from its row, at 95% of Meta's rate. A Redis password would have opened the queues and sessions to the
     dispatcher. A number that was never handed over keeps the limiter in Redis; one that was keeps its row, also with the switch off.
   - **One dispatcher per number:** the partition gives it, and the row names the holder: another one waits until a second after the last moment taken.
   - **Laravel hands over 20 seconds of a campaign at a time**, so little is in Redpanda at a cancel or a switch-off, and no lease (5 minutes) ends in the queue.
7. **Off by default, reversible at any moment.** One switch for receiving (the edge) and one for sending (Laravel: the feature `go_dispatcher`, everyone or
   picked workspaces). Off means today's path, and what is already in Redpanda is still drained. `production/compose.yml` starts the new containers only with the profile `go`.
8. **One Go module** (`services/go.mod`) with one binary per service and shared parts in `services/internal/platform`.

## Records

`trik.whatsapp.deliveries`: key = phone number id or `waba:<id>`; value = the part's JSON exactly as Laravel's `splitByNumber()` builds it; headers `id`
(UUIDv7), `received_at` (RFC 3339, UTC, microseconds), `v` = `1`. One HTTP delivery with several numbers makes several records, all acknowledged before the 200.

`trik.whatsapp.sends`: key = number id; value: `packages/contracts/events/whatsapp.send_batch.v1.schema.json`. A record is worthless after 5 minutes (its lease),
so the topic keeps an hour.

A record that can't be handled goes to the same topic's `.dead`, with its reason in a header. It never blocks the partition.

## Proof before it is switched on

On machines that aren't production, in two steps:

1. **3,000 deliveries a second for 10 minutes:** the first step, on one server.
2. **The peak: 15,000 events a second for 10 minutes** (about 3,750 sends against a fake Graph API, 11,250 incoming), then the time until everything is
   processed. Redpanda takes the peak; the database may fall behind it, but customers' own messages must not wait behind campaign statuses.

Both: ack p99 under 50 ms, every acknowledged delivery processed exactly once and in order, also when each service, Redpanda and PostgreSQL is
killed under load. The results, and the servers it took, go into this file: production has 4 vCPUs, shared with another product.

A number sends 80 messages a second, or 1,000 after Meta raises it: 3,750 a second needs at least 47 ordinary numbers, or 4 raised ones.

Measured while building the dispatcher (2026-12-25, a shared 4 vCPU server, PostgreSQL in memory with 1.5 CPUs, so only an order of magnitude): one dispatcher with
2 CPUs sent 4,850 messages a second for 62 numbers through a provider answering in 150 ms, with 40 begin and 65 finish calls a second; one Laravel planner handed
over 7,700 a second for a raised number (1,770 before PostgreSQL had statistics of the table).

## Consequences

- One more system to run, watch and back up around (Redpanda, single node at first: a lost disk loses what isn't stored in PostgreSQL yet, normally under a second).
- The peak very likely needs more than one server. Which ones is decided from the measurements.
