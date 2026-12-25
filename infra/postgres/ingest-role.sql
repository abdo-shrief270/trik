-- The Go message-writer's database role (ADR 0017, docs/runbooks/go-services.md). It has no right on any table: it may only
-- find a number's workspace and store deliveries. Run as a superuser on every database of the shards, before or after the
-- migration 2026_12_31_002000, and again after a restore; repeating it changes nothing but the password. `go-services.sh roles`
-- does it, with dispatch-role.sql; by hand:
--   psql -v ingest_password="$PW" -d trik -f infra/postgres/ingest-role.sql

\set ON_ERROR_STOP on

select not exists (select 1 from pg_roles where rolname = 'trik_ingest') as missing \gset
\if :missing
create role trik_ingest;
\endif
alter role trik_ingest login password :'ingest_password' nosuperuser nocreatedb nocreaterole noinherit nobypassrls connection limit 40;
alter role trik_ingest set statement_timeout = '15s';
alter role trik_ingest set idle_in_transaction_session_timeout = '30s';
alter role trik_ingest set lock_timeout = '5s';
-- its parameters are customers' messages: never in the server's log, also when a statement is slow; and an error without its
-- detail, where PostgreSQL quotes the line of JSON it can't read
alter role trik_ingest set log_parameter_max_length = 0;
alter role trik_ingest set log_error_verbosity = terse;

select format('grant connect on database %I to trik_ingest', current_database()) \gexec
grant usage on schema public to trik_ingest;
select format('grant execute on function %s to trik_ingest', p.oid::regprocedure)
from pg_proc p join pg_namespace n on n.oid = p.pronamespace
where n.nspname = 'public' and p.proname in ('whatsapp_ingest_store', 'whatsapp_webhook_route_trik_app', 'whatsapp_webhook_route_trik_waba') \gexec
