<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Profit reports (#223) read from the daily rollups (profit_daily), never from the orders: a year of a 1M-order
 * workspace is at most 366 rows per key, read through the primary key (workspace, dimension, day, key). Amounts are in
 * the workspace's currency (minor units); `estimated_orders` counts orders still open or with a cost not entered.
 */
final class ProfitReport
{
    public const array GROUPS = ['day', 'product', 'campaign', 'courier', 'governorate', 'source', 'agent'];

    private const string SUMS = 'sum(orders)::bigint as orders, sum(delivered)::bigint as delivered, sum(refused)::bigint as refused,
        sum(cancelled)::bigint as cancelled, sum(open)::bigint as open, sum(estimated)::bigint as estimated, sum(units)::bigint as units,
        sum(revenue)::bigint as revenue, sum(product_cost)::bigint as product_cost, sum(shipping_cost)::bigint as shipping_cost,
        sum(return_cost)::bigint as return_cost, sum(cod_fee)::bigint as cod_fee, sum(payment_fee)::bigint as payment_fee,
        sum(message_cost)::bigint as message_cost, sum(ad_cost)::bigint as ad_cost, sum(unallocated_cost)::bigint as unallocated_cost,
        sum(profit)::bigint as profit, max(refreshed_at) as refreshed_at';

    /**
     * @param  string  $by  one of GROUPS
     * @return array{totals: array<string, mixed>, groups: list<array<string, mixed>>, refreshed_at: string|null}
     */
    public function report(string $workspaceId, string $fromDay, string $toDay, string $by): array
    {
        if (! in_array($by, self::GROUPS, true)) {
            throw new \InvalidArgumentException('Unknown grouping.');
        }
        $totals = DB::selectOne(
            'select '.self::SUMS." from profit_daily where workspace_id = ?::uuid and dimension = 'all' and day between ?::date and ?::date",
            [$workspaceId, $fromDay, $toDay],
        );
        if ($by === 'day') {
            $rows = DB::select(
                'select day::text as key, null as label, '.self::SUMS." from profit_daily
                 where workspace_id = ?::uuid and dimension = 'all' and day between ?::date and ?::date group by day order by day",
                [$workspaceId, $fromDay, $toDay],
            );
        } else {
            $rows = DB::select(
                'select key, max(label) as label, '.self::SUMS.' from profit_daily
                 where workspace_id = ?::uuid and dimension = ? and day between ?::date and ?::date group by key order by sum(profit) desc, key limit 500',
                [$workspaceId, $by, $fromDay, $toDay],
            );
        }

        return [
            'totals' => self::numbers($totals),
            'groups' => array_values(array_map(fn (\stdClass $r): array => ['key' => (string) $r->key, 'label' => is_string($r->label) ? $r->label : null, ...self::numbers($r)], $rows)),
            'refreshed_at' => $totals !== null && $totals->refreshed_at !== null ? CarbonImmutable::parse((string) $totals->refreshed_at)->utc()->toIso8601String() : null,
        ];
    }

    /**
     * One order's profit, or null when it hasn't been computed.
     *
     * @return array<string, mixed>|null
     */
    public function order(string $orderId): ?array
    {
        $r = DB::table('profit_orders')->where('order_id', $orderId)->first();
        if ($r === null) {
            return null;
        }
        $missing = self::missing($r->missing);
        $parts = [];
        foreach (ProfitDays::PARTS as $p) {
            $parts[$p] = (int) $r->{$p};
        }

        return [
            'order_id' => (string) $r->order_id, 'day' => substr((string) $r->day, 0, 10), 'status' => (string) $r->status,
            'outcome' => (string) $r->outcome, 'currency' => trim((string) $r->currency), ...$parts, 'profit' => (int) $r->profit,
            'estimated' => $r->outcome === 'open' || $missing !== [], 'missing' => $missing,
            'costed' => self::costed($missing, $parts['product_cost']), 'attribution' => $r->attribution,
            'computed_at' => CarbonImmutable::parse((string) $r->computed_at)->utc()->toIso8601String(),
        ];
    }

    /** @return list<string> */
    public static function missing(mixed $json): array
    {
        $missing = json_decode((string) $json, true);

        return is_array($missing) ? array_values(array_map('strval', $missing)) : [];
    }

    /**
     * Is any product of the order costed? Without one, revenue less the other costs is not a profit: screens show "–".
     *
     * @param  list<string>  $missing
     */
    public static function costed(array $missing, int $productCost): bool
    {
        return $productCost !== 0 || ! in_array('product_cost', $missing, true);
    }

    /** @return array<string, mixed> */
    private static function numbers(?\stdClass $r): array
    {
        /** @var array<string, int> $out */
        $out = [];
        foreach (['orders', 'delivered', 'refused', 'cancelled', 'open', 'estimated', 'units', 'revenue', 'product_cost', 'shipping_cost', 'return_cost', 'cod_fee', 'payment_fee', 'message_cost', 'ad_cost', 'unallocated_cost', 'profit'] as $k) {
            $out[$k === 'estimated' ? 'estimated_orders' : $k] = $r === null ? 0 : (int) ($r->{$k} ?? 0);
        }
        $revenue = $out['revenue'] ?? 0;
        $profit = $out['profit'] ?? 0;

        return [...$out, 'margin' => $revenue > 0 ? round($profit / $revenue, 4) : null];
    }
}
