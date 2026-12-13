# Database high availability and failover

ADR 0015 step 4: each database (the catalog, then every shard) runs as a **Patroni** cluster, a primary plus a
synchronous replica, with **etcd** for consensus and **HAProxy** in front. The app only ever sees two addresses: the
write port (the primary) and the read port (a replica that has every commit applied, else the primary).

Production still runs one PostgreSQL container until the second database server exists. Everything below has been
built and drilled locally and in CI (`infra/docker/ha`, `make ha-up`, `make ha-drill`, workflow **Database HA**).

## What is guaranteed, and what it costs

| | |
|---|---|
| Lost commits on failover | **0**: a commit returns only once the synchronous replica has applied it (`remote_apply`); only that replica can be promoted (`maximum_lag_on_failover: 0`) |
| Stale reads | **0**: the read port only reaches a replica that is Patroni's synchronous standby *and* has applied the primary's heartbeat (committed every second) within the last 4 s; anything else answers 503 and HAProxy closes its connections |
| Extra latency per commit | one round trip to the replica plus its apply time: about 1 ms in the same datacenter (**never put the replica in another datacenter**) |
| Primary server lost | writes stop until Patroni promotes the replica: **about 25 s** measured (etcd's leader key expires after `ttl: 15`, then one Patroni loop and HAProxy's checks). Requests that need the primary meanwhile fail (5xx); queued jobs retry |
| Replica server lost | commits wait up to `wal_sender_timeout` (6 s), then the primary carries on alone; reads move to the primary at once. Measured longest write pause: about 2–7 s |
| Replica alive but its replay stuck (disk, a long conflict) | it leaves the read pool after 4 s; the sync guard (`readcheck.py`) suspends synchronous mode after 10 s and restores it once the replica has caught up. Measured longest write pause: about 11 s |
| Planned switchover (`patronictl switchover`) | a second or two |

While the replica is away, the primary runs alone: commits are not copied anywhere until it is back. Losing the primary
**during** that window loses what was committed meanwhile (pgBackRest's WAL archive still has everything up to about a
minute before). This is the price of `synchronous_mode_strict: false`; strict mode would instead stop every write as
long as the replica is down.

## Layout (production, once the second database server exists)

```
            API servers (DB_HOST=haproxy:5000, DB_READ_HOST=haproxy:5001)
                                  │
              HAProxy on every API server (local, no single point)
               :5000 → GET :8008/primary          :5001 → GET :8009/ (readcheck)
                     │                                      │
   db-1: PostgreSQL + Patroni + readcheck      db-2: PostgreSQL + Patroni + readcheck
                     └──────────── etcd: db-1, db-2, app-1 (three members) ────────────┘
```

- **etcd needs three members** to keep a quorum when one server is lost: one on each database server, the third on
  the app server (it is tiny). With two members, losing either one stops failover.
- All of it on the provider's **private network** only: 5432, 8008, 8009, 2379, 2380 are never published. The UFW
  rules allow them between the cluster's private addresses and nothing else.
- **Clocks:** the read check compares the heartbeat's time (set by the primary) with the replica's clock. Run chrony on
  every server; a skew of more than a second eats into the 4 s / 6 s margins.
- **Patroni's REST API** must require authentication for writes (`restapi.authentication`); the readcheck sidecar
  reads `PATRONI_RESTAPI_USERNAME` / `PATRONI_RESTAPI_PASSWORD` for its config changes.
- **Backups:** pgBackRest archives from whichever node is the primary (`archive_mode: on` with Patroni's
  `archive_command`; both nodes reach the same repositories). Run backups through the write port's node
  (`patronictl list` shows it); `backup.sh` learns to find the primary at step 4.

## Moving production from one PostgreSQL to Patroni (step 4)

1. Order the second server in the same datacenter (same size), add it to the inventory and run the base roles.
2. Bring up etcd on three servers and check `etcdctl endpoint health --cluster`.
3. On the current server, stop the API and workers (`deploy.sh` maintenance), take a full pgBackRest backup, and
   start Patroni on the existing data directory (Patroni adopts a running cluster; `bootstrap` is skipped when the
   data directory exists). It becomes the leader.
4. Start Patroni on the new server: it clones the leader (`basebackup` with a fast checkpoint) and becomes the
   synchronous standby. `patronictl list` shows `Sync Standby`, `streaming`, lag 0.
5. Start HAProxy and check: the write port reports `pg_is_in_recovery() = false`, the read port `true`.
6. Point the app at HAProxy (`DB_HOST`, `DB_PORT`, `DB_READ_HOST`, `DB_READ_PORT` in `app.env`), deploy, leave
   maintenance.
7. Run the drill below once, in a quiet hour.

## Drills

Locally or in CI (`make ha-up && make ha-drill`), three rounds under constant writes and read-after-write checks:

1. kill the primary: the replica is promoted; the old primary comes back through `pg_rewind` as the synchronous
   standby;
2. kill the replica: the primary carries on alone, reads fall back to it;
3. freeze the replica's replay (SIGSTOP on its startup process): it leaves the read pool, the sync guard releases the
   commits, then restores synchronous mode.

Each round must print `LOST COMMITS 0` and `STALE READS 0`, or the drill fails.

In production, after step 4 and then quarterly: `patronictl switchover` to the replica and back, then a real stop of
the primary's container in a quiet hour, watching `patronictl list -W` and HQ → Health.

## When something happens

**`patronictl list` shows no leader:** etcd has lost its quorum (two of three members down). Bring an etcd member back;
Patroni resumes by itself. Never start PostgreSQL by hand on two nodes.

**The replica stays `stopped` or `start failed` after a crash:** look at its log (`docker compose logs pg`). If
`pg_rewind` could not run, rebuild it: `patronictl reinit trik <member>` (it copies the primary again).

**Reads all go to the primary (HQ shows the read port on the primary):** `curl -s db-2:8009` answers
`not readable`. Check, in order: `patronictl list` (is it the `Sync Standby`?), `select * from pg_stat_wal_receiver`
on the replica (streaming?), `select now() - at from trik_ha_heartbeat` in the `postgres` database on the replica (the
heartbeat's age).

**The log says `sync guard: … synchronous mode suspended`:** the replica stopped applying for 10 s. Find out why
(disk full or slow, a query holding a lock that replay needs). Synchronous mode comes back by itself once the replica
has caught up (`sync guard: replica caught up`).

**Adding a replica** (more read capacity): start Patroni on a new server with the same configuration, raise
`synchronous_node_count` to the number of replicas (`patronictl edit-config`), and add the server to HAProxy's
`replicas` backend. Every readable replica must be synchronous: never add one to the read pool otherwise.
