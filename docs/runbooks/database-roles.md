# Database roles and credentials

| Role | Login | Used by | Can do |
|---|---|---|---|
| `trik_owner` | yes | migrations (deploy job), scheduler (`whatsapp:maintain`, `whatsapp:sweep`) | owns tables; bypasses RLS as owner |
| `trik_app` | no | — (a role others become) | read/write app tables, **subject to RLS** |
| `trik_api` | yes | API and queue workers | only `SET ROLE trik_app`; nothing on its own |
| `trik_ingest` | yes, once it has a password | the Go message-writer (ADR 0017) | call the functions granted to it; no table |
| `trik_dispatch` | yes, once it has a password | the Go dispatcher | run the `whatsapp_dispatch_*` functions; no table |

Created by [`infra/postgres/roles.sql`](../../infra/postgres/roles.sql) with a new database; the last two get their passwords and rights as described below.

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

## The Go services' two roles

Migrations can't create roles in production. `./go-services.sh roles` on the server does it as the superuser, for every database in `go_databases`: it runs
[`ingest-role.sql`](../../infra/postgres/ingest-role.sql) and [`dispatch-role.sql`](../../infra/postgres/dispatch-role.sql) with the vault's passwords, which go in on stdin and
not into PostgreSQL's log. Run it before or after the release that brings the functions, again after a restore, and again to change a password: it changes nothing else.
A service whose `/readyz` says that PostgreSQL is not ready, with the database up, misses a right: run it again. To take a login away: `alter role trik_ingest nologin;`.

If the password of `trik_ingest` leaks: whoever has it reads no table, but can find the workspace of a phone number id they know and store invented deliveries for it. Take the
login away at once, then set a new password.

## What PostgreSQL's log may hold

A statement that takes more than half a second is logged, but never the values it was given: those are customers' phone numbers and messages. Errors are logged without their detail for the
same reason. `roles.sql` sets both with a new database. A server from before v1.11.0 needs it once (it restarts nothing, and stays):

```bash
docker compose exec postgres psql -U postgres trik -c "alter system set log_parameter_max_length = 0" -c "alter system set log_error_verbosity = 'terse'" -c "select pg_reload_conf()"
```

It holds for the whole server: every role and database, a second shard's too. It is kept in the server's data folder, so another server (a shard of its own, a replica that already runs), and one
restored from a dump or from a backup made before, needs the command too. Check: `show log_error_verbosity` says `terse`.

What was logged before stays until Docker has rotated it out (5 files of 20 MB). What can still be in the log: a value that somebody writes into the SQL itself (in `psql`), and one that the first
line of an error quotes (`invalid input syntax for type uuid: "…"`). To see the detail of an error, look at Trik's own error report; only a deadlock's two statements are nowhere else:
`alter system set log_error_verbosity = 'default'` and `select pg_reload_conf()` for as long as you look for one, then the command above.

## Checking a server

```sql
select rolname, rolsuper, rolbypassrls, rolinherit from pg_roles where rolname like 'trik_%';
-- as trik_api, after `reset role`, this must fail with "permission denied":
select count(*) from whatsapp_messages;
-- everything trik_ingest may call (IngestTest holds the list):
select p.proname from pg_proc p where p.prosecdef and has_function_privilege('trik_ingest', p.oid, 'execute');
```
