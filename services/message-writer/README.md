# services/message-writer

Stores deliveries from Redpanda in `whatsapp_webhook_events`, many workspaces in one insert, and wakes Laravel's drain, which applies them.
Design: [ADR 0017](../../docs/architecture/adr/0017-go-services-first-step.md).

- **Two lanes**, `messages` and `statuses`: a topic, a reader and a loop each. A campaign's statuses never stand in front of what customers write.
- **Whose number:** the routing functions Laravel uses, one query per batch and shard. A route is remembered for `WRITER_ROUTE_CACHE`; an unknown number never is, so
  one connected a moment ago works at once. The insert checks the number again (`whatsapp_ingest_store`), so one that was disconnected or moved stops at once.
- **Order and count:** a partition's records are stored in their order, and offsets are committed only after the database's commit. A second try finds the same
  `(id, created_at)` and stores nothing.
- **What can't be stored** (not JSON to PostgreSQL, an unknown version) goes to `<topic>.dead` with a `reason` header; the rest of the batch goes on.
- **PostgreSQL or Redpanda away:** it tries again, up to every 5 seconds, for as long as it takes. Nothing is skipped.
- **The wake-up:** the insert names the workspaces with `pg_notify('whatsapp_webhooks', …)`; `php artisan whatsapp:wake` listens and queues `ProcessWebhookEvents`.

| Setting | Default | |
|---|---|---|
| `REDPANDA_BROKERS` | required | `host:port`, separated by commas |
| `DATABASE_URLS` | required | `postgres://trik_ingest:…@host:5432/trik`, one per shard in the order of their ids, separated by spaces |
| `WRITER_LANES` | `messages,statuses` | leave one out when another instance, or later a Go status applier, reads it |
| `WRITER_BATCH` | `1000` | records in one insert, at most |
| `WRITER_WAIT` | `25ms` | how long Redpanda collects before it answers with fewer than 64 KB |
| `WRITER_ROUTE_CACHE` | `5s` | |
| `OPS_ADDR` | `:9100` | `/healthz`, `/readyz` (also: may the role call its function?) and `/metrics`, never public |

More instances share the partitions by themselves. One that stops hands over at once; one that is killed is missed after 6 seconds (up to 15 if it
dies while the partitions are being shared out).
SIGTERM: the batch in hand is finished, for up to 10 s (a grace period of 15 s).

Metrics: `trik_writer_deliveries_total{lane,outcome}` (stored, repeated, unknown, refused, dead), `trik_writer_wait_seconds` (accept to row),
`trik_writer_store_seconds`, `trik_writer_batch_records`, `trik_writer_lag_records{lane,partition}`, `trik_writer_retries_total{lane,what}`.
Alert on `dead`, on lag that grows, and on retries that go on.
