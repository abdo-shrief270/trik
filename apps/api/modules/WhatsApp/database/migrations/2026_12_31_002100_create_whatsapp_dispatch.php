<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the Go dispatcher (services/dispatcher, ADR 0017) needs from the database.
 *
 *  - whatsapp_number_pace: one row per number that has been handed to the dispatcher. It is the number's clock: whoever
 *    sends from it (the dispatcher, a PHP drain, one message of an agent) takes the next free moment here, so together
 *    they never pass Meta's rate. Also its pause after a throttle (`cool_until`, for everybody) and the campaign's pause
 *    while the provider is failing (`hold_until`), and which dispatcher has the number (`holder`): another one starts
 *    a second after the last moment the first one took. A number without a row keeps today's rate limiter in Redis.
 *  - functions for the role trik_dispatch, which has no right on any table. Each names the workspace and checks it
 *    against the number. A send belongs to whoever holds its exact `lease_until`: a claim, a begin and a retry each
 *    write a new one, so a record read twice, or one whose lease was handed back, begins nothing.
 *
 * A customer blocked (#72) after the sends were planned gets nothing either: the begin leaves the send out, the dispatcher
 * hands it back, and Laravel's next plan fails it as it does every blocked one.
 *
 * None of them waits for a send's row or a broadcast's counters while it holds another (skip locked), so they can't
 * deadlock with a cancel or a webhook batch. Additive; nothing uses it until `go_dispatcher` is on.
 *
 * In production the migration's role can't create roles: run infra/postgres/dispatch-role.sql there (before or after).
 */
return new class extends Migration
{
    private const array FUNCTIONS = [
        'whatsapp_dispatch_number(uuid, uuid)',
        'whatsapp_dispatch_begin(text, jsonb)',
        'whatsapp_dispatch_finish(jsonb, boolean)',
        'whatsapp_dispatch_release(uuid, uuid, uuid, timestamptz, timestamptz, timestamptz, uuid[])',
        'whatsapp_dispatch_pause(uuid, uuid, integer, integer)',
    ];

    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign keys lock workspaces and whatsapp_numbers briefly
        DB::statement(<<<'SQL'
            create table whatsapp_number_pace (
                number_id uuid primary key references whatsapp_numbers (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                per_second integer not null check (per_second between 1 and 10000),
                next_at timestamptz not null,
                cool_until timestamptz,
                hold_until timestamptz,
                holder varchar(64),
                holder_until timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            ) with (fillfactor = 50)
            SQL);
        DB::statement('create index whatsapp_number_pace_workspace_idx on whatsapp_number_pace (workspace_id)');
        RowLevelSecurity::enable('whatsapp_number_pace');

        // the number's provider and encrypted credentials: only an active one that was handed to the dispatcher
        DB::statement(<<<'SQL'
            create or replace function whatsapp_dispatch_number(p_workspace uuid, p_number uuid)
            returns table (provider varchar, external_id varchar, credentials text)
            language sql stable security definer set search_path = pg_catalog, public, pg_temp
            as $$
                select n.provider, n.external_id, n.credentials
                from whatsapp_numbers n
                join whatsapp_number_pace p on p.number_id = n.id and p.workspace_id = n.workspace_id
                join workspaces w on w.id = n.workspace_id
                where n.id = p_number and n.workspace_id = p_workspace and n.status = 'active' and not n.is_test
                  and n.provider in ('meta_cloud', '360dialog') and not w.sandbox and w.suspended_at is null
            $$
            SQL);

        /*
         * Counts the attempt of the sends that may go out now and gives each number its next free moments. One call
         * serves many numbers. A request: {workspace, number, broadcast, lease, from, to, ids}. An answer, in the same
         * order: {state, wait_us, per_second, lease, sends: [[id, created_at, attempt, phone]]}; `state` other than `go`:
         * nothing was begun.
         */
        DB::statement(<<<'SQL'
            create or replace function whatsapp_dispatch_begin(p_instance text, p_requests jsonb)
            returns jsonb
            language plpgsql volatile security definer set search_path = pg_catalog, public, pg_temp
            as $$
            declare
                r record;
                n record;
                pace whatsapp_number_pace%rowtype;
                t timestamptz;
                v_state text;
                v_start timestamptz;
                v_end timestamptz;
                v_lease timestamptz;
                v_sends jsonb;
                v_count integer;
                v_out jsonb := '[]'::jsonb;
            begin
                if jsonb_array_length(p_requests) > 500 or coalesce(length(p_instance), 0) not between 1 and 64 then
                    raise exception 'whatsapp_dispatch_begin: bad call' using errcode = '22023';
                end if;
                -- every number's clock, always in the same order (two dispatchers may ask for the same ones)
                perform 1 from whatsapp_number_pace p
                    where p.number_id in (select (q ->> 'number')::uuid from jsonb_array_elements(p_requests) q)
                    order by p.number_id for update;

                for r in
                    select x.workspace, x.number, x.broadcast, x.lease, x."from", x."to", x.ids
                    from jsonb_array_elements(p_requests) with ordinality as q (value, i)
                    cross join lateral jsonb_to_record(q.value)
                        as x (workspace uuid, number uuid, broadcast uuid, lease timestamptz, "from" timestamptz, "to" timestamptz, ids uuid[])
                    order by q.i
                loop
                    v_sends := '[]'::jsonb;
                    v_lease := null;
                    v_start := null;
                    select * into pace from whatsapp_number_pace p where p.number_id = r.number and p.workspace_id = r.workspace;
                    select wn.status, wn.is_test, wn.provider, w.sandbox, w.suspended_at into n
                        from whatsapp_numbers wn join workspaces w on w.id = wn.workspace_id
                        where wn.id = pace.number_id and wn.workspace_id = r.workspace;
                    t := clock_timestamp();
                    v_state := case
                        when n.status is null or n.is_test or n.sandbox or n.provider not in ('meta_cloud', '360dialog') then 'refused'
                        when n.status <> 'active' then 'disconnected'
                        when n.suspended_at is not null then 'suspended'
                        when r.lease is null or r.lease <= t then 'expired'
                        when pace.cool_until > t then 'cooling'
                        when pace.hold_until > t then 'held'
                        when pace.holder <> p_instance and pace.holder_until + interval '1 second' > t then 'busy'
                        else 'go'
                    end;
                    if v_state = 'busy' then
                        v_start := pace.holder_until + interval '1 second';
                    elsif v_state = 'go' then
                        v_lease := t + interval '120 seconds';
                        with mine as (
                            select s.id, s.created_at from whatsapp_broadcast_sends s
                            where s.id = any (r.ids) and s.created_at between r."from" and r."to"
                              and s.workspace_id = r.workspace and s.number_id = r.number and s.broadcast_id = r.broadcast
                              and s.status = 'queued' and s.lease_until = r.lease
                              and not exists ( -- ContactBlockList: a merged contact is blocked when the one it became is
                                  select 1 from contacts_contacts c left join contacts_contacts m on m.id = c.merged_into_id
                                  where c.workspace_id = s.workspace_id and c.phone = s.contact_phone
                                    and case when c.merged_into_id is null then c.blocked_at else m.blocked_at end is not null)
                            for update of s skip locked
                        ), begun as (
                            update whatsapp_broadcast_sends s
                            set attempts = s.attempts + 1, error = null, lease_until = v_lease
                            from mine where s.id = mine.id and s.created_at = mine.created_at
                            returning s.id, s.created_at, s.attempts, s.contact_phone
                        )
                        select coalesce(jsonb_agg(jsonb_build_array(b.id, b.created_at, b.attempts, b.contact_phone) order by b.id), '[]'::jsonb), count(*)
                            into v_sends, v_count from begun b;
                        v_start := greatest(pace.next_at, t);
                        if v_count > 0 then
                            v_end := v_start + make_interval(secs => v_count::double precision / pace.per_second);
                            update whatsapp_number_pace p set next_at = v_end, holder = p_instance, holder_until = v_end where p.number_id = r.number;
                        end if;
                    end if;
                    v_out := v_out || jsonb_build_object(
                        'state', v_state,
                        'wait_us', greatest(0, floor(extract(epoch from v_start - clock_timestamp()) * 1000000)),
                        'per_second', pace.per_second,
                        'lease', v_lease,
                        'sends', v_sends
                    );
                end loop;

                return v_out;
            end
            $$
            SQL);

        /*
         * Writes what happened to begun sends, with their broadcasts' counters, in one transaction. An outcome:
         * {workspace, number, broadcast, id, at, lease, attempt, result, message_id, error, wait}. `sent` and `failed`
         * are final, also after a cancel that came while the message was at the provider; `sent` also corrects a send
         * given up as unknown meanwhile. `retry` waits `wait` seconds; `release` was begun but never called: its attempt
         * isn't counted. The send must still be the one that was begun (its lease and attempt): writing an outcome twice
         * changes nothing. Returns the ids whose row or counters somebody else holds right now: to be sent again.
         */
        DB::statement(<<<'SQL'
            create or replace function whatsapp_dispatch_finish(p_outcomes jsonb, p_wait boolean default false)
            returns jsonb
            language plpgsql volatile security definer set search_path = pg_catalog, public, pg_temp
            as $$
            declare
                v_broadcasts uuid[];
                v_free uuid[];
                v_moves jsonb;
                v_again jsonb;
            begin
                if jsonb_array_length(p_outcomes) > 1000 then
                    raise exception 'whatsapp_dispatch_finish: bad call' using errcode = '22023';
                end if;
                select array_agg(distinct (o ->> 'broadcast')::uuid) into v_broadcasts from jsonb_array_elements(p_outcomes) o;
                -- waiting is safe for one broadcast only: nothing else is held yet
                if p_wait and cardinality(v_broadcasts) = 1 then
                    perform 1 from whatsapp_broadcast_stats s where s.broadcast_id = v_broadcasts[1] for update;
                end if;
                with held as (
                    select s.broadcast_id from whatsapp_broadcast_stats s where s.broadcast_id = any (v_broadcasts) for update skip locked
                )
                select array_agg(b) into v_free from unnest(v_broadcasts) b
                    where b in (select h.broadcast_id from held h)
                       or not exists (select 1 from whatsapp_broadcast_stats s where s.broadcast_id = b);

                with o as materialized (
                    select * from jsonb_to_recordset(p_outcomes) as x (workspace uuid, number uuid, broadcast uuid, id uuid, at timestamptz,
                        lease timestamptz, attempt integer, result text, message_id text, error jsonb, wait integer)
                ), hit as (
                    select s.id, s.created_at, s.status as was, o.result, o.message_id, o.error, o.wait
                    from o join whatsapp_broadcast_sends s on s.id = o.id and s.created_at = o.at
                    where o.broadcast = any (v_free) and s.broadcast_id = o.broadcast and s.workspace_id = o.workspace and s.number_id = o.number
                      and s.attempts = o.attempt and o.result in ('sent', 'failed', 'retry', 'release')
                      and ((s.status = 'queued' and s.lease_until = o.lease)
                        or (s.status = 'cancelled' and o.result in ('sent', 'failed'))
                        or (s.status = 'failed' and o.result = 'sent' and s.error ->> 'code' in ('send-outcome-unknown', 'dispatch-lost')))
                    for update of s skip locked
                ), done as (
                    update whatsapp_broadcast_sends s set
                        status = case when hit.result in ('sent', 'failed') then hit.result else s.status end,
                        provider_message_id = case when hit.result = 'sent' then hit.message_id else s.provider_message_id end,
                        sent_at = case when hit.result = 'sent' then now() else s.sent_at end,
                        failed_at = case hit.result when 'failed' then now() when 'sent' then null else s.failed_at end,
                        error = case when hit.result = 'sent' then null else hit.error end,
                        attempts = case when hit.result = 'release' then s.attempts - 1 else s.attempts end,
                        lease_until = case when hit.result in ('retry', 'release') and hit.wait > 0 then clock_timestamp() + make_interval(secs => least(hit.wait, 600)) end,
                        updated_at = now()
                    from hit where s.id = hit.id and s.created_at = hit.created_at
                    returning s.broadcast_id, hit.was, s.status as became
                )
                select jsonb_agg(jsonb_build_object('broadcast', m.broadcast_id, 'was', m.was, 'became', m.became, 'n', m.n)) into v_moves
                    from (select d.broadcast_id, d.was, d.became, count(*) as n from done d where d.was <> d.became group by 1, 2, 3) m;

                update whatsapp_broadcast_stats s set
                    queued = s.queued - m.queued, cancelled = s.cancelled - m.cancelled,
                    sent = s.sent + m.sent, failed = s.failed + m.failed, updated_at = now()
                from (
                    select x.broadcast,
                        coalesce(sum(x.n) filter (where x.was = 'queued'), 0) as queued,
                        coalesce(sum(x.n) filter (where x.was = 'cancelled'), 0) as cancelled,
                        coalesce(sum(x.n) filter (where x.became = 'sent'), 0) as sent,
                        coalesce(sum(x.n) filter (where x.became = 'failed'), 0) - coalesce(sum(x.n) filter (where x.was = 'failed'), 0) as failed
                    from jsonb_to_recordset(coalesce(v_moves, '[]'::jsonb)) as x (broadcast uuid, was text, became text, n integer)
                    group by x.broadcast
                ) m where s.broadcast_id = m.broadcast;

                -- what matched but was held by somebody else (what was written above matches no more)
                select jsonb_agg(o.id) into v_again
                    from jsonb_to_recordset(p_outcomes) as o (workspace uuid, number uuid, broadcast uuid, id uuid, at timestamptz, lease timestamptz, attempt integer, result text)
                    join whatsapp_broadcast_sends s on s.id = o.id and s.created_at = o.at
                    where s.broadcast_id = o.broadcast and s.workspace_id = o.workspace and s.number_id = o.number and s.attempts = o.attempt
                      and ((s.status = 'queued' and s.lease_until = o.lease)
                        or (s.status = 'cancelled' and o.result in ('sent', 'failed'))
                        or (s.status = 'failed' and o.result = 'sent' and s.error ->> 'code' in ('send-outcome-unknown', 'dispatch-lost')));

                return coalesce(v_again, '[]'::jsonb);
            end
            $$
            SQL);

        // hands back sends that were not begun: still queued, free for the next claim
        DB::statement(<<<'SQL'
            create or replace function whatsapp_dispatch_release(p_workspace uuid, p_number uuid, p_broadcast uuid, p_lease timestamptz, p_from timestamptz, p_to timestamptz, p_ids uuid[])
            returns integer
            language sql volatile security definer set search_path = pg_catalog, public, pg_temp
            as $$
                with mine as (
                    select s.id, s.created_at from whatsapp_broadcast_sends s
                    where s.id = any (p_ids) and s.created_at between p_from and p_to
                      and s.workspace_id = p_workspace and s.number_id = p_number and s.broadcast_id = p_broadcast
                      and s.status = 'queued' and s.lease_until = p_lease
                    for update skip locked
                ), freed as (
                    update whatsapp_broadcast_sends s set lease_until = null from mine
                    where s.id = mine.id and s.created_at = mine.created_at returning 1
                )
                select count(*)::integer from freed
            $$
            SQL);

        // the provider throttled the number (p_cool: nobody sends from it), or is failing (p_hold: campaigns wait); never shortens
        DB::statement(<<<'SQL'
            create or replace function whatsapp_dispatch_pause(p_workspace uuid, p_number uuid, p_cool integer, p_hold integer)
            returns void
            language sql volatile security definer set search_path = pg_catalog, public, pg_temp
            as $$
                update whatsapp_number_pace p set
                    cool_until = case when p_cool > 0 then greatest(p.cool_until, clock_timestamp() + make_interval(secs => least(p_cool, 600))) else p.cool_until end,
                    hold_until = case when p_hold > 0 then greatest(p.hold_until, clock_timestamp() + make_interval(secs => least(p_hold, 600))) else p.hold_until end,
                    updated_at = now()
                where p.number_id = p_number and p.workspace_id = p_workspace
            $$
            SQL);

        foreach (self::FUNCTIONS as $function) {
            DB::statement("revoke all on function {$function} from public");
        }

        // PostgreSQL lets everybody run a new function: a role of a Go service must not run the definer functions of others.
        // The app's role keeps every one it could run until now.
        $app = (string) config('database.connections.pgsql.role', 'trik_app');
        foreach ($app === '' ? [] : DB::select(
            "select p.oid::regprocedure::text as name from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and p.prosecdef"
            ." and (p.proacl is null or exists (select 1 from aclexplode(p.proacl) a where a.grantee = 0 and a.privilege_type = 'EXECUTE'))"
        ) as $open) {
            DB::statement("grant execute on function {$open->name} to \"{$app}\"");
            DB::statement("revoke all on function {$open->name} from public");
        }

        // several test databases migrate at once on one server: somebody else may be creating the role right now
        DB::statement(<<<'SQL'
            do $$ begin
                if not exists (select 1 from pg_roles where rolname = 'trik_dispatch') then
                    create role trik_dispatch nologin nosuperuser nocreatedb nocreaterole noinherit nobypassrls;
                end if;
            exception
                when duplicate_object or unique_violation then null;
                when insufficient_privilege then raise notice 'trik_dispatch: run infra/postgres/dispatch-role.sql';
            end $$
            SQL);
        $exists = DB::selectOne("select 1 as ok from pg_roles where rolname = 'trik_dispatch'") !== null;
        if ($exists) {
            foreach (self::FUNCTIONS as $function) {
                DB::statement("grant execute on function {$function} to trik_dispatch");
            }
            DB::statement('grant usage on schema public to trik_dispatch');
        }
    }

    public function down(): void
    {
        foreach (self::FUNCTIONS as $function) {
            DB::statement("drop function if exists {$function}");
        }
        Schema::dropIfExists('whatsapp_number_pace');
    }
};
