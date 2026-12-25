# The outbox and its relay (#29)

Contract events (`packages/contracts/events`: `order.confirmed.v1`, `deposit.paid.v1`) are written to `events_outbox` in
the same transaction as the change, on the workspace's shard, for workspaces with the `outbox` feature. A relay
publishes them. Design: [`docs/architecture/notes/2026-12-outbox.md`](../architecture/notes/2026-12-outbox.md) and
ADR 0006.

**Today:** Redpanda isn't deployed, so the transport is `log` (`OUTBOX_TRANSPORT`): the relay writes one `outbox.relayed`
log line per batch (schemas and event ids, never the data) and stamps the rows as published. In-process listeners are
unchanged: the same event object is still published in the app after commit.

## Settings

| Setting | Default | Meaning |
|---|---|---|
| `FEATURE_OUTBOX` | `none` | Workspaces whose events are written (`all`, `none`, ids; HQ overrides win; System Lab workspaces always) |
| `OUTBOX_TRANSPORT` | `log` | `log`, `null` (send nothing, stamp as published) or `redpanda` |
| `REDPANDA_PROXY_URL` | empty | The Redpanda HTTP Proxy (pandaproxy), e.g. `http://redpanda:8082`; with `REDPANDA_USERNAME`/`_PASSWORD` if it needs them |
| `REDPANDA_TOPIC_PREFIX` | `trik.` | Topics are `<prefix><schema without version>`: `trik.order.confirmed` |
| `OUTBOX_BATCH` | 500 | Rows per pass and shard |
| `OUTBOX_RETENTION_DAYS` | 7 | Published rows and consumers' marks kept this long |

## Commands (scheduler container; they use the owner connection)

```bash
docker compose exec scheduler php artisan trik:outbox:status          # pending, oldest age, max attempts per shard
docker compose exec scheduler php artisan trik:outbox:relay --seconds=0   # one pass now (the scheduler runs it every minute)
docker compose exec scheduler php artisan trik:outbox:prune            # daily at 03:40 anyway
```

## Health

- `trik:outbox:relay` logs `outbox.relay` (published, failed, pending, oldest_seconds, transport) whenever something
  happened or waits; `outbox.relay_failed` (workspace, count, error) when the transport refused a batch.
- **Pending growing, oldest over a few minutes:** the relay isn't running (the scheduler: `scheduler.overdue` alert) or
  the transport fails (`max_attempts` rising, `last_error` on the rows). A failed workspace is retried every minute from
  the same row (order kept); other workspaces go on. One workspace with a huge backlog can fill a batch: raise
  `OUTBOX_BATCH` or run passes by hand.
- **Draining on purpose** (e.g. a backlog nobody consumes): `OUTBOX_TRANSPORT=null` for one run, never by deleting rows.

## Delivery guarantees

At least once: a crash between the transport accepting a batch and the stamp sends it again, so consumers deduplicate
on `event_id` (`OutboxConsumer`, `ConsumedEvents`). Per aggregate (an order) in order: one order's events are written
under its row lock, relayed oldest first, and keyed by the order id in Redpanda (one partition).

## Turning Redpanda on (later, owner step)

1. Redpanda runs with the Go services ([`go-services.md`](go-services.md)); its user `api` may write only `trik.whatsapp.sends`, so the outbox's topics need a rule in
   `infra/production/redpanda/setup.sh` first. Create the
   topics (`trik.order.confirmed`, `trik.deposit.paid`) with the partitions you need; set the proxy's producer to
   `acks=all` and idempotence on.
2. Set `outbox_transport: redpanda` and `redpanda_proxy_url` (vars) and run Ansible `--tags app`.
3. `trik:outbox:status` pending falls to zero; consume one topic to check.
