<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Illuminate\Support\Facades\DB;

/**
 * What became of a set of orders, grouped (attribution #129: per chat link, per campaign): how many, how many were
 * delivered, and the delivered orders' total in the newest order's currency (orders in another currency are left out of
 * the revenue). Active workspace only; one query per call whatever the number of groups.
 */
final class OrderOutcomes
{
    /**
     * @param  array<string, list<string>>  $groups  group key => order ids
     * @return array<string, array{orders: int, delivered_orders: int, delivered_revenue: int, currency: string|null}>
     */
    public function totals(array $groups): array
    {
        $out = [];
        $ids = [];
        foreach ($groups as $key => $orderIds) {
            $out[(string) $key] = ['orders' => 0, 'delivered_orders' => 0, 'delivered_revenue' => 0, 'currency' => null];
            foreach ($orderIds as $id) {
                $ids[$id] = true;
            }
        }
        if ($ids === []) {
            return $out;
        }

        $orders = [];
        foreach (array_chunk(array_keys($ids), 5000) as $chunk) {
            foreach (DB::select('select id, status, total, currency, placed_at from orders_orders where id = any(?::uuid[])', ['{'.implode(',', $chunk).'}']) as $row) {
                $orders[(string) $row->id] = ['delivered' => $row->status === 'delivered', 'total' => (int) $row->total, 'currency' => (string) $row->currency, 'placed_at' => (string) $row->placed_at];
            }
        }

        foreach ($groups as $key => $orderIds) {
            $mine = array_values(array_filter(array_map(fn (string $id): ?array => $orders[$id] ?? null, array_values(array_unique($orderIds)))));
            if ($mine === []) {
                continue;
            }
            usort($mine, fn (array $a, array $b): int => strcmp($b['placed_at'], $a['placed_at']));
            $currency = $mine[0]['currency'];
            $delivered = array_filter($mine, fn (array $o): bool => $o['delivered']);
            $out[(string) $key] = [
                'orders' => count($mine),
                'delivered_orders' => count($delivered),
                'delivered_revenue' => array_sum(array_map(fn (array $o): int => $o['currency'] === $currency ? $o['total'] : 0, $delivered)),
                'currency' => $currency,
            ];
        }

        return $out;
    }
}
