-- Production database roles (ADR 0011, docs/security/2026-11-review.md F-14).
-- Run once as a superuser when the database is created, e.g. from Ansible:
--   psql -v owner_password="$OWNER_PW" -v api_password="$API_PW" -d trik -f infra/postgres/roles.sql
--
--   trik_owner  owns the schema and tables. Used ONLY by migrations and the scheduler
--               (whatsapp:maintain, whatsapp:sweep). Its password never reaches API or worker hosts.
--   trik_app    no login. Has data access to app tables; row-level security applies to it.
--   trik_api    the login the API and queue workers use. Owns nothing and has no privileges of
--               its own (NOINHERIT): it can only act as trik_app. If the app is compromised,
--               RESET ROLE leaves an attacker with no access at all, so RLS can't be switched off.
--   trik_ingest the Go services (ADR 0017). No right on any table: it can only call the functions migrations grant it.
--               With -v ingest_password="$INGEST_PW" it can log in; without, it only exists, so that migrations can
--               grant to it. An existing server: docs/runbooks/database-roles.md.

\set ON_ERROR_STOP on
-- the passwords below don't get into the server's log either, also when a statement fails
set log_min_duration_statement = -1;
set log_min_error_statement = panic;

create role trik_owner login password :'owner_password' nosuperuser nocreatedb nocreaterole nobypassrls;
create role trik_app nologin nosuperuser nobypassrls;
create role trik_api login password :'api_password' noinherit nosuperuser nocreatedb nocreaterole nobypassrls connection limit 200;

grant trik_app to trik_owner with admin option;   -- the first migration re-grants and sets default privileges
grant trik_app to trik_api;                       -- trik_api may SET ROLE trik_app, nothing else

alter database trik owner to trik_owner;
revoke all on database trik from public;
grant connect on database trik to trik_api;
alter schema public owner to trik_owner;
revoke create on schema public from public;

-- Defaults that limit damage from a runaway query or a stuck transaction
alter role trik_api set statement_timeout = '15s';
alter role trik_api set idle_in_transaction_session_timeout = '30s';
alter role trik_api set lock_timeout = '5s';

-- The server's log never holds the values of a query: they are customers' phone numbers and messages. Slow statements are logged with
-- $1, $2, … and an error without its detail ("Key (phone)=(…) already exists"). Trik's own error report still has what is needed.
-- An existing server: docs/runbooks/database-roles.md
alter system set log_parameter_max_length = 0;
alter system set log_error_verbosity = 'terse';
select pg_reload_conf();

\if :{?ingest_password}
\else
  \set ingest_password ''
\endif
create role trik_ingest nologin noinherit nosuperuser nocreatedb nocreaterole nobypassrls connection limit 40;
grant connect on database trik to trik_ingest;
alter role trik_ingest set statement_timeout = '15s';
alter role trik_ingest set idle_in_transaction_session_timeout = '30s';
alter role trik_ingest set lock_timeout = '5s';
-- its parameters are customers' messages: never in the server's log, also when a statement is slow
alter role trik_ingest set log_parameter_max_length = 0;
-- and an error is logged without its detail: PostgreSQL quotes the line of JSON it can't read
alter role trik_ingest set log_error_verbosity = terse;
select :'ingest_password' <> '' as ingest_logs_in \gset
\if :ingest_logs_in
  alter role trik_ingest login password :'ingest_password';
\endif
