<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use stdClass;

/**
 * Figures for Trik HQ's plans and coupons screens (ui-refresh H15, H16), from the definer functions of
 * 2026_12_31_001550: subscriptions per plan and the monthly revenue before codes (every shard, added up), and the
 * latest coupon uses (the catalog), with the staff member who applied one from HQ (null: the seller at checkout). Lab workspaces are left out. Amounts in minor units, per currency.
 */
final class BillingStats
{
    public const array STATUSES = ['trialing', 'active', 'past_due', 'cancelled', 'expired'];

    public function __construct(private readonly ShardRouter $router) {}

    /**
     * @return array<string, array{subscriptions: array<string, int>, monthly_revenue: array<string, int>}> plan key => figures
     */
    public function plans(): array
    {
        $out = [];
        foreach ($this->router->all(fn (Connection $db): array => $db->select('select * from admin_plan_subscribers()')) as $r) {
            /** @var stdClass $r */
            $plan = (string) $r->plan;
            $out[$plan] ??= ['subscriptions' => array_fill_keys(self::STATUSES, 0), 'monthly_revenue' => []];
            $status = (string) $r->status;
            $out[$plan]['subscriptions'][$status] = ($out[$plan]['subscriptions'][$status] ?? 0) + (int) $r->subscriptions;
            if ((int) $r->monthly_revenue > 0) {
                $currency = (string) $r->currency;
                $out[$plan]['monthly_revenue'][$currency] = ($out[$plan]['monthly_revenue'][$currency] ?? 0) + (int) $r->monthly_revenue;
            }
        }

        foreach ($out as &$figures) {
            ksort($figures['monthly_revenue']); // a stable order: by currency code
        }
        unset($figures);

        return $out;
    }

    /**
     * The latest coupon uses, newest first: when, which code, which workspace.
     *
     * @return list<array{redeemed_at: string, coupon_id: string, code: string|null, workspace_id: string, workspace_name: string|null, applied_by_staff: string|null}>
     */
    public function couponUses(int $limit = 20): array
    {
        /** @var list<stdClass> $rows */
        $rows = Catalog::select('select * from admin_coupon_uses(?)', [$limit]);
        $codes = Catalog::table('billing_coupons')->whereIn('id', array_values(array_unique(array_map(fn (stdClass $r): string => (string) $r->coupon_id, $rows))))->pluck('code', 'id');
        $workspaceIds = array_values(array_unique(array_map(fn (stdClass $r): string => (string) $r->workspace_id, $rows)));
        $names = Catalog::table('workspaces')->whereIn('id', $workspaceIds)->pluck('name', 'id');
        // applied by staff from the workspace's Billing tab (audited as billing.coupon_applied), else by the seller
        $byStaff = [];
        foreach (Catalog::table('platform_audit_events')->where('action', 'billing.coupon_applied')->whereIn('workspace_id', $workspaceIds)->get(['workspace_id', 'actor', 'data']) as $a) {
            $code = (array) json_decode((string) $a->data, true);
            $byStaff[$a->workspace_id.'|'.(is_string($code['code'] ?? null) ? $code['code'] : '')] = (string) $a->actor;
        }

        return array_values(array_map(fn (stdClass $r): array => [
            'redeemed_at' => Carbon::parse((string) $r->redeemed_at)->utc()->toIso8601String(),
            'coupon_id' => (string) $r->coupon_id,
            'code' => isset($codes[(string) $r->coupon_id]) ? (string) $codes[(string) $r->coupon_id] : null,
            'workspace_id' => (string) $r->workspace_id,
            'workspace_name' => isset($names[(string) $r->workspace_id]) ? (string) $names[(string) $r->workspace_id] : null,
            'applied_by_staff' => $byStaff[$r->workspace_id.'|'.($codes[(string) $r->coupon_id] ?? '')] ?? null,
        ], $rows));
    }
}
