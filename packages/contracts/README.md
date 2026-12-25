# packages/contracts — the source of truth for APIs and events

```
openapi/trik.v1.yaml       # Public and app-facing REST API (OpenAPI 3.1)
events/                    # Event payloads on Redpanda (JSON Schema 2020-12)
```

## Rules

- Change the contract **first**, in its own commit, then the code.
- Events are versioned in the name (`order.confirmed.v1`). A breaking change is a new version; old versions stay until no consumer uses them.
- Every event carries `event_id` (UUIDv7), `occurred_at`, `workspace_id` and `schema`. Consumers deduplicate on `event_id`.
- The API writes them through the transactional outbox (#29, `docs/runbooks/outbox.md`): `order.confirmed.v1` and
  `deposit.paid.v1` today. `apps/api/tests/Unit/Events/EventContractsTest.php` checks every produced envelope against its
  schema in CI, and fails when a schema has neither a producer nor a stated reason (`message.received.v1`: the Go intake).
- `whatsapp.send_batch.v1` is work for the Go dispatcher (ADR 0017), not an event: Laravel writes it to `trik.whatsapp.sends` directly. `fixtures/` holds
  one record and the requests it becomes; both sides are tested against it.
- Topic names: `<module>.<entity>.v<n>`, for example `orders.order.v1`.
