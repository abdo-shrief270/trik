# services — Go services on the hot paths

The Laravel app handles business logic. These small Go services handle the paths that see the most traffic,
where latency and throughput matter most:

| Service | Hot path |
|---|---|
| [`webhook-intake`](webhook-intake) | Every inbound webhook from Meta, stores and couriers |
| [`message-writer`](message-writer) | Writing every message to PostgreSQL |
| [`dispatcher`](dispatcher) | Sending every outbound message within Meta's limits |

They communicate only through Redpanda topics defined in [`packages/contracts/events`](../packages/contracts/events).

## Outside the server

| Service | What |
|---|---|
| [`status-worker`](status-worker) | The public status page on `status.trikhq.cloud`: a Cloudflare Worker (TypeScript and a Vue page) that probes Trik every minute, so it keeps working when Trik's server doesn't (ADR 0014 §5) |
