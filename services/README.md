# services — Go services on the hot paths

The Laravel app handles business logic. These small Go services handle the paths that see the most traffic,
where latency and throughput matter most:

| Service | Hot path |
|---|---|
| [`webhook-intake`](webhook-intake) | Every inbound webhook from Meta, stores and couriers |
| [`message-writer`](message-writer) | Writing every message to PostgreSQL |
| [`dispatcher`](dispatcher) | Sending campaigns within Meta's limits, each message at most once |

They communicate only through Redpanda topics; [ADR 0017](../docs/architecture/adr/0017-go-services-first-step.md) describes the records and the rules.

One Go module: a `main` package per service, everything else in `internal/` (`internal/platform` is shared). Settings come from the environment;
a service names every wrong one and doesn't start. `/healthz`, `/readyz` and `/metrics` are on `OPS_ADDR` (`:9100`), never public.

```bash
cd services && go test -race ./...
docker build --build-arg SERVICE=webhook-intake -t trik-webhook-intake services
```

## Outside the server

| Service | What |
|---|---|
| [`status-worker`](status-worker) | The public status page on `status.trikhq.cloud`: a Cloudflare Worker (TypeScript and a Vue page) that probes Trik every minute, so it keeps working when Trik's server doesn't (ADR 0014 §5) |
