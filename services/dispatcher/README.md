# services/dispatcher

Sends the campaign batches Laravel has planned, within each number's rate, at most once, and writes each outcome back. Design:
[ADR 0017](../../docs/architecture/adr/0017-go-services-first-step.md). Turning it on and off, and what to look at:
[the runbook](../../docs/runbooks/dispatcher.md).

## What it does with a record

`trik.whatsapp.sends` ([contract](../../packages/contracts/events/whatsapp.send_batch.v1.schema.json)) holds the ids of leased sends and the
template, no phone number and no credential.

1. The record goes to its number's **lane**. Lanes don't wait for each other: a slow or paused number holds up nobody on its partition.
2. The number's credentials are read (`whatsapp_dispatch_number`) and opened in memory with `APP_KEY` or a previous key.
3. A fifth of a second's worth is **begun** (`whatsapp_dispatch_begin`): the database checks the workspace, the number, the pauses and the lease,
   counts the attempts and gives the number's next free moments. One call serves many numbers.
4. Each message is sent at its moment: pooled HTTP/2, 20 seconds at most.
5. The **outcomes** are stored with the campaign's counters (`whatsapp_dispatch_finish`), many campaigns in one call, about 30 ms after the answer.
6. The offset is committed once everything of the record, and of those before it, is settled.

| What happens | Then |
|---|---|
| the record comes again (crash, rebalance), or its lease was handed back | nothing is begun: a send belongs to a record only while its `lease_until` is exactly the one in the record, and a begin changes it |
| cancelled, customer blocked, suspended, disconnected, paused, lease over | what isn't begun is handed back or left; at most a fifth of a second of messages was begun |
| 429 or Meta's throttle codes | the whole number pauses for `Retry-After` (else 2 to 60 s), PHP's single messages too |
| the provider says no with an error worth a retry, or can't be reached | again after 2, 4, 8, 16 s, five attempts in all; eight failures in a row hold the number's campaigns (2 to 60 s), then a few probes |
| **no answer, or a gateway's 5xx (503 too) without the API's own error** | the customer may have it: `send-outcome-unknown`, never sent again. On Meta its receipts name the send (`biz_opaque_callback_data`), and Laravel puts it right |
| killed between begin and outcome | the same, once the lease of the begun send (2 minutes) is over: Laravel gives it up |
| the database is away | nothing is begun; outcomes are kept and tried until they are stored |
| a record nobody can read | `trik.whatsapp.sends.dead`, with the reason in a header |

## Settings

| Setting | Default | |
|---|---|---|
| `REDPANDA_BROKERS` | (needed) | `host:port,host:port` |
| `DATABASE_URL` | (needed) | as `trik_dispatch` (`infra/postgres/dispatch-role.sql`); this is shard 1 |
| `DATABASE_URL_SHARD_<id>` | | one per further shard (ADR 0015) |
| `DATABASE_CONNS` | `10` | per database |
| `APP_KEY`, `APP_PREVIOUS_KEYS` | (needed), empty | the API's |
| `META_GRAPH_URL`, `META_GRAPH_VERSION`, `D360_BASE_URL` | as the API's | https only |
| `SENDS_TOPIC`, `SENDS_GROUP` | `trik.whatsapp.sends`, `trik-dispatcher` | |
| `MAX_CALLS` | `2000` | calls at once, over all numbers |
| `MAX_BUFFER_MB` | `64` | records in memory before it stops reading |
| `CALL_TIMEOUT` | `20s` | at most 20 s |
| `OPS_ADDR` | `:9100` | `/healthz`, `/readyz`, `/metrics` (`trik_dispatcher_*`) |

`services/topics.sh` makes the topics. It needs 30 seconds to stop: the calls in hand end and their outcomes are stored. Run as many as you like, up to the topic's partitions. A
number is on one partition, so one dispatcher has it; when it moves, the next one starts a second after the last moment the first one took.

## Tests

`go test ./...` runs what needs nothing. The rest needs PostgreSQL with Laravel's migrations, Redpanda with its HTTP proxy, and Laravel's side
(`testdata/laravel.php`), named by `TEST_DATABASE_URL`, `TEST_REDPANDA_BROKERS` and `TEST_LARAVEL_URL`; the job `dispatcher` in
`.github/workflows/services.yml` shows how. `go test -run X -bench Engine -benchtime 1x ./internal/dispatch` measures one process with a real
database and a provider that answers after 150 ms.
