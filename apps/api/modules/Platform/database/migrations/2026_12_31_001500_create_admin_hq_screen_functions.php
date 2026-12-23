<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reads the refreshed Trik HQ screens need (ui-refresh API-HQ). Like the other admin_* functions (ADR 0013 §4):
 * SECURITY DEFINER, owned by the owner role, search_path pinned, granted to the app role, called only from the Platform
 * module behind `platform.*` permissions (executable by the app role like the earlier admin_* functions). Counts, states, timestamps and ids: never message text, customer names,
 * phones or addresses. Each runs on the database that holds the data (ADR 0015): the workspace's shard.
 *
 * - admin_workspace_signals(ids): per workspace, its plan and subscription state, numbers by WhatsApp quality and the
 *   last activity: the workspace list's plan, state, last active and "needs a look" columns.
 * - admin_deletion_impact(ws): what deleting a workspace removes, counted before an owner approves it.
 * - admin_number_health(): the provider's state of every connected number (quality, tier, account and name status,
 *   when it was last checked), lab workspaces and lab numbers left out. The health error is cut to 200 characters.
 */
return new class extends Migration
{
    private const array FUNCTIONS = [
        'admin_workspace_signals(uuid[])',
        'admin_deletion_impact(uuid)',
        'admin_number_health(integer)',
    ];

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function admin_workspace_signals(p_ids uuid[])
            returns table (
                workspace_id uuid, plan varchar, plan_name varchar, subscription_status varchar, trial_ends_at timestamptz,
                past_due_since timestamptz, numbers_active integer, numbers_low_quality integer, orders_total integer,
                last_order_at timestamptz, last_message_at timestamptz
            )
            language sql stable security definer set search_path = pg_catalog, public as $$
              select w.id, s.plan, (s.terms->>'name_en')::varchar, s.status, s.trial_ends_at, s.past_due_since,
                (select count(*)::int from whatsapp_numbers n where n.workspace_id = w.id and n.status = 'active'),
                (select count(*)::int from whatsapp_numbers n where n.workspace_id = w.id and n.status = 'active'
                   and upper(coalesce(n.quality_rating, '')) in ('RED', 'YELLOW', 'LOW', 'MEDIUM')),
                (select count(*)::int from (select 1 from orders_orders o where o.workspace_id = w.id limit 1) x),
                (select max(o.placed_at) from orders_orders o where o.workspace_id = w.id),
                (select max(lm.at) from whatsapp_numbers n
                   cross join lateral (select m.created_at as at from whatsapp_messages m where m.number_id = n.id order by m.created_at desc limit 1) lm
                   where n.workspace_id = w.id)
              from workspaces w
              left join billing_subscriptions s on s.workspace_id = w.id
              where w.id = any(p_ids)
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin_deletion_impact(p_ws uuid)
            returns jsonb language sql stable security definer set search_path = pg_catalog, public as $$
              select jsonb_build_object(
                'conversations', (select count(*) from inbox_conversations c where c.workspace_id = p_ws),
                'orders', (select count(*) from orders_orders o where o.workspace_id = p_ws),
                'contacts', (select count(*) from contacts_contacts c where c.workspace_id = p_ws),
                'numbers', (select count(*) from whatsapp_numbers n where n.workspace_id = p_ws and n.status <> 'disconnected'),
                'stores', (select count(*) from commerce_stores s where s.workspace_id = p_ws and s.status = 'active'),
                'invoices', (select count(*) from billing_invoices i where i.workspace_id = p_ws),
                'open_invoices', (select count(*) from billing_invoices i where i.workspace_id = p_ws and i.status = 'open')
              )
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin_number_health(p_limit integer)
            returns table (
                number_id uuid, workspace_id uuid, provider varchar, display_phone_number varchar, label varchar,
                quality_rating varchar, messaging_tier varchar, throughput_level varchar, name_status varchar,
                account_status varchar, health_checked_at timestamptz, health_error varchar
            )
            language sql stable security definer set search_path = pg_catalog, public as $$
              select n.id, n.workspace_id, n.provider, n.display_phone_number, n.label, n.quality_rating, n.messaging_tier,
                n.throughput_level, n.name_status, n.account_status, n.health_checked_at, left(n.health_error, 200)::varchar
              from whatsapp_numbers n join workspaces w on w.id = n.workspace_id
              where n.status = 'active' and n.provider <> 'lab' and not w.sandbox
              order by case upper(coalesce(n.quality_rating, '')) when 'RED' then 0 when 'LOW' then 0 when 'YELLOW' then 1 when 'MEDIUM' then 1 else 2 end,
                n.health_error is null, n.created_at
              limit greatest(1, least(p_limit, 1000))
            $$
            SQL);
    }

    public function down(): void
    {
        foreach (self::FUNCTIONS as $fn) {
            DB::statement("drop function if exists {$fn}");
        }
    }
};
