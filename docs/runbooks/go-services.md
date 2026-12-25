# The Go services: turning them on, off, and what to do when something breaks

Trik can receive WhatsApp messages and send campaigns through four small programs beside Laravel ([ADR 0017](../architecture/adr/0017-go-services-first-step.md)).
They are for high traffic. **They are off, and Trik works without them.** This page is the whole recipe. No step needs more than copy and paste, and each has a
check and a way back.

| Name | What it does |
|---|---|
| `redpanda` | Keeps what arrived on disk until it is stored in PostgreSQL |
| `webhook-intake` | Takes Meta's calls and answers at once |
| `message-writer` | Puts them into PostgreSQL. Laravel does the rest, as always |
| `dispatcher` | Sends the campaigns of the workspaces you choose |
| `wake` | Tells Laravel that something new is stored |

There are two switches, and they don't depend on each other: **receiving** (step 2, for everybody at once) and **sending** (step 3, for the workspaces you choose).

"On the server" below means: `ssh` as `deploy`, then `cd /srv/trik/infra/production`.

## Before you start

- v1.11.0 or later is live (HQ › Operations says which).
- The load test was run on rented servers and its table is in the ADR ([load-test.md](load-test.md)).
- `free -h` on the server shows **4 GB or more** under "available": the five may use up to 2.9 GB together.
- `df -h /` shows **60 GB or more** free. Redpanda stops taking messages when less than 20 GB is free, so that it can never fill the disk
  the database and the other product are on.
- A quiet hour.

## 1. Prepare (nothing changes for anybody)

1. **Seven passwords in the vault.** Make each one with `openssl rand -hex 20` and paste them into the names that start with `go_` (they are listed in
   `infra/ansible/vault.example.yml`): `ansible-vault edit vault.yml`.
2. **`go_services: true`** in your `vars.yml`.
3. **Run Ansible** with `--tags app`. It writes files and starts nothing. If something is missing it says what, and changes nothing.
4. **On the server:**

   ```bash
   ./go-services.sh roles     # two database users that can read no table
   ./go-services.sh start     # downloads and starts the five, waits until they are ready
   ```

   The first `start` also replaces the API, the workers, the scheduler and the edge once (they get Redpanda's address, the edge gets another one): Trik **and the other product on
   the server** pause for up to 15 seconds, as in a release under traffic. Nothing after this step does that.

**Check:** the last line says `All good.` You can ask again at any time with `./go-services.sh check`; it only looks. Trik HQ › Health lists `redpanda:messages`,
`redpanda:statuses` and `redpanda:campaigns` under the queues after a minute.

**Way back:** `./go-services.sh stop`, then `go_services: false` and Ansible again, then `docker compose up -d`. In this order: Ansible refuses to turn off what still runs.
If it stays off, delete Redpanda's disk too: customers' messages of up to 3 days are on it, and while Redpanda is stopped nothing deletes them:

```bash
docker compose --profile go rm -f redpanda redpanda-setup webhook-intake message-writer dispatcher wake
docker volume rm trik_redpanda_data         # only this one. The database is trik_pg_data: never touch that
```

Leave it like this for a day. It does nothing yet, and you see that the server carries it (`docker stats --no-stream`).

## 2. Receiving

```bash
./go-services.sh receive go
```

It checks everything first and switches only when all of it is good. The switch takes a second: calls that arrive in it wait and are not lost, nothing restarts, and
the other product on the server doesn't notice.

**Check:**
1. Write "test 1", "test 2", "test 3" from your phone to a number connected to Trik: they are in the inbox within seconds, in this order.
2. `./go-services.sh check`: `Meta's deliveries go to webhook-intake`, and the waiting numbers are 0 or go down.
3. Trik HQ › Health, for ten minutes: no red or yellow line that starts with "Go", Redpanda or Meta.

**Way back**, at any moment, also in the middle of the day:

```bash
./go-services.sh receive laravel
```

It holds new calls for a second, waits until everything already taken is in PostgreSQL, and only then gives them to Laravel, so that no customer's messages change places.
If that doesn't work within 4 seconds it says so and changes nothing.

## 3. Sending campaigns

Do it a few days after step 2, or without step 2: it doesn't need it. Details: [dispatcher.md](dispatcher.md).

1. In **Trik HQ › Features** open **Fast campaign sender** (`go_dispatcher`) and turn it on for **one** workspace, your own or a pilot seller you talk to.
2. Let it send a small campaign (20 people).

**Check:** the campaign's page counts sent, delivered and read as usual; nobody got the message twice; HQ › Health shows `redpanda:campaigns` back at 0.
Then a bigger campaign, then more workspaces.

**Way back:** turn the feature off in HQ. The workers carry on by themselves, also in the middle of a campaign. To be sure that the dispatcher holds nothing any more:
`./go-services.sh send laravel`.

## When something alerts

The alerts are in Trik HQ › Health and in the owner's email. Start with `./go-services.sh check` on the server: it names what is wrong.

| Alert | It means | Do |
|---|---|---|
| A Go service or Redpanda doesn't answer | It stopped or restarts again and again | `docker compose logs --tail 50 <name>`. `./go-services.sh start` starts what is missing. `settings:` in the log: a value is wrong, run Ansible. `unhealthy` in `docker compose ps`: what it needs, Redpanda or PostgreSQL, doesn't answer |
| Customers' messages (or statuses) wait in Redpanda | `message-writer` doesn't keep up or can't store | PostgreSQL first (HQ › Health). Many messages at once: the number goes down by itself. It grows: `docker compose restart message-writer` |
| Campaign messages wait in Redpanda | The dispatcher is behind, or numbers are paused by WhatsApp | [dispatcher.md](dispatcher.md). Turn the feature off if campaigns must go out now |
| Records were put aside | A few messages can't be read or stored: a version mismatch, or something new from Meta | They are kept 14 days and nothing else waits for them. Tell the developers the day it happened; don't delete anything |
| Meta's webhook deliveries are refused | Redpanda doesn't take them: down, or no room | The next two sections. Meta sends them again for up to 7 days, so nothing is lost yet |
| A Go service can't finish its work | PostgreSQL or Redpanda refuses it, again and again | `docker compose logs --tail 50 message-writer dispatcher`. `42501` or `28P01` in it (a right or the password is wrong): `./go-services.sh roles` |
| The disk is almost too full for Redpanda | Under 30 GB free | "The disk is full" below, today |

If customers' messages don't arrive and you don't see why within ten minutes: `./go-services.sh receive laravel`. That is always a good decision. If it refuses,
`./go-services.sh receive laravel --lost` works in every case; its price is that the messages still in Redpanda (it says how many) are stored later, behind newer ones.

## The disk is full

Redpanda refuses new messages and Meta sends them again later. PostgreSQL still works, because Redpanda stops 20 GB before the end.

1. `./go-services.sh receive laravel`: messages arrive again at once.
2. `df -h /`, then `docker system df`. Old release images are the usual reason: `docker image prune -a --filter "until=336h"` removes those that are older than two
   weeks and that no container uses now, the other product's too. It never touches data, and going back to an older release downloads its image again.
3. Is Redpanda itself big (`docker system df -v | grep redpanda_data`)? `./go-services.sh make-room` deletes what is stored in PostgreSQL already. Look again in 20 minutes.
4. With 30 GB free or more: `./go-services.sh start`, then `./go-services.sh receive go`.

## Redpanda's data is lost or broken

It doesn't start, or its disk is gone. What is lost: the deliveries it had accepted and `message-writer` hadn't stored yet, normally less than a second of messages.
Campaigns lose nothing: what the dispatcher held comes back to the workers after 5 minutes.

```bash
./go-services.sh receive laravel --lost     # messages arrive again
docker compose --profile go stop redpanda webhook-intake message-writer dispatcher
docker compose --profile go rm -f redpanda redpanda-setup
docker volume rm trik_redpanda_data         # only this one. The database is trik_pg_data: never touch that
./go-services.sh start                      # an empty Redpanda, with its users and topics
./go-services.sh receive go
```

**Check:** `All good.`, and a test message from your phone. Tell the developers from when to when it was away: the customers who wrote in the second before it broke have no
answer.

## Releases, and going back to an older one

A release brings the five along; there is nothing to do. If one that worked before doesn't work after it, the whole release goes back by itself.

A new version of Redpanda itself comes with a release's notes (its number is in `compose.yml`): one major version at a time, and it can't go back to an older one.

**Going back to v1.10.0 or older,** which knows nothing of all this, is safe through the usual button (Actions › Deploy), because `deploy.sh` does the following first
and changes nothing if it can't:

- it **refuses while a workspace has the fast campaign sender.** Turn it off in HQ, then run the deploy again. It waits until the dispatcher has finished;
- it gives **receiving back to Laravel** and waits until everything is stored. The old release notes times in whole seconds; next to the intake it would mix up messages that
  came within one second;
- it stops the five.

After the next release that has them they start again. Receiving stays with Laravel until you do step 2 again.
When Redpanda or `message-writer` can't be repaired: on the server, `GO_LOST=1 ./deploy.sh v1.10.0` doesn't wait for them.

## What is kept in Redpanda, and privacy

| Topic | What | How long |
|---|---|---|
| `trik.whatsapp.deliveries` | Customers' messages as Meta sent them | 3 days, at most 6 hours more |
| `trik.whatsapp.statuses` | Sent, delivered, read: phone numbers, no text | the same |
| `trik.whatsapp.sends` | Campaign batches: the text and the ids of the sends, no phone number, no access token | an hour or two |
| the three with `.dead` | What nobody could read or store | 14 days, at most a day more |

- **Backups:** none, on purpose. Everything in it is in PostgreSQL within a second, and that is backed up. A restored database doesn't need Redpanda: start with an empty one
  (above), or it could store the last 3 days again. After a restore run `./go-services.sh roles` too.
- **A customer who is erased** is gone from PostgreSQL at once, and from Redpanda when the days above are over. Nothing reads those records again. It counts as the
  backups do: say so when somebody asks.
- **Who can read it:** only the containers of Trik on an internal network without a port on the server, each with its own user. `webhook-intake` can write and not read; the API can
  only add campaign batches. Files on the disk are not encrypted by Redpanda.

## Changing a password

Change it in the vault, run Ansible (`--tags app`), then on the server `./go-services.sh roles` (for the two `go_db_` ones) and `./go-services.sh start`.
Only `go_redpanda_admin_password` is different: Redpanda learns it once, when its volume is new. To change it, make Redpanda anew: "Redpanda's data is lost", with
`receive laravel` instead of `--lost`. `APP_KEY`: the dispatcher has it too, so run `./go-services.sh start` after a rotation. `meta_app_secret`: the same for the intake.

## More than one database (shards)

`go_databases` in `vars.yml` needs an entry for each shard, in the order of their ids; then Ansible, `./go-services.sh roles`, `./go-services.sh start`.

## The limits

Defaults for the shared server, all settable in `vars.yml`: `go_redpanda_memory` (1536m), `go_redpanda_ram` (1G, what Redpanda uses of it), `go_redpanda_min_free_gb` (20), `edge_memory` (512m
with the Go services, 256m without).

**The edge is what gives way first,** and every site on this server is behind it: in the load test it stopped answering at 256 MB with many connections open. Above about 500 deliveries a second give it
2 GB or more, or better, move Trik or the other product to a server of its own. What a server carries is in the ADR.
