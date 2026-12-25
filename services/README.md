# services — Go services on the hot paths

The Laravel app handles business logic. These small Go services handle the paths that see the most traffic,
where latency and throughput matter most:

| Service | Hot path |
|---|---|
| [`webhook-intake`](webhook-intake) | Meta's deliveries at Trik's own address |
| [`message-writer`](message-writer) | Storing those deliveries in PostgreSQL |
| [`dispatcher`](dispatcher) | Sending campaigns within Meta's limits, each message at most once |

[`loadtest`](loadtest) is not a service: it plays Meta in the load test ([`docs/runbooks/load-test.md`](../docs/runbooks/load-test.md)).

They communicate only through Redpanda topics ([`topics.sh`](topics.sh) makes them); [ADR 0017](../docs/architecture/adr/0017-go-services-first-step.md) describes the records and the rules.

One Go module: a `main` package per service, everything else in `internal/` (`internal/platform` is shared). Settings come from the environment;
a service names every wrong one and doesn't start. `/healthz`, `/readyz` and `/metrics` are on `OPS_ADDR` (`:9100`), never public; `/service healthcheck` asks
`/readyz`, for the container's health check. `REDPANDA_USERNAME` and `REDPANDA_PASSWORD` (SCRAM-SHA-512) where Redpanda has users, as in production.

In production: [`docs/runbooks/go-services.md`](../docs/runbooks/go-services.md).

```bash
cd services && go test -race ./...
services/test/receiving.sh          # the receiving path with a real Redpanda, PostgreSQL and Laravel: see the script's first lines
docker build --build-arg SERVICE=webhook-intake -t trik-webhook-intake services
```

## Outside the server

| Service | What |
|---|---|
| [`status-worker`](status-worker) | The public status page on `status.trikhq.cloud`: a Cloudflare Worker (TypeScript and a Vue page) that probes Trik every minute, so it keeps working when Trik's server doesn't (ADR 0014 §5) |
