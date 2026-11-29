<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Metadata-only reads across workspaces for Trik HQ (ADR 0013 §4; #419, #420). SECURITY DEFINER functions owned by
 * the owner role (which row-level security doesn't restrict), granted to the app role, called only from the Platform
 * module behind `platform.*` permissions. They return counts, statuses, timestamps and ids: never message bodies,
 * customer names, phones or addresses. System Lab (sandbox) workspaces and lab numbers are left out of every figure.
 * Days are Cairo days.
 */
return new class extends Migration
{
    private const array FUNCTIONS = [
        'admin_overview(integer)',
        'admin_workspace_metrics(uuid[])',
        'admin_workspace_detail(uuid)',
        'admin_workspaces_by_number(text)',
    ];

    public function up(): void
    {
        // The platform at a glance: sign-ups, activity, connections, orders, confirmations, messages
        DB::statement(<<<'SQL'
            create or replace function admin_overview(p_days integer)
            returns jsonb language sql stable security definer set search_path = pg_catalog, public as $$
              with real_ws as (select id from workspaces where not sandbox),
              since as (select now() - make_interval(days => greatest(1, least(p_days, 90))) as t)
              select jsonb_build_object(
                'days', greatest(1, least(p_days, 90)),
                'signups', (
                  select coalesce(jsonb_agg(jsonb_build_object('day', d, 'count', n) order by d), '[]'::jsonb) from (
                    select ((u.created_at at time zone 'UTC') at time zone 'Africa/Cairo')::date as d, count(*) as n
                    from users u, since where (u.created_at at time zone 'UTC') >= since.t group by 1) s),
                'orders', (
                  select coalesce(jsonb_agg(jsonb_build_object('day', d, 'count', n, 'cod', cod) order by d), '[]'::jsonb) from (
                    select (o.placed_at at time zone 'Africa/Cairo')::date as d, count(*) as n, count(*) filter (where o.payment_method = 'cod') as cod
                    from orders_orders o join real_ws w on w.id = o.workspace_id, since where o.placed_at >= since.t group by 1) s),
                'confirmations', (
                  select coalesce(jsonb_agg(jsonb_build_object('day', d, 'confirmed', c, 'cancelled', x, 'escalated', e) order by d), '[]'::jsonb) from (
                    select (r.resolved_at at time zone 'Africa/Cairo')::date as d,
                           count(*) filter (where r.outcome = 'confirmed') as c,
                           count(*) filter (where r.outcome = 'cancelled') as x,
                           count(*) filter (where r.status = 'escalated') as e
                    from confirmation_runs r join real_ws w on w.id = r.workspace_id, since
                    where r.resolved_at >= since.t group by 1) s),
                'workspaces', (select count(*) from real_ws),
                'active_7d', (select count(distinct o.workspace_id) from orders_orders o join real_ws w on w.id = o.workspace_id where o.created_at >= now() - interval '7 days'),
                'active_30d', (select count(distinct o.workspace_id) from orders_orders o join real_ws w on w.id = o.workspace_id where o.created_at >= now() - interval '30 days'),
                'numbers_active', (select count(*) from whatsapp_numbers n join real_ws w on w.id = n.workspace_id where n.status = 'active' and n.provider <> 'lab'),
                'stores_active', (select count(*) from commerce_stores s join real_ws w on w.id = s.workspace_id where s.status = 'active'),
                'messages_24h', (
                  select jsonb_build_object(
                    'sent', count(*) filter (where m.direction = 'out'),
                    'received', count(*) filter (where m.direction = 'in'),
                    'failed', count(*) filter (where m.direction = 'out' and m.status = 'failed'))
                  from whatsapp_messages m join real_ws w on w.id = m.workspace_id
                  where m.created_at >= now() - interval '24 hours'),
                'failure_codes_24h', (
                  select coalesce(jsonb_agg(jsonb_build_object('code', code, 'count', n) order by n desc), '[]'::jsonb) from (
                    select coalesce(m.error->>'code', 'unknown') as code, count(*) as n
                    from whatsapp_messages m join real_ws w on w.id = m.workspace_id
                    where m.created_at >= now() - interval '24 hours' and m.direction = 'out' and m.status = 'failed'
                    group by 1 order by 2 desc limit 5) s)
              )
            $$
            SQL);

        // What the workspace list shows per row (one call for a page of workspaces)
        DB::statement(<<<'SQL'
            create or replace function admin_workspace_metrics(p_ids uuid[])
            returns table (workspace_id uuid, numbers_active integer, stores_active integer, orders_30d integer, last_order_at timestamptz, last_message_at timestamptz)
            language sql stable security definer set search_path = pg_catalog, public as $$
              select w.id,
                (select count(*)::int from whatsapp_numbers n where n.workspace_id = w.id and n.status = 'active'),
                (select count(*)::int from commerce_stores s where s.workspace_id = w.id and s.status = 'active'),
                (select count(*)::int from orders_orders o where o.workspace_id = w.id and o.placed_at >= now() - interval '30 days'),
                (select max(o.placed_at) from orders_orders o where o.workspace_id = w.id),
                (select max(lm.at) from whatsapp_numbers n
                   cross join lateral (select m.created_at as at from whatsapp_messages m where m.number_id = n.id order by m.created_at desc limit 1) lm
                   where n.workspace_id = w.id)
              from workspaces w where w.id = any(p_ids)
            $$
            SQL);

        // One workspace's operational picture: numbers, stores, orders, confirmations, inbox (metadata only)
        DB::statement(<<<'SQL'
            create or replace function admin_workspace_detail(p_ws uuid)
            returns jsonb language sql stable security definer set search_path = pg_catalog, public as $$
              select jsonb_build_object(
                'numbers', (
                  select coalesce(jsonb_agg(jsonb_build_object(
                    'id', n.id, 'provider', n.provider, 'status', n.status, 'display_phone_number', n.display_phone_number,
                    'verified_name', n.verified_name, 'connected_at', n.created_at,
                    'last_message_at', (select m.created_at from whatsapp_messages m where m.number_id = n.id order by m.created_at desc limit 1),
                    'last_webhook_at', (select e.created_at from whatsapp_webhook_events e where e.number_id = n.id order by e.created_at desc limit 1),
                    'sent_24h', (select count(*) from whatsapp_messages m where m.number_id = n.id and m.direction = 'out' and m.created_at >= now() - interval '24 hours'),
                    'failed_24h', (select count(*) from whatsapp_messages m where m.number_id = n.id and m.direction = 'out' and m.status = 'failed' and m.created_at >= now() - interval '24 hours'),
                    'failure_codes_24h', (select coalesce(jsonb_object_agg(code, c), '{}'::jsonb) from (
                        select coalesce(m.error->>'code', 'unknown') as code, count(*) as c from whatsapp_messages m
                        where m.number_id = n.id and m.direction = 'out' and m.status = 'failed' and m.created_at >= now() - interval '24 hours'
                        group by 1 order by 2 desc limit 5) f),
                    'webhook_backlog', (select count(*) from whatsapp_webhook_events e where e.number_id = n.id and e.processed_at is null)
                  ) order by n.created_at), '[]'::jsonb)
                  from whatsapp_numbers n where n.workspace_id = p_ws),
                'stores', (
                  select coalesce(jsonb_agg(jsonb_build_object(
                    'id', s.id, 'platform', s.platform, 'shop_domain', s.shop_domain, 'name', s.name, 'status', s.status,
                    'installed_at', s.installed_at, 'uninstalled_at', s.uninstalled_at, 'last_webhook_at', s.last_webhook_at,
                    'backfill_status', s.backfill->>'status',
                    'webhook_backlog', (select count(*) from commerce_webhook_events e where e.store_id = s.id and e.processed_at is null),
                    'skipped_7d', (select count(*) from commerce_webhook_events e where e.store_id = s.id and e.outcome like 'skipped%' and e.created_at >= now() - interval '7 days'),
                    'errors_7d', (select count(*) from commerce_webhook_events e where e.store_id = s.id and e.last_error is not null and e.created_at >= now() - interval '7 days')
                  ) order by s.created_at), '[]'::jsonb)
                  from commerce_stores s where s.workspace_id = p_ws),
                'orders', (
                  select jsonb_build_object(
                    'total', count(*),
                    'last_30d', count(*) filter (where o.placed_at >= now() - interval '30 days'),
                    'cod_30d', count(*) filter (where o.placed_at >= now() - interval '30 days' and o.payment_method = 'cod'),
                    'last_at', max(o.placed_at),
                    'by_status', (select coalesce(jsonb_object_agg(status, c), '{}'::jsonb) from (
                        select o2.status, count(*) as c from orders_orders o2 where o2.workspace_id = p_ws group by 1) b))
                  from orders_orders o where o.workspace_id = p_ws),
                'confirmations_30d', (
                  select coalesce(jsonb_object_agg(k, c), '{}'::jsonb) from (
                    select coalesce(r.outcome, r.status) as k, count(*) as c from confirmation_runs r
                    where r.workspace_id = p_ws and r.created_at >= now() - interval '30 days' group by 1) x),
                'confirmation', (
                  select jsonb_build_object('enabled', cs.enabled, 'template_name', cs.template_name, 'number_id', cs.number_id)
                  from confirmation_settings cs where cs.workspace_id = p_ws),
                'inbox', (
                  select jsonb_build_object('open', count(*) filter (where c.status = 'open'), 'total', count(*), 'last_message_at', max(c.last_message_at))
                  from inbox_conversations c where c.workspace_id = p_ws)
              )
            $$
            SQL);

        // Find workspaces by (part of) a WhatsApp number's digits: ids only
        DB::statement(<<<'SQL'
            create or replace function admin_workspaces_by_number(p_digits text)
            returns table (workspace_id uuid) language sql stable security definer set search_path = pg_catalog, public as $$
              select distinct n.workspace_id from whatsapp_numbers n
              where length(p_digits) >= 4 and regexp_replace(coalesce(n.display_phone_number, ''), '[^0-9]', '', 'g') like '%' || p_digits || '%'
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
    }
};
