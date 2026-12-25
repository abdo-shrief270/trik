# ADR 0017: The Go services at 3,000 deliveries a second

- **Status:** Accepted
- **Date:** 2026-12-25
- **Related:** ADR 0010 (scale path: this is its "Launch" stage, with the dispatcher brought forward), ADR 0006 (event log), ADR 0015 (shards), #33, #95, #96, #97, #353

## Context

The owner expects up to **3,000 webhook deliveries a second**. ADR 0010 starts the Go services above about 500. Measured before: Laravel's
intake takes about 125 requests a second per vCPU, and a campaign's drain sends one message at a time.

## Decision

```
Meta ─► edge ─► webhook-intake ─► Redpanda (trik.whatsapp.deliveries) ─► message-writer ─► whatsapp_webhook_events ─► Laravel drains, 500 at a time
Laravel (plans a campaign's batch) ─► Redpanda (trik.whatsapp.sends) ─► dispatcher ─► Meta
```

1. **The business rules stay in Laravel, once.** Go takes over receiving, storing and sending; it doesn't decide anything about a message. The
   writer stores *deliveries* in batches (`whatsapp_webhook_events`), and `ProcessWebhookEvents` applies them as today. Writing messages and
   statuses straight from Go would copy the inbox, contacts, cost and automation rules. It is done only if the load test shows that the drain is the limit.
2. **Intake: Trik's own Meta address only** (`POST /webhooks/whatsapp/meta_cloud`), where the volume is. It checks the signature over the raw
   body and answers 200 only once Redpanda has the delivery on disk (`acks=all`). Otherwise 503: Meta sends it again. Everything else (the `GET`
   handshake, a seller's own app, 360dialog, the lab) stays with Laravel, so the intake knows one secret, no database and no `APP_KEY`.
3. **Nothing lost, nothing doubled.** Delivery is at least once. The intake gives each part an id (UUIDv7) and a time; both are the row's primary key, so
   the writer's second try inserts nothing. Redpanda offsets are committed after the database commit. Meta's own repeats are stopped where they are today
   (`whatsapp_inbound_keys`, statuses only move forward).
4. **Order:** the key is the phone number id (`waba:<id>` for account news), so one number's deliveries stay on one partition.
5. **A database role of its own, `trik_ingest`,** without table rights: it may only execute narrow `SECURITY DEFINER` functions (route, insert, begin and finish
   sends), each with the workspace passed explicitly and checked against the number. `trik_app` and row-level security are unchanged.
6. **Sending is at most once**, as `DrainsBroadcastSends` is now. Laravel claims, leases, leaves out blocked customers and personalises, then hands over the
   batch. The dispatcher counts the attempt in the database *before* the call and writes the outcome after it. A send that was begun and has no
   outcome is "in doubt" and never sent again. No access token goes through Redpanda.
7. **Off by default, reversible at any moment.** One switch for receiving (the edge) and one for sending (Laravel). Off means today's path, and what is
   already in Redpanda is still drained. `production/compose.yml` starts the new containers only with the profile `go`.
8. **One Go module** (`services/go.mod`) with one binary per service and shared parts in `services/internal/platform`.

## Records

`trik.whatsapp.deliveries`: key = phone number id or `waba:<id>`; value = the part's JSON exactly as Laravel's `splitByNumber()` builds it; headers `id`
(UUIDv7), `received_at` (RFC 3339, UTC, microseconds), `v` = `1`. One HTTP delivery with several numbers makes several records, all acknowledged before the 200.

`trik.whatsapp.sends`: key = number id; value: `packages/contracts/events/whatsapp.send_batch.v1.schema.json`.

A record that can't be handled goes to the same topic's `.dead`, with its reason in a header. It never blocks the partition.

## Proof before it is switched on

On a machine that isn't production: 3,000 deliveries a second for 10 minutes, ack p99 under 50 ms, every acknowledged delivery processed exactly once, also
when each service, Redpanda and PostgreSQL is killed under load. The results go into this file. How much of a server that takes is measured
too: production shares its 4 vCPUs with another product.

## Consequences

- One more system to run, watch and back up around (Redpanda, single node at first: a lost disk loses what isn't stored in PostgreSQL yet, normally under a second).
- If the 3,000 means *messages sent*, statuses make it about 9,000 to 12,000 events a second: the same design, more partitions, and very likely more than one server.
