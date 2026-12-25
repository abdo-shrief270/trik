# The Go dispatcher (campaign sending)

Campaigns can be sent by `services/dispatcher` instead of the queue workers (ADR 0017). Off by default. Laravel still decides who gets what; it
hands about 20 seconds of each campaign at a time to the dispatcher through Redpanda.

## Before it is turned on

Steps 1 and 3 of [go-services.md](go-services.md): the services run and `./go-services.sh check` says all is good (Redpanda with its topics and users, the role `trik_dispatch`
on every shard, the API's `APP_KEY`, and `REDPANDA_PROXY_URL` for the API, without which the switch does nothing: campaigns stay with the workers). Whoever can write
to the topic can change the text of the messages that wait in it: only the API's own user may.

Then HQ › Features › "Fast campaign sender" for one workspace, or `FEATURE_GO_DISPATCHER` (`none`, `all` or workspace ids). Only numbers on Meta or
360dialog use it.

## Turning it off

The same switch, at any moment, also in the middle of a campaign. The workers carry on with what isn't handed over; the dispatcher finishes what it
has. If the dispatcher is dead, its sends come back after 5 minutes; the few that were at WhatsApp at that moment are marked failed
(`send-outcome-unknown`), because the customer may have them. Within 6 minutes the campaigns tick wakes a campaign nobody works on.

**Before the dispatcher is stopped, or the API goes back to a release without it:** turn it off, then `./go-services.sh send laravel` waits until it holds nothing.
`deploy.sh` does that itself and refuses such a release while the switch is on.

## What to look at

HQ › Health and the owner's alerts watch it (go-services.md, "When something alerts"). In detail, on port 9100 of the container:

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
