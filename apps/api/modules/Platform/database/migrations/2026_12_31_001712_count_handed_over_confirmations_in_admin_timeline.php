<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Trik HQ's workspace timeline: a confirmation that could not be sent no longer ends as `failed`, it goes to a person
 * (`escalated`, with the reason), so the day's "confirmation failed" line counts both. The function's other parts are as
 * 2026_11_29_001100 made them; replacing it takes no table lock and keeps its grants, and v1.7.0 works with either.
 */
return new class extends Migration
{
    private const string FAILED = "r.status = 'failed'";

    private const string FAILED_OR_HANDED_OVER = "(r.status = 'failed' or (r.status = 'escalated' and r.outcome in ('no_number', 'send_failed', 'not_on_whatsapp')))";

    public function up(): void
    {
        DB::statement(self::timeline(self::FAILED_OR_HANDED_OVER));
    }

    public function down(): void
    {
        DB::statement(self::timeline(self::FAILED));
    }

    private static function timeline(string $failed): string
    {
        return <<<SQL
            create or replace function admin_workspace_timeline(p_ws uuid)
            returns table (at timestamptz, kind text, detail jsonb)
            language sql stable security definer set search_path = pg_catalog, public as \$\$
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
                  from commerce_stores s where s.workspace_id = p_ws and s.backfill ? 'finished_at' and s.backfill->>'finished_at' ~ '^\\d{4}-'
                union all
                select min(o.placed_at), 'order.first', jsonb_build_object('source', (array_agg(o.source order by o.placed_at))[1])
                  from orders_orders o where o.workspace_id = p_ws having count(*) > 0
                union all
                select min(r.resolved_at), 'confirmation.first', '{}'::jsonb
                  from confirmation_runs r where r.workspace_id = p_ws and r.outcome = 'confirmed' having count(*) > 0
                union all
                select max(r.created_at), 'confirmation.failed', jsonb_build_object('count', count(*), 'outcome', r.outcome)
                  from confirmation_runs r where r.workspace_id = p_ws and {$failed} and r.created_at >= now() - interval '30 days'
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
            \$\$
            SQL;
    }
};
