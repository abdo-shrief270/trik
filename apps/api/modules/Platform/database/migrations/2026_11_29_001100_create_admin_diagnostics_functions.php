<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "What happened?" for one workspace, without customer data (#421, ADR 0013 §4-5). SECURITY DEFINER functions owned
 * by the owner role, granted to the app role, called only from the Platform module behind `platform.*` permissions.
 *
 *  - admin_workspace_timeline: milestones (created, numbers, stores, first order and confirmation), problems grouped
 *    by day (send failures by Meta code, confirmation failures, store webhook errors), team events from the workspace
 *    audit log and staff actions from the platform audit log. Actions and ids only: never the audit `data`.
 *  - admin_number_sends: recent sends of one number: status, type, template name, Meta error code, and the recipient
 *    masked (+2010•• ••• 678). Never the text.
 *  - admin_store_problems: one store's recent deliveries that failed, were skipped or are stuck (topic, outcome,
 *    attempts, the error cut to 200 characters). Never the payload.
 *  - admin_confirmation_problems: recent confirmation runs that failed or escalated (status, outcome, counts, order id).
 *
 * Each checks that the number or store belongs to the workspace asked about.
 */
return new class extends Migration
{
    private const array FUNCTIONS = [
        'admin_workspace_timeline(uuid)',
        'admin_number_sends(uuid, uuid, integer)',
        'admin_store_problems(uuid, uuid, integer)',
        'admin_confirmation_problems(uuid, integer)',
    ];

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function admin_workspace_timeline(p_ws uuid)
            returns table (at timestamptz, kind text, detail jsonb)
            language sql stable security definer set search_path = pg_catalog, public as $$
              select * from (
                select (w.created_at at time zone 'UTC') as at, 'workspace.created'::text as kind, '{}'::jsonb as detail from workspaces w where w.id = p_ws
                union all
                select (u.created_at at time zone 'UTC'), 'owner.signed_up', jsonb_build_object('user_id', u.id)
                  from workspaces_members m join users u on u.id = m.user_id where m.workspace_id = p_ws and m.role = 'owner'
                union all
                select n.created_at, 'number.connected', jsonb_build_object('number_id', n.id, 'provider', n.provider, 'display_phone_number', n.display_phone_number)
                  from whatsapp_numbers n where n.workspace_id = p_ws
                union all
                select n.updated_at, 'number.disconnected', jsonb_build_object('number_id', n.id, 'display_phone_number', n.display_phone_number)
                  from whatsapp_numbers n where n.workspace_id = p_ws and n.status = 'disconnected' and n.updated_at is not null
                union all
                select s.installed_at, 'store.connected', jsonb_build_object('store_id', s.id, 'platform', s.platform, 'shop_domain', s.shop_domain)
                  from commerce_stores s where s.workspace_id = p_ws and s.installed_at is not null
                union all
                select s.uninstalled_at, 'store.uninstalled', jsonb_build_object('store_id', s.id, 'platform', s.platform, 'shop_domain', s.shop_domain)
                  from commerce_stores s where s.workspace_id = p_ws and s.uninstalled_at is not null
                union all
                select (s.backfill->>'finished_at')::timestamptz, 'store.backfill', jsonb_build_object('store_id', s.id, 'status', s.backfill->>'status', 'count', s.backfill->'count')
                  from commerce_stores s where s.workspace_id = p_ws and s.backfill ? 'finished_at' and s.backfill->>'finished_at' ~ '^\d{4}-'
                union all
                select min(o.placed_at), 'order.first', jsonb_build_object('source', (array_agg(o.source order by o.placed_at))[1])
                  from orders_orders o where o.workspace_id = p_ws having count(*) > 0
                union all
                select min(r.resolved_at), 'confirmation.first', '{}'::jsonb
                  from confirmation_runs r where r.workspace_id = p_ws and r.outcome = 'confirmed' having count(*) > 0
                union all
                select max(r.created_at), 'confirmation.failed', jsonb_build_object('count', count(*), 'outcome', r.outcome)
                  from confirmation_runs r where r.workspace_id = p_ws and r.status = 'failed' and r.created_at >= now() - interval '30 days'
                  group by (r.created_at at time zone 'Africa/Cairo')::date, r.outcome
                union all
                select max(m.created_at), 'messages.failed', jsonb_build_object('count', count(*), 'code', coalesce(m.error->>'code', 'unknown'))
                  from whatsapp_messages m where m.workspace_id = p_ws and m.direction = 'out' and m.status = 'failed' and m.created_at >= now() - interval '30 days'
                  group by (m.created_at at time zone 'Africa/Cairo')::date, coalesce(m.error->>'code', 'unknown')
                union all
                select max(e.created_at), 'store.problems', jsonb_build_object('store_id', e.store_id, 'count', count(*))
                  from commerce_webhook_events e where e.workspace_id = p_ws and (e.last_error is not null or e.outcome like 'skipped%') and e.created_at >= now() - interval '30 days'
                  group by (e.created_at at time zone 'Africa/Cairo')::date, e.store_id
                union all
                select a.created_at, 'team.' || a.action, jsonb_build_object('actor_id', a.actor_id, 'subject_user_id', a.subject_user_id)
                  from workspaces_audit_events a where a.workspace_id = p_ws and a.action <> 'workspace.created' -- already a milestone
                union all
                select p.at, 'staff.' || p.action, jsonb_build_object('actor', p.actor, 'reason', p.reason)
                  from platform_audit_events p where p.workspace_id = p_ws and p.action <> 'request'
              ) t where t.at is not null
              order by t.at desc limit 300
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin_number_sends(p_ws uuid, p_number uuid, p_limit integer)
            returns jsonb language sql stable security definer set search_path = pg_catalog, public as $$
              select coalesce(jsonb_agg(x order by x->>'at' desc), '[]'::jsonb) from (
                select jsonb_build_object(
                  'at', m.created_at, 'status', m.status, 'type', m.type, 'template', m.body->'template'->>'name',
                  'error_code', m.error->>'code', 'attempts', m.attempts,
                  'recipient', case when length(m.contact_phone) > 7
                    then '+' || left(m.contact_phone, 4) || '•• ••• ' || right(m.contact_phone, 3) else '•••' end
                ) as x
                from whatsapp_messages m
                where m.number_id = p_number and m.workspace_id = p_ws and m.direction = 'out'
                order by m.created_at desc limit greatest(1, least(p_limit, 100))
              ) s
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin_store_problems(p_ws uuid, p_store uuid, p_limit integer)
            returns jsonb language sql stable security definer set search_path = pg_catalog, public as $$
              select coalesce(jsonb_agg(x order by x->>'at' desc), '[]'::jsonb) from (
                select jsonb_build_object(
                  'at', e.created_at, 'topic', e.topic, 'outcome', e.outcome, 'attempts', e.attempts,
                  'processed_at', e.processed_at, 'error', left(e.last_error, 200),
                  'stuck', e.processed_at is null and e.created_at < now() - interval '5 minutes'
                ) as x
                from commerce_webhook_events e
                where e.store_id = p_store and e.workspace_id = p_ws
                  and (e.last_error is not null or e.outcome like 'skipped%' or (e.processed_at is null and e.created_at < now() - interval '5 minutes'))
                order by e.created_at desc limit greatest(1, least(p_limit, 100))
              ) s
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin_confirmation_problems(p_ws uuid, p_limit integer)
            returns jsonb language sql stable security definer set search_path = pg_catalog, public as $$
              select coalesce(jsonb_agg(x order by x->>'at' desc), '[]'::jsonb) from (
                select jsonb_build_object(
                  'at', r.created_at, 'order_id', r.order_id, 'status', r.status, 'outcome', r.outcome,
                  'messages_sent', r.messages_sent, 'reminders_sent', r.reminders_sent, 'resolved_at', r.resolved_at
                ) as x
                from confirmation_runs r
                where r.workspace_id = p_ws and r.status in ('failed', 'escalated') and r.created_at >= now() - interval '30 days'
                order by r.created_at desc limit greatest(1, least(p_limit, 100))
              ) s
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
