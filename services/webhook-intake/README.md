# services/webhook-intake

Takes Meta's deliveries at Trik's own address, `POST /webhooks/whatsapp/meta_cloud`, and answers 200 once every part of one is on disk in Redpanda.
No database, no `APP_KEY`; the only secret is `META_APP_SECRET`. Design: [ADR 0017](../../docs/architecture/adr/0017-go-services-first-step.md).

1. A body over 5 MiB: 413. An address with 60 bad signatures in a minute: 429 until the minute is over. The address is `X-Forwarded-For` as the edge
   sets it, and only when the call comes from `TRUSTED_PROXIES`.
2. HMAC-SHA256 over the raw body, compared in constant time: 401 when it isn't right.
3. The body is cut into one record per number, byte for byte what Laravel would have stored (`internal/deliveries`). A delivery with nothing but statuses goes to
   `trik.whatsapp.statuses`, everything else to `trik.whatsapp.deliveries`.
4. Each record gets its time and id while it is put into the producer's queue, one at a time, so a number's records keep the order they came in.
5. 200, or 503 when Redpanda hasn't answered after `INTAKE_WAIT`, or when the requests in hand need more than `INTAKE_MEMORY_MB`. Meta sends it again.

Laravel gives the same answers: both are held to `packages/contracts/fixtures/meta-webhook.json`. The count of bad signatures is this process's own, not shared
with Laravel's in Redis.

| Setting | Default | |
|---|---|---|
| `REDPANDA_BROKERS` | required | `host:port`, separated by commas |
| `META_APP_SECRET` | required | the same as the API's |
| `TRUSTED_PROXIES` | `127.0.0.1,::1` | the same as the API's; `*` is refused |
| `HTTP_ADDR`, `OPS_ADDR` | `:8080`, `:9100` | `OPS_ADDR` has `/healthz`, `/readyz` and `/metrics`, never public |
| `INTAKE_MEMORY_MB` | `64` | for requests in hand; the producer's queue may take as much again |
| `INTAKE_WAIT` | `5s` | for Redpanda |
| `INTAKE_LINGER` | `5ms` | how long a record waits for others to share a write to disk |

SIGTERM: no new requests, the ones in hand get their answer (up to `INTAKE_WAIT` + 10 s: give the container a grace period of 20 s).

Metrics: `trik_intake_answers_total{answer}`, `trik_intake_answer_seconds`, `trik_intake_records_total{kind}`, `trik_intake_not_stored_total{reason}`,
`trik_intake_body_bytes`, `trik_intake_parts`, `trik_intake_memory_bytes`.
