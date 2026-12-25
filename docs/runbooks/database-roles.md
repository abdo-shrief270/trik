# Database roles and credentials

| Role | Login | Used by | Can do |
|---|---|---|---|
| `trik_owner` | yes | migrations (deploy job), scheduler (`whatsapp:maintain`, `whatsapp:sweep`) | owns tables; bypasses RLS as owner |
| `trik_app` | no | — (a role others become) | read/write app tables, **subject to RLS** |
| `trik_api` | yes | API and queue workers | only `SET ROLE trik_app`; nothing on its own |
| `trik_ingest` | yes, once it has a password | the Go message-writer (ADR 0017) | call the functions granted to it; no table |
| `trik_dispatch` | yes | the Go dispatcher | run the `whatsapp_dispatch_*` functions; no table |

Created by [`infra/postgres/roles.sql`](../../infra/postgres/roles.sql); `trik_dispatch` by
[`infra/postgres/dispatch-role.sql`](../../infra/postgres/dispatch-role.sql).

A new `SECURITY DEFINER` function must `revoke all … from public` and grant `trik_app` (or the one role it is for): PostgreSQL lets everybody run a
new function, the services' roles too. `GoDispatcherTest` fails when one is open.

## Environment per host

| Host | `DB_USERNAME` | `DB_ROLE` | `DB_OWNER_USERNAME` |
|---|---|---|---|
| API, workers | `trik_api` | `trik_app` | **unset** (the `owner` connection then has no access) |
| Scheduler, deploy job | `trik_api` | `trik_app` | `trik_owner` |

Rules:

- The owner password lives only in the deploy secret store and on the scheduler host.
- `trik_api` has `statement_timeout = 15s`, `idle_in_transaction_session_timeout = 30s` and `lock_timeout = 5s`.
- Local development uses one superuser (`trik`) for convenience. That is never the production setup.
- `/readyz` fails if the API connection is not running as `trik_app`.

## Adding `trik_ingest` to an existing server

Migrations can't create roles in production, so the owner does it once, as the superuser, **before** `message-writer` first starts (before or after the release that
brings the functions, both work). On the server, in the folder of `compose.yml`; it asks for the password twice and nothing lands in the shell's history:

```bash
docker compose exec postgres psql -U postgres -d trik
```

```sql
create role trik_ingest nologin noinherit nosuperuser nocreatedb nocreaterole nobypassrls connection limit 40;
grant connect on database trik to trik_ingest;
alter role trik_ingest set statement_timeout = '15s';
alter role trik_ingest set idle_in_transaction_session_timeout = '30s';
alter role trik_ingest set lock_timeout = '5s';
alter role trik_ingest set log_parameter_max_length = 0;   -- its parameters are customers' messages: never in the log
alter role trik_ingest set log_error_verbosity = terse;    -- nor quoted in an error
\password trik_ingest
alter role trik_ingest login;
-- only if the release with the functions is already there (its migration grants them when the role exists):
grant execute on function whatsapp_ingest_store(uuid[], uuid[], uuid[], timestamptz[], text[], boolean),
  whatsapp_webhook_route_trik_app(varchar), whatsapp_webhook_route_trik_waba(varchar) to trik_ingest;
```

With shards: the `grant connect` and the last grant on every shard's database. Then `message-writer`'s `/readyz` answers 200; `503 postgres 1 is not ready` with the
database up means that the last grant is missing. To take it all back: `alter role trik_ingest nologin;`.

If its password leaks: whoever has it reads no table, but can find the workspace of a phone number id they know and store invented deliveries for it. Take the
login away at once, then set a new password.

## Checking a server

```sql
select rolname, rolsuper, rolbypassrls, rolinherit from pg_roles where rolname like 'trik_%';
-- as trik_api, after `reset role`, this must fail with "permission denied":
select count(*) from whatsapp_messages;
-- everything trik_ingest may call (IngestTest holds the list):
select p.proname from pg_proc p where p.prosecdef and has_function_privilege('trik_ingest', p.oid, 'execute');
```
