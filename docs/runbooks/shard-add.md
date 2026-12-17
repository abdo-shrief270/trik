# Adding a shard

ADR 0015: workspaces' data (contacts, orders, inbox, WhatsApp, commerce…) lives on **shards**; users, workspaces and
HQ data live in the **catalog**. Production runs **one database** today: the catalog and shard 1 are the same database.
Adding a shard is 🔒 Abdo (it is a production database change), and is only worth it when one database can't keep up
(ADR 0010's numbers; HQ → Health and the database's own load first).

What a shard is, in configuration (`App\Support\Sharding\ShardConnections`):

| Setting | Meaning |
|---|---|
| `TRIK_SHARDS=1,2` | the shard ids (default `1`) |
| `DB_SHARD_2_HOST`, `_PORT`, `_DATABASE` | where shard 2 lives; a shard with neither host nor database of its own **is** the catalog's database |
| `DB_SHARD_2_USERNAME`, `_PASSWORD`, `_OWNER_USERNAME`, `_OWNER_PASSWORD` | its credentials (default: the catalog's) |
| `DB_SHARD_2_READ_HOST`, `_READ_PORT` | its synchronous replicas, if any (never an asynchronous one) |
| `TRIK_SHARD_PLACEMENT=2` | optional: put every **new** organisation on shard 2 (default: the shard with the fewest workspaces) |

Existing workspaces stay where they are: a new shard only receives new organisations (an organisation's workspaces stay
together). Moving a workspace between shards is a later tool (copy, check, switch the directory), not part of this.

## Before

1. Check the CI `shards` job is green on the release you run (the whole suite and the probes run on two shards there).
2. Rehearse locally: `make replica-up`, then `make shards-test`.
3. Backups: a database in the **same PostgreSQL cluster** is covered by the existing pgBackRest stanza; a database on
   **another server** needs its own backups before it takes a single workspace ([`backups.md`](backups.md)).

## Steps

1. **Create the database** (same cluster: as the `postgres` superuser on the server; another server: set it up with
   the same roles from `infra/postgres/roles.sql` first):
   ```sql
   create database trik_shard2 owner trik_owner;
   revoke all on database trik_shard2 from public;
   grant connect on database trik_shard2 to trik_api;
   \c trik_shard2
   alter schema public owner to trik_owner;
   revoke create on schema public from public;
   ```
2. **Configuration through Ansible** (a PR): add `TRIK_SHARDS` and the `DB_SHARD_2_*` values to
   `infra/ansible/templates/app.env.j2` (passwords from the vault; the scheduler and the migrate job need the owner
   ones, the API and workers must not get them: see [`database-roles.md`](database-roles.md)). Leave
   `TRIK_SHARD_PLACEMENT` unset for now, so nothing is placed there by surprise… except that "fewest workspaces"
   **will** pick the empty shard for the next new organisation: if you want to wait, set `TRIK_SHARD_PLACEMENT=1` until
   you're ready.
3. **Migrate** the new database: `docker compose run --rm migrate` (`trik:migrate` migrates the catalog and every shard;
   on the new one it creates every table, the row-level security policies, the definer functions and the app role's
   grants). Check its output lists shard 2.
4. **Run Ansible** (`--tags app`) so the API, workers and scheduler get the new settings (the containers restart).
5. **Watch:** HQ → Health shows both shards' signals (webhook backlog, partitions); `trik:outbox:status` and the
   sweeps loop over both. Create a Lab workspace on the new shard (`TRIK_SHARD_PLACEMENT=2` for a moment, or a new
   organisation) and run a System Lab scenario end to end: inbound message, order, confirmation.

## Rolling back

Before any real workspace is placed on it: remove `2` from `TRIK_SHARDS` (Ansible `--tags app`); the empty database can
stay. After workspaces are placed on it, removing it would hide their data: don't; fix forward.
