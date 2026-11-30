<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * System health (#425, ADR 0013 §8): what used to take an `ssh` session.
 *
 *  - platform_schedule_runs: the last run of each scheduled task, written by the scheduler (ScheduleRecorder), with
 *    when it is next due, so a task that stopped running shows up as overdue.
 *  - admin_webhook_backlog(): stored deliveries not yet processed, per source (whatsapp, commerce), provider and
 *    workspace: pending (still being retried) and parked (gave up after MAX_ATTEMPTS = 5), and the oldest. Ids and counts.
 *  - admin_pg_activity(): connections by state, and how long the longest active queries have run. Never the query text
 *    (it can hold phone numbers).
 *  - admin_slow_queries(n): the slowest normalised statements from pg_stat_statements, when that extension is installed
 *    (constants are `$1` there); otherwise nothing.
 *
 * SECURITY DEFINER functions owned by the owner role, granted to the app role, called only behind `platform.*` permissions.
 */
return new class extends Migration
{
    private const array FUNCTIONS = ['admin_webhook_backlog()', 'admin_pg_activity()', 'admin_slow_queries(integer)'];

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists platform_schedule_runs (
                task varchar(200) primary key,
                expression varchar(100) not null,
                started_at timestamptz,
                finished_at timestamptz,
                runtime_ms integer,
                failed boolean not null default false,
                next_due_at timestamptz,
                updated_at timestamptz not null default now()
            )
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin_webhook_backlog()
            returns table (source text, provider text, workspace_id uuid, pending bigint, parked bigint, oldest_at timestamptz)
            language sql stable security definer set search_path = pg_catalog, public as $$
                select 'whatsapp', e.provider::text, e.workspace_id,
                       count(*) filter (where e.attempts < 5), count(*) filter (where e.attempts >= 5), min(e.created_at)
                from whatsapp_webhook_events e
                where e.processed_at is null
                group by 2, 3
                union all
                select 'commerce', coalesce(s.platform::text, 'unknown'), e.workspace_id,
                       count(*) filter (where e.attempts < 5), count(*) filter (where e.attempts >= 5), min(e.created_at)
                from commerce_webhook_events e left join commerce_stores s on s.id = e.store_id
                where e.processed_at is null
                group by 2, 3
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin_pg_activity()
            returns jsonb language sql stable security definer set search_path = pg_catalog, public as $$
                select jsonb_build_object(
                    'by_state', coalesce((select jsonb_object_agg(st, n) from (
                        select coalesce(state, 'background') as st, count(*) as n from pg_stat_activity
                        where datname = current_database() group by 1) x), '{}'::jsonb),
                    'max_connections', current_setting('max_connections')::int,
                    'size_bytes', pg_database_size(current_database()),
                    'longest_active_seconds', coalesce((select jsonb_agg(s order by s desc) from (
                        select round(extract(epoch from now() - query_start))::int as s from pg_stat_activity
                        where datname = current_database() and state = 'active' and pid <> pg_backend_pid() and query_start is not null
                        order by query_start limit 5) y), '[]'::jsonb)
                )
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin_slow_queries(n integer)
            returns table (query text, calls bigint, mean_ms double precision, total_ms double precision)
            language plpgsql stable security definer set search_path = pg_catalog, public as $$
            begin
                if not exists (select 1 from pg_extension where extname = 'pg_stat_statements') then
                    return;
                end if;
                return query execute
                    'select left(regexp_replace(s.query, ''\s+'', '' '', ''g''), 200), s.calls, s.mean_exec_time, s.total_exec_time
                     from pg_stat_statements s join pg_database d on d.oid = s.dbid
                     where d.datname = current_database()
                     order by s.mean_exec_time desc limit $1' using least(greatest(n, 1), 20);
            end
            $$
            SQL);

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        foreach (self::FUNCTIONS as $fn) {
            DB::statement("revoke all on function {$fn} from public");
            if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
                DB::statement("grant execute on function {$fn} to \"{$role}\"");
            }
        }
    }

    public function down(): void
    {
        foreach (self::FUNCTIONS as $fn) {
            DB::statement("drop function if exists {$fn}");
        }
        DB::statement('drop table if exists platform_schedule_runs');
    }
};
