# The load test: what to rent, what to type, how to delete it

It answers one question before the Go services are used for real ([ADR 0017](../architecture/adr/0017-go-services-first-step.md), "Proof before it is switched on"): how many messages a second can
Trik carry, and is anything lost, doubled or mixed up when something breaks on the way? It runs on rented servers for an afternoon, with made-up sellers and customers. Nothing
reaches WhatsApp, and no real data is used. **Never run it on the server Trik runs on** (it refuses).

## What to rent

Two servers in the same data centre, rented by the hour, with **Ubuntu 24.04** and your SSH key. Nothing else may run on them: the test refuses beside other containers.

| | What it is | For the first run | For the peak |
|---|---|---|---|
| **A** | Trik | 16 dedicated CPUs, 64 GB memory, 200 GB NVMe disk | 48 dedicated CPUs, 128 GB or more, 500 GB NVMe disk |
| **B** | plays WhatsApp | 4 CPUs, 8 GB | 8 dedicated CPUs, 16 GB, a network of 1 Gbit/s or more |

What the two runs are, so that nobody trusts the wrong one:

| | Campaign messages a second | Receipts | Customers' messages | Together |
|---|---|---|---|---|
| `first` | 750 | 2,250 | 750 | 3,000 deliveries that come in, and the 750 that go out |
| `peak` | **3,560** | 10,680 | 760 | **15,000** in and out |

**3,000 campaign messages a second are only proved by the peak.** The first run is a cheap way to find out that something is wrong before you rent the big one.

These sizes are an estimate, not a promise: on GitHub's small machines Trik took 1.5 to 2.5 CPUs for each 1,000 events a second, so 15,000 may need 25 to 40. If the test says
"not fast enough", its table says which part was full. "Dedicated" matters: on shared CPUs the numbers change with the neighbours.

**What it costs.** At Hetzner (CCX43 and CCX63, end of 2026) a server like A is about €0.50 an hour for the first run and €1.50 for the peak, B a fraction of that: **the whole afternoon is
€5 to €15**. Other big clouds take two to four times as much. Look at the price per hour before you order. A new account often may not rent so many CPUs: ask its support a day before.

**How long:** half an hour to set up, then for each run a few minutes to make the data, 10 minutes of load and up to 30 until everything is processed. Plan **2 hours** for the first run and 2 for the peak.
The test ends by itself; the servers don't: [delete them](#deleting-it).

## What to type

Both servers take the release that production runs, so that the test measures the same code: `v1.11.0` below. After a newer release, write its tag in both places. (git then mentions a
"detached HEAD": that is normal.)

**On B** (`ssh root@<address of B>`):

```bash
apt-get update && apt-get install -y git tmux
git clone --depth 1 --branch v1.11.0 https://github.com/abdo-shrief270/trik && cd trik
tmux                                                      # it goes on if your connection breaks (tmux attach brings it back)
tests/load/peak/meta.sh
```

After a few minutes it prints a line that starts with `tests/load/peak/trik.sh`. Copy it, and leave it running until the last run is over.

**On A** (`ssh root@<address of A>`), in a second window:

```bash
apt-get update && apt-get install -y git tmux
git clone --depth 1 --branch v1.11.0 https://github.com/abdo-shrief270/trik && cd trik
tmux
tests/load/peak/trik.sh <address of B> <token> first      # the line that B printed
```

It installs Docker, builds Trik (10 minutes, the first time only), makes the sellers, runs for 10 minutes and shows every 5 seconds where it is. On the way it kills each
service, Redpanda and PostgreSQL once, as a crash would. At the end it prints the table, and its last line starts with **RESULT**.

Then the peak, on the bigger pair: [delete](#deleting-it) the first two servers, rent the other two, type the same on them, and end the last line with `peak` instead of `first`.

Don't be afraid to stop it (Ctrl+C) and to type the same line again: each run starts from nothing.

| It says | Do |
|---|---|
| `machine B doesn't answer` | Is `meta.sh` still running on B? The provider's firewall must let A reach port 8443 of B, and B reach port 443 of A. Nothing else needs to be open |
| `STOPPED: this machine runs a real Trik`, `other containers are on this machine` | You are on the wrong server. Nothing was touched |
| `is half made` | `tests/load/peak/trik.sh down`, then the line again |

The two passwords of the test (the token B prints, and the made-up secret of the deliveries) are made for it, and worth nothing afterwards. Never copy a file of the real server to A or B: the test needs none.

## Reading the table

Start with the last line:

| RESULT | What it means |
|---|---|
| **PASSED** | Nothing was lost, doubled or out of order, and it was as fast as asked |
| **NOTHING LOST, BUT NOT FAST ENOUGH** | Trik is safe at this rate, the machine is too small for it. The lines with **NO** say what was too slow |
| **FAILED** | A message was lost, doubled, mixed up or wrong. Keep both servers, and send the folder `~/trik-load/results` to the developers before you delete anything |

Then the parts:

- **Proof**: every line must say **ok**.
- **Fast enough?** the rate that was asked for, the ack p99 under 50 ms (how fast WhatsApp gets its answer), and customers' messages in the inbox within seconds, whatever the receipts do.
  Receipts may fall behind at the peak.
- **Meta's machine**: when its CPUs were nearly all used, B was the slow one, and the run says nothing about Trik: rent a bigger B.
- **Everything was processed N s after…**: how long Trik needs to catch up. When it isn't done half an hour after the last message, the run is cut off: Meta stops, the rest of the campaigns is cancelled, and what was done until then is compared.
- **Service**: the one near its limit is the one to give more, or to split onto a server of its own. `worker` is Laravel applying what arrived: more CPUs, then `WORKERS=64 tests/load/peak/trik.sh …`
  (it takes as many as there are CPUs).
- **CPU for one event** and **What one event costs PostgreSQL** compare two versions of Trik: statements, plans and WAL don't depend on how fast the machine is, only on the code and on how many messages come
  together. They are missing after a run that killed PostgreSQL (its counts end with it).
- **crashed** counts the restarts: 1 for each that was killed. The workers may show some too: they end when PostgreSQL goes, and start again.

Put the tables into the ADR (a pull request, or send them to the developers). Production is not turned on above what was measured.

**Other numbers:** `SENDS` and `CUSTOMERS` are messages a second, `SECONDS_LONG` how long, `KILLS=no` kills nothing:

```bash
SENDS=1500 CUSTOMERS=1500 SECONDS_LONG=300 tests/load/peak/trik.sh <address of B> <token> first
```

`REACTIONS=yes` lets each customer's message set something off (a webhook of a developer's, written down and never sent) and checks that each did, once. It costs an insert per message.

**Without the Go services:** `WAY=laravel` in front of the same line runs Trik as it is with `go_services: false`: Laravel receives and sends. v1.11.0 doesn't know `WAY` and would run the Go services all
the same: on A, take `main` until a newer release is out (`git fetch --depth 1 origin main && git checkout FETCH_HEAD`; B can stay). The table's title must end with "Laravel alone".

Ask for less. A worker keeps an ordinary number's own rate (76 a second), but serves one campaign at a time: two workers, as in production, send for two sellers at full rate, and more sellers take turns.
Until v1.13.0 a worker sent about six a second and a campaign 45 at most. Customers' messages don't wait behind a campaign: it makes way within about a second.

```bash
WAY=laravel SECONDS_LONG=300 SENDS=0 CUSTOMERS=300 tests/load/peak/trik.sh <address of B> <token> first               # receiving only
WAY=laravel SECONDS_LONG=300 SENDS=152 CUSTOMERS=100 WORKERS=2 tests/load/peak/trik.sh <address of B> <token> first   # with two campaigns, as production
```

`ANSWER_MS=1500` lets Meta take that long to answer a campaign's message, and `HANG=500` lets it take 500 of 100,000 and never answer.

It kills the API, a worker and PostgreSQL on the way (`VICTIMS=worker,worker,worker` chooses others, up to six). The table says for each kill how long customers' messages waited after it.

- **A campaign ends about 2 minutes later.** What a dead worker had on its way to Meta, a dozen as a rule, may have arrived: nobody sends it again, and after 2 minutes it counts as "may have arrived". That is meant to be.
- **Customers' messages of one number wait up to about 5 seconds**, when the worker died while it had them (v1.12.0 and before: 75 seconds and more). For the speed, run it with `KILLS=no`.

Meta answers some calls with a 502 or not at all here too. Such a message is given up and never sent again, as the dispatcher does (ADR 0017): the customer may have it.

## Deleting it

1. Copy the tables you want to keep: `cat ~/trik-load/results/*/result.md`.
2. In the provider's panel **delete** both servers (not "stop": a stopped server is usually still paid for), and their disks, snapshots and private network if they are listed on their own.
3. Look at the bill's page the next day: nothing of the two should be counted any more. (A forgotten pair of the big ones costs about €1,000 a month.)

Only one server left, or you want to start again on it: `tests/load/peak/trik.sh down` removes everything it made, and only that. It doesn't end the bill.

## In CI

The workflow **Load** runs the same scripts, small, only for changes of the services, the drain and the production files: 600 deliveries a second for 70 seconds with the same five kills, on one shared
runner that also plays WhatsApp. Then it breaks what the run left, one thing at a time (`mutate.py`: a message gone, two swapped, a counter one off, a campaign message twice, …), and expects the check to see
each. Beside it the same without the Go services, smaller and without the kills (after one, a campaign needs 2 minutes more; started by hand, it kills there too). It takes about 5 minutes; what bigger runs reached there is in the ADR. A longer one: **Actions › Load › Run workflow**. The table is on the run's page.

## How it works

`services/loadtest` plays Meta:

- **Customers** write at a fixed rate, whatever Trik does: a slow answer doesn't slow them down, and the time of an ack runs from when the delivery was *due*. Each writes four messages one right after the other, the
  next one only when the last got its 200, so the right order is known.
- **The Graph API** answers in 75 to 225 ms, one in a hundred much slower; some refusals, throttles (`130429`, `131056`), 502s and calls without an answer. It counts what each number sends in a second.
- **Three receipts** follow each message it took, for one in twenty before the call itself is answered.
- A delivery without a 200 is sent again, sooner than Meta would, and one in two hundred comes a second time although it got its 200.

`trik.sh` runs production's `compose.yml`, the settings Ansible writes, `go-services.sh` and Laravel's own code. `watch.py` looks every 5 seconds and kills; `check.py` compares what Meta remembers with the
database, row by row, with the conversations, the campaigns' counters and the cost meter.

**What it leaves out:** Cloudflare, media, deliveries with several messages in one, the browsers of the sellers' teams, automations, a second server for the database, and a power cut: a killed program loses its memory, but what it gave
to the system still reaches the disk.
