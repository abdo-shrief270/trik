# The load test: what to rent, what to type, how to delete it

It answers one question before the Go services are used for real ([ADR 0017](../architecture/adr/0017-go-services-first-step.md), "Proof before it is switched on"): how many messages a second can
Trik carry, and is anything lost, doubled or mixed up when something breaks on the way? It runs on rented servers for an afternoon, with made-up sellers and customers. Nothing
reaches WhatsApp, and no real data is used. **Never run it on the server Trik runs on** (it refuses).

## What to rent

Two servers in the same data centre, rented by the hour, with **Ubuntu 24.04** and your SSH key. Ask for a private network between them if the provider has one.

| | What it is | For 3,000 a second (first) | For 15,000 a second (peak) |
|---|---|---|---|
| **A** | Trik | 8 dedicated CPUs, 32 GB memory, 200 GB fast local disk (NVMe) | 32 dedicated CPUs, 64 GB or more, 500 GB NVMe |
| **B** | plays WhatsApp | 4 CPUs, 8 GB | 16 dedicated CPUs, 32 GB, a network of 1 Gbit/s or more |

"Dedicated" matters: on shared CPUs the numbers change with the neighbours. These sizes are a first guess from what was measured in parts; the table at the end says which part was
full. The first and the peak can run on the bigger pair one after the other.

**How long:** half an hour to set up, 10 minutes a run and up to 30 until everything is processed. Plan **3 hours**, 4 with the peak. Then delete both.

## What to type

**On B** (`ssh root@<address of B>`), and leave the window open:

```bash
apt-get update && apt-get install -y git
git clone --depth 1 https://github.com/abdo-shrief270/trik && cd trik
tests/load/peak/meta.sh
```

After a few minutes it prints a line that starts with `tests/load/peak/trik.sh`. Copy it.

**On A**, in a second window:

```bash
apt-get update && apt-get install -y git tmux
git clone --depth 1 https://github.com/abdo-shrief270/trik && cd trik
tmux                                                      # the test goes on if your connection breaks (tmux attach brings it back)
tests/load/peak/trik.sh <address of B> <token> first      # the line that B printed
```

It installs Docker, builds Trik (10 minutes, the first time only), makes the sellers, runs for 10 minutes and shows every 5 seconds where it is. On the way it kills each
service, Redpanda and PostgreSQL once, as a crash would. At the end it prints the table.

Then the peak: the same line with `peak` instead of `first`.

If A can't reach B: the provider's firewall must let A reach port 8443 of B, and B reach port 443 of A. Nothing else needs to be open.

## Reading the table

- **Proof** is what matters. Every line must say **ok**. A line with FAILED: keep both servers, and send the folder `~/trik-load/results` to the developers before you delete anything.
- **"Everything was processed in time" FAILED** is not a loss: the machine is too small for this rate. The other lines still count.
- **ack p99** (the first table) should be under 50 ms: that is how fast WhatsApp gets its answer. The seconds after a kill don't count.
- **From the 200 to the inbox**: `messages` should stay at a few seconds, whatever `receipts` do. Receipts may fall behind at the peak.
- **Everything was processed N s after…**: how long Trik needs to catch up.
- **Service**: the one near its limit is the one to give more, or to split onto a server of its own. `worker` is Laravel applying what arrived: more CPUs, then `WORKERS=24 tests/load/peak/trik.sh …`.

- **crashed** counts the restarts: 1 for each of the five that were killed, 0 for the others.

Put both tables into the ADR (a pull request, or send them to the developers). Production is not turned on above what was measured.

**Other numbers:** `SENDS` and `CUSTOMERS` are messages a second, `SECONDS_LONG` how long, `KILLS=no` kills nothing:

```bash
SENDS=1500 CUSTOMERS=1500 SECONDS_LONG=300 tests/load/peak/trik.sh <address of B> <token> first
```

## Deleting it

1. Copy the tables you want to keep: `cat ~/trik-load/results/*/result.md`.
2. In the provider's panel **delete** both servers (not "stop": a stopped server is usually still paid for), and their disks, snapshots and private network if they are listed on their own.
3. Look at the bill's page the next day: nothing of the two should be counted any more.

Only one server left, or you want to start again on it: `tests/load/peak/trik.sh down` removes everything it made.

## In CI

The workflow **Load** runs the same scripts, small, for each change of the services, the drain and the production files: about 600 deliveries a second for 70 seconds with the same five kills, on one shared
runner that also plays WhatsApp. It takes about 6 minutes; what bigger runs reached there is in the ADR. A longer one: **Actions › Load › Run workflow**. The table is on the run's page.

## How it works

`services/loadtest` plays Meta: customers who write their next message only when the last one got its 200 (so the right order is known), the Graph API (75 to 225 ms, one in a hundred much slower; some
refusals, throttles, 502s and calls without an answer), and three receipts for each message it took, for one in twenty before the call itself is answered. A delivery without a 200 is sent again, sooner than Meta would. `trik.sh` runs production's `compose.yml`, the settings
Ansible writes, `go-services.sh` and Laravel's own code. `watch.py` looks every 5 seconds and kills; `check.py` compares what Meta remembers with the database, row by row, with the campaigns' counters and the cost meter.

What it leaves out: Cloudflare, media, the browsers of the sellers' teams, automations, and a second server for the database.
