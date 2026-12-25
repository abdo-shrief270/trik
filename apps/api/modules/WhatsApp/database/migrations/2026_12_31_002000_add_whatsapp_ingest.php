<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The receiving side of the Go services (ADR 0017): what `message-writer` may do in the database.
 *
 *  - trik_ingest: its role. No right on any table; it may call the functions granted to it and nothing else. On a server
 *    where migrations can't create roles (production) the owner makes it first: infra/postgres/roles.sql on a new server,
 *    docs/runbooks/database-roles.md on an existing one. Without it nothing changes here: Laravel receives, as before.
 *  - whatsapp_ingest_store(): stores deliveries of many workspaces in one statement. Each row names its workspace and its
 *    number, and is kept only if the number is that workspace's, connected, and receives through Trik's own Meta app
 *    (the rule of whatsapp_webhook_route_trik_app). (id, created_at) come from the intake, so a second try stores nothing. It
 *    tells `whatsapp:wake` which workspaces got something, when the transaction commits.
 *  - whatsapp_ingest_waiting(): workspaces with deliveries to drain, for `whatsapp:wake` when it starts. Ids only.
 *  - whatsapp_webhook_events.only_statuses: a delivery with nothing but statuses, so that a drain can take customers' own
 *    messages first. Laravel's path leaves it false. A constant default: no table is rewritten.
 *
 *  - pg_temp comes last in the search path of what trik_ingest may call. Left out, PostgreSQL looks there first: a role that
 *    may make temporary tables could put its own `whatsapp_numbers` before the real one, and code in it would run as the owner.
 *
 *  - five of Trik HQ's functions could be called by every role (nobody had taken PUBLIC's right away), so by trik_ingest
 *    too. Only the app's role keeps it.
 *
 * Additive: the release before this one neither reads nor writes any of it.
 */
return new class extends Migration
{
    private const string STORE = 'whatsapp_ingest_store(uuid[], uuid[], uuid[], timestamptz[], text[], boolean)';

    private const array INGEST = [self::STORE, 'whatsapp_webhook_route_trik_app(varchar)', 'whatsapp_webhook_route_trik_waba(varchar)'];

    private const array HQ = ['admin_workspace_signals(uuid[])', 'admin_deletion_impact(uuid)', 'admin_number_health(integer)', 'admin_plan_subscribers()', 'admin_coupon_uses(integer)'];

    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table whatsapp_webhook_events add column if not exists only_statuses boolean not null default false');

        DB::statement(<<<'SQL'
            create or replace function whatsapp_ingest_store(p_ids uuid[], p_workspaces uuid[], p_numbers uuid[], p_received timestamptz[], p_payloads text[], p_only_statuses boolean)
            returns text[]
            language plpgsql volatile security definer set search_path = pg_catalog, public, pg_temp
            as $$
            declare
                v_outcomes text[];
                v_wake uuid[];
            begin
                with given as (
                    select * from unnest(p_ids, p_workspaces, p_numbers, p_received, p_payloads) with ordinality
                        as g (id, workspace_id, number_id, received_at, payload, place)
                ), owned as materialized (
                    select g.* from given g
                    join whatsapp_numbers n on n.id = g.number_id and n.workspace_id = g.workspace_id
                    where n.provider = 'meta_cloud' and n.status = 'active' and (n.meta_app_id is null or n.own_app_verified_at is null)
                      -- received before the number was here (it waited for the database): it was somebody else's
                      and (n.created_at is null or n.created_at <= g.received_at + interval '1 minute')
                ), stored as (
                    insert into whatsapp_webhook_events (id, workspace_id, number_id, provider, payload, created_at, only_statuses)
                    select o.id, o.workspace_id, o.number_id, 'meta_cloud', o.payload::jsonb, o.received_at, p_only_statuses from owned o order by o.place
                    on conflict (id, created_at) do nothing
                    returning id, created_at, workspace_id
                )
                select array_agg(case when s.id is not null then 'stored' when o.id is not null then 'repeated' else 'refused' end order by g.place),
                       array_agg(distinct s.workspace_id) filter (where s.id is not null)
                into v_outcomes, v_wake
                from given g
                left join owned o on o.place = g.place
                left join stored s on s.id = g.id and s.created_at = g.received_at and s.workspace_id = g.workspace_id;

                perform pg_notify('whatsapp_webhooks', w::text) from unnest(v_wake) w;

                return v_outcomes;
            end
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function whatsapp_ingest_waiting()
            returns setof uuid
            language sql stable security definer set search_path = pg_catalog, public, pg_temp
            as $$
                select distinct e.workspace_id from whatsapp_webhook_events e
                where e.processed_at is null and e.attempts < 5 and e.created_at > now() - interval '7 days'
            $$
            SQL);

        DB::statement('revoke all on function '.self::STORE.' from public');
        $app = (string) config('database.connections.pgsql.role', 'trik_app');
        foreach (['whatsapp_ingest_waiting()', ...self::HQ] as $function) {
            if ($app !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $app) === 1) {
                DB::statement("grant execute on function {$function} to \"{$app}\"");
                DB::statement("revoke all on function {$function} from public");
            }
        }

        $this->role();
        foreach (self::INGEST as $function) {
            DB::statement("alter function {$function} set search_path = pg_catalog, public, pg_temp");
            DB::statement("do \$\$ begin if exists (select 1 from pg_roles where rolname = 'trik_ingest') then grant execute on function {$function} to trik_ingest; end if; end \$\$");
        }
    }

    /** Development and CI, where migrations run as a superuser: without a login, tests give it one. */
    private function role(): void
    {
        DB::statement(<<<'SQL'
            do $$ begin
                if not exists (select 1 from pg_roles where rolname = 'trik_ingest')
                   and exists (select 1 from pg_roles where rolname = current_user and (rolsuper or rolcreaterole)) then
                    create role trik_ingest nologin noinherit nosuperuser nocreatedb nocreaterole nobypassrls;
                end if;
            exception when duplicate_object or unique_violation then null; -- another database's migration made it at the same moment
            end $$
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop function if exists '.self::STORE);
        DB::statement('drop function if exists whatsapp_ingest_waiting()');
        DB::statement('alter table whatsapp_webhook_events drop column if exists only_statuses');
        // the routing functions and the role stay: the role belongs to the server, not to this database
        DB::statement("do \$\$ begin if exists (select 1 from pg_roles where rolname = 'trik_ingest') then revoke execute on function whatsapp_webhook_route_trik_app(varchar), whatsapp_webhook_route_trik_waba(varchar) from trik_ingest; end if; end \$\$");
    }
};
