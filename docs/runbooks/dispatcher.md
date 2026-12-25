# The Go dispatcher (campaign sending)

Campaigns can be sent by `services/dispatcher` instead of the queue workers (ADR 0017). Off by default. Laravel still decides who gets what; it
hands about 20 seconds of each campaign at a time to the dispatcher through Redpanda.

## Before it is turned on

1. Redpanda runs, with its HTTP proxy, and `services/topics.sh` has made `trik.whatsapp.sends` (partitions: at least the dispatchers you will run) and
   `trik.whatsapp.sends.dead`. Only the API, the workers and the Go services may reach the brokers and the proxy (an internal network, no published
   port, a password): whoever can write to the topic can change the text of the messages that wait in it.
2. `infra/postgres/dispatch-role.sql` was run on the database (every shard) as a superuser. The migration can't make the role in production.
3. The dispatcher runs and its `/readyz` answers 200. It needs the API's `APP_KEY`.
4. The API, workers and scheduler have `REDPANDA_PROXY_URL`. Without it the switch does nothing: campaigns stay with the workers.

Then HQ › Features › "Fast campaign sender" for one workspace, or `FEATURE_GO_DISPATCHER` (`none`, `all` or workspace ids). Only numbers on Meta or
360dialog use it.

## Turning it off

The same switch, at any moment, also in the middle of a campaign. The workers carry on with what isn't handed over; the dispatcher finishes what it
has. If the dispatcher is dead, its sends come back after 5 minutes; the few that were at WhatsApp at that moment are marked failed
(`send-outcome-unknown`), because the customer may have them. Within 6 minutes the campaigns tick wakes a campaign nobody works on.

**Before rolling the API back to a release without the dispatcher:** turn it off and wait 5 minutes.

## What to look at

| Metric | Means |
|---|---|
| `trik_dispatcher_lag_records` grows | too few dispatchers, the database is slow, or many numbers are paused |
| `trik_dispatcher_sends_total{outcome="unknown"}` | messages without an answer: WhatsApp or the network. They are not sent again |
| `trik_dispatcher_handed_back_total{reason="credentials"}` | the dispatcher's `APP_KEY` isn't the API's (after a key rotation: `APP_PREVIOUS_KEYS`) |
| `trik_dispatcher_handed_back_total{reason="expired"}` | it was away or behind for over 5 minutes; Laravel plans those again |
| `trik_dispatcher_throttles_total`, `_holds_total` | WhatsApp says "slower", or is failing |
| `trik_dispatcher_outcomes_waiting` stays up | outcomes can't be stored: look at the database first, and don't kill the process |
| `trik_dispatcher_records_total{result="dead"}` | a record nobody could read is on the `.dead` topic: a version mismatch |

Laravel logs `whatsapp.dispatcher.publish_failed` when Redpanda doesn't take a batch; it tries again every 15 seconds. Redpanda being down stops the
campaigns of the switched-on workspaces: turn the switch off if it takes long.

## The role

`trik_dispatch` reads and writes no table. `select has_table_privilege('trik_dispatch', 'whatsapp_numbers', 'select')` must be false.
