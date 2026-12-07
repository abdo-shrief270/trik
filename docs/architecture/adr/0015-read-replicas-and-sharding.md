# ADR 0015: Zero-lag read replicas and sharding by workspace

- **Status:** Proposed
- **Date:** 2026-12-07
- **Related:** ADR 0010 (scale path for message volume), ADR 0011 (Hostinger first, AWS later), ADR 0012 (organizations),
  ADR 0013 (platform administration)

## Context

The owner wants the backend ready to scale from the start: reads on replicas, data spread over several database servers,
API servers behind load balancers. Two requirements frame everything:

1. **No replication lag visible to the app, "not even 10 ms".** A read must never miss a write the app already committed:
   an order created, then its job reading it; a setting saved, then the page reloading it.
2. **Prove sharding works by running two shards**, not only by designing for it.

ADR 0010 covers message *volume* (Go intake, Redpanda, ClickHouse). This ADR covers the *database topology* under the
Laravel control plane.

What the code looks like today (measured 2026-12-07):

- **One PostgreSQL**, two connections: `pgsql` (the restricted role `trik_app`, row-level security) and `owner`
  (migrations and system work across workspaces, ids only).
- **Tenancy is session state:** `TenantContext` writes `app.workspace_id` / `app.workspace_ids` into the connection's
  session, and RLS policies read them. Laravel keeps session-level settings (ADR 0010 §7: no transaction pooling).
- **76 tables:** 38 have `workspace_id`; the rest are global (users, tokens, organizations, workspaces, HQ, queues).
- **Coupling between global and tenant data is small:** tenant tables reference `workspaces` (35 foreign keys) and
  `users` (17, of which 3 on tables that will live on shards, all `on delete set null`). Only a handful of queries join
  tenant tables to `users` or `workspaces`; modules talk through `Application` classes, not joins.
- **Work across workspaces:** 13 classes use the `owner` connection (the minute tick, sweeps, recounts, pruning,
  reports), and about 20 `SECURITY DEFINER` functions serve HQ and webhook routing.
- **Ids are UUIDv7**: no global sequence to coordinate between servers.

## Decision

### 1. Replicas: synchronous, `remote_apply`, so reads can never be stale

- Each database (the catalog and every shard) is a **primary with synchronous replicas**:
  `synchronous_commit = remote_apply`, and `synchronous_standby_names = 'ANY n (…)'` lists **every replica the app may
  read from**, with `n` equal to their number.
- A commit returns **only after every readable replica has applied it**. So a read on a replica sees every transaction
  the app has seen committed, from any process: replica lag is zero by construction, not "small".
- That makes **Laravel's native read/write split safe**, on every connection:
  - plain `select`s go to a replica;
  - transactions, `lockForUpdate`, and anything after a write in the same request (`sticky`) stay on the primary.
- **The cost, accepted:**
  - every commit waits for one round trip to the replicas, about 1 ms within a datacenter. **Replicas must sit in the
    same datacenter** (a remote replica would add its whole network latency to every write);
  - a replica that stops answering would block commits. The cluster manager (below) drops it from the synchronous set
    **and** from the read pool together, within seconds.
- Replicas scale **reads**. Writes scale with **shards** (§2).

**Tooling: self-managed PostgreSQL with Patroni (consensus through etcd), and HAProxy in front.**
- Patroni runs in `synchronous_mode` with `synchronous_node_count` equal to the number of replicas, and handles failover
  (a replica is promoted automatically, without losing a committed transaction).
- HAProxy exposes two ports per cluster: **write** (health check `/primary`) and **read**. Laravel's `write` host and
  `read` host point at them.
- The read port's health check is Trik's own (`infra/docker/ha/readcheck.py`), not Patroni's `/sync` alone: Patroni's
  view of the synchronous set can be up to a loop (seconds) old, so a cut-off replica could still be listed. A replica
  is readable only when it is the synchronous standby **and** has applied the primary's heartbeat (a commit every
  second) within the last 4 s. The primary drops a silent replica from the synchronous set only after
  `wal_sender_timeout` (6 s), so the replica has always left the read pool (HAProxy closes its connections) before a
  commit can return without it. With no readable replica, reads go to the primary.
- A replica that stays connected but stops applying (stuck replay) would hold every commit forever. A guard on the
  primary (same sidecar) suspends synchronous mode after 10 s without replay progress, and restores it once a replica
  has caught up.
- `synchronous_mode_strict` is off: with the replica gone, the primary keeps taking writes alone (until the replica is
  back, a lost primary would lose those commits; pgBackRest's archive still has them up to about a minute).
- Measured (the drill in CI, `make ha-drill`): 0 lost commits and 0 stale reads when killing the primary, killing the
  replica, or freezing its replay; about 25 s without writes when the primary's server is lost. Runbook:
  `docs/runbooks/database-failover.md`.
- **Rejected: managed replicas** (RDS read replicas, Aurora). Their replicas are asynchronous (typically 10–20 ms or more
  behind), which breaks requirement 1. Managed databases stay possible for the catalog's backups and the like, not for
  readable replicas.
- **Rejected: PgBouncer in transaction mode.** Tenancy is session state (ADR 0010 §7). HAProxy passes TCP through, and
  Octane keeps a few long-lived connections per worker.

### 2. Sharding: by workspace, in the application, with a catalog database

**The shard key is the workspace.** Every tenant row already carries `workspace_id`, every request and job already
activates exactly one workspace (or a read-only set from one organization), and no customer query spans two
workspaces.

**Two kinds of database:**

| Database | Holds | Why |
|---|---|---|
| **Catalog** (one cluster) | users, tokens, sessions; organizations and their members and audit; workspaces, **members, roles, invitations, features**, the workspace and organization audit logs; the **shard directory**; HQ and support (admins, notes, announcements, maintenance, status, tickets, access grants, deletions, the Lab); queue and cache tables | Needed before a workspace is known (sign-in, permissions, webhook routing), or by staff across all workspaces |
| **Shards** (1…N clusters) | everything else with `workspace_id`: contacts, orders, inbox, WhatsApp messages and webhooks, broadcasts, commerce, confirmation, risk, analytics, compliance; plus a **copy of each of its workspaces' rows and their organizations'** (the whole row) | The data that grows with customers |

- **The shard directory** (`workspaces.shard` in the catalog, cached in Redis and per process) says where a workspace
  lives. **All workspaces of one organization live on the same shard**, so organization views (`runReadOnly`, ADR 0012)
  stay single-database queries.
- **Routing is automatic:** activating a workspace (`TenantContext::set/run`) also makes **its shard the default
  connection**. Tenant models (`BelongsToWorkspace`) use the default connection; global models are pinned to the
  catalog. Module code doesn't name shards.
- **Rejected: Citus.** Its workers would not see our session-level tenant settings (it propagates only `SET LOCAL`
  inside transactions), and its support for new PostgreSQL majors lags. Rejected too: one database per workspace (too
  many connections and migrations to run).
- **Webhooks find their shard by asking:** a WhatsApp number or a store is found through the same narrow `SECURITY
  DEFINER` functions, asked of each shard in turn (`ShardRouter`); the shard that answered is remembered per process
  (a number or store never changes shard), so a known key costs one query. An unknown key costs one indexed lookup per
  shard, which is fine for a handful; with many shards, a routing index in the catalog replaces the scan.
- **Single-database mode stays the default:** the catalog and shard 1 can be the same database (today's production). A
  new shard is a configuration entry; new workspaces are placed on the shard with the most room; moving a workspace is a
  copy, a check and a directory switch (a later tool).

**Rules that keep sharding correct:**
- **No transaction spans the catalog and a shard.** Writes to `workspaces` and `workspaces_organizations` happen in the
  catalog, and `ShardMirror` copies the row to the workspace's shard right after, inside the catalog's transaction: if
  the copy fails, the catalog's write rolls back. If the catalog rolls back after the copy, an unreachable copy is left
  on the shard, which nothing reads; its slug is renamed (never deleted) when a new workspace needs it. Deleting a
  workspace deletes its copy, and its data on the shard with it (foreign keys cascade).
- **Shard tables reference only shard tables and the copies** (`workspaces`, `workspaces_organizations`). The three
  `users` foreign keys (`on delete set null`) are dropped; the columns keep the id. Nothing deletes users today; when
  something does, it clears them on every shard.
- **Catalog tables are reached through the catalog:** catalog models `use OnCatalog`, and query-builder code uses
  `Catalog::table()` / `Catalog::transaction()`: `DB::table()` follows the active workspace to its shard.
- **Work across workspaces runs per shard:** the sweeps, the confirmation tick, badge recounts, compliance pruning,
  partitions and reports loop over `Shards::shardOwners()`; HQ's functions run on the workspace's shard, or on every
  shard with their results merged in PHP (the overview, the status signals, the webhook backlog).
- **Tests enforce it:** every table has exactly one home, models agree with their table's home, no foreign key leaves
  its database, and no code reaches a catalog table through `DB::table()` (`ShardHomesTest`); `TwoShardsTest` runs
  against a real second database; CI runs the whole suite and the probes with two shards.

### 3. Many API servers behind load balancers

The API is close to stateless already (Octane, Sanctum tokens, Redis cache and queues, Centrifugo for real time). To
run several:
- scheduled work runs once (`onOneServer`, Redis locks), which is already the rule;
- no state on local disk (status files and uploads go to shared storage);
- Cloudflare (and later a cloud load balancer) spreads traffic; no sticky sessions are needed.

### 4. Rollout

| Step | What changes | Trigger |
|---|---|---|
| 1 | Read/write split with a synchronous replica, in local, CI and code | Now |
| 2 | Shard routing, catalog/shard split of the schema, per-shard system work | Now |
| 3 | **Two shards running** (each with a synchronous replica) in CI and locally: the full test suite and the security probes | Now |
| 4 | Production: Patroni + HAProxy for the existing database (a replica on a second server in the same datacenter). Built and drilled locally and in CI (`infra/docker/ha`) | When the server is added |
| 5 | Production: a second shard | Measured need (size, write load), or a large customer that should be isolated |

Production stays a single database until step 4: every change before it is tested in both single-database and
two-shard mode.

## Consequences

- Reads scale with replicas, writes and storage with shards, and the app never reads stale data.
- Writes pay about 1 ms more per commit, and replicas must be in the primary's datacenter.
- Database operations get harder: Patroni, etcd and HAProxy to run, and one migration run per database. Ansible and a
  runbook cover them.
- Code must respect the catalog/shard line. Architecture tests catch the usual mistakes.
- Cross-workspace reports (HQ) fan out to every shard. Fine at tens of shards. Beyond that, they move to ClickHouse
  (ADR 0010).
