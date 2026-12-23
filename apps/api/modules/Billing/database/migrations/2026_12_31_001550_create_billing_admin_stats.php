<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Figures for Trik HQ's plans and coupons screens (ui-refresh H15, H16). SECURITY DEFINER functions (owner role, the
 * search_path pinned) like the admin_* functions, called only behind `platform.plans.manage` / `platform.billing.manage`.
 * Counts, amounts and ids only. Lab workspaces are left out.
 *
 * - admin_plan_subscribers(): per plan, subscription status and currency, how many subscriptions and the monthly
 *   revenue before codes, in minor units: the plan's monthly price from the subscription's own terms, a yearly one at
 *   its discounted twelfth. On every shard (subscriptions live with their workspace); HQ adds them up.
 * - admin_coupon_uses(limit): the latest redemptions (coupon, workspace, when), newest first. On the catalog, where
 *   redemptions live (row-level security there keeps the app role to one workspace).
 */
return new class extends Migration
{
    private const array FUNCTIONS = [
        'admin_plan_subscribers()',
        'admin_coupon_uses(integer)',
    ];

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function admin_plan_subscribers()
            returns table (plan varchar, status varchar, currency varchar, subscriptions integer, monthly_revenue bigint)
            language sql stable security definer set search_path = pg_catalog, public as $$
              select s.plan, s.status, s.currency::varchar, count(*)::int,
                coalesce(sum(case
                  when s.status not in ('active', 'past_due') then 0
                  when s.interval = 'year' then coalesce((s.terms->>'monthly_price')::bigint, 0) * (100 - coalesce((s.terms->>'annual_discount_percent')::int, 0)) / 100
                  else coalesce((s.terms->>'monthly_price')::bigint, 0) end), 0)::bigint
              from billing_subscriptions s join workspaces w on w.id = s.workspace_id
              where not w.sandbox
              group by s.plan, s.status, s.currency
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin_coupon_uses(p_limit integer)
            returns table (coupon_id uuid, workspace_id uuid, redeemed_at timestamptz)
            language sql stable security definer set search_path = pg_catalog, public as $$
              select r.coupon_id, r.workspace_id, r.redeemed_at from billing_coupon_redemptions r
              order by r.redeemed_at desc, r.id desc limit greatest(1, least(p_limit, 100))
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
