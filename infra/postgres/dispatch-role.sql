-- The Go dispatcher's database role (ADR 0017, docs/runbooks/dispatcher.md). It has no right on any table: it may only run
-- the whatsapp_dispatch_* functions. Run as a superuser on every database of the shards, before or after the migration
-- 2026_12_31_002100, and again after a restore; repeating it changes nothing but the password:
--   psql -v dispatch_password="$PW" -d trik -f infra/postgres/dispatch-role.sql

\set ON_ERROR_STOP on

select not exists (select 1 from pg_roles where rolname = 'trik_dispatch') as missing \gset
\if :missing
create role trik_dispatch;
\endif
alter role trik_dispatch login password :'dispatch_password' nosuperuser nocreatedb nocreaterole noinherit nobypassrls connection limit 40;
alter role trik_dispatch set statement_timeout = '10s';
alter role trik_dispatch set idle_in_transaction_session_timeout = '10s';
alter role trik_dispatch set lock_timeout = '5s';
-- what it sends and what it gets wrong may hold customers' data: neither goes into the server's log (as for trik_ingest)
alter role trik_dispatch set log_parameter_max_length = 0;
alter role trik_dispatch set log_error_verbosity = terse;

select format('grant connect on database %I to trik_dispatch', current_database()) \gexec
grant usage on schema public to trik_dispatch;
select format('grant execute on function %s to trik_dispatch', p.oid::regprocedure)
from pg_proc p join pg_namespace n on n.oid = p.pronamespace
where n.nspname = 'public' and p.proname in
    ('whatsapp_dispatch_number', 'whatsapp_dispatch_begin', 'whatsapp_dispatch_finish', 'whatsapp_dispatch_release', 'whatsapp_dispatch_pause') \gexec
