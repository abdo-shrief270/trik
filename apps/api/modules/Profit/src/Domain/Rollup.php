<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * One day's rollup rows (#223), built in memory from the day's orders: per dimension and key, the order counts by
 * outcome and the sum of every part. The `all` row also carries what could not be given to any order (`unallocated_cost`,
 * a day with spend or messages but no order), and its profit includes it.
 */
final class Rollup
{
    private const array PARTS = ['revenue', 'product_cost', 'shipping_cost', 'return_cost', 'cod_fee', 'payment_fee', 'message_cost', 'ad_cost'];

    /** @var array<string, array<string, mixed>> */
    private array $rows = [];

    private int $unallocated = 0;

    public function add(string $dimension, string $key, ?string $label, ProfitBreakdown $b, int $orders, int $units = 0): void
    {
        $this->addParts($dimension, $key, $label, $b->parts(), $b, $orders, $units);
    }

    /** @param array<string, int> $parts */
    public function addParts(string $dimension, string $key, ?string $label, array $parts, ProfitBreakdown $b, int $orders, int $units): void
    {
        $key = mb_substr($key, 0, 140);
        $id = $dimension."\0".$key;
        if (! isset($this->rows[$id])) {
            $this->rows[$id] = ['dimension' => $dimension, 'key' => $key, 'label' => $label, 'orders' => 0, 'delivered' => 0, 'refused' => 0,
                'cancelled' => 0, 'open' => 0, 'estimated' => 0, 'units' => 0, ...array_fill_keys(self::PARTS, 0), 'unallocated_cost' => 0, 'profit' => 0];
        }
        $r = &$this->rows[$id];
        $r['label'] ??= $label;
        $r['orders'] += $orders;
        if ($orders > 0) {
            $r[$b->outcome] += 1;
            $r['estimated'] += $b->estimated() ? 1 : 0;
        }
        $r['units'] += $units;
        foreach (self::PARTS as $p) {
            $r[$p] += $parts[$p] ?? 0;
        }
        $r['profit'] += ($parts['revenue'] ?? 0) - array_sum(array_map(fn (string $p): int => $p === 'revenue' ? 0 : ($parts[$p] ?? 0), self::PARTS));
        unset($r);
    }

    public function unallocated(int $amount): void
    {
        $this->unallocated += $amount;
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        if ($this->unallocated !== 0 && ! isset($this->rows["all\0all"])) {
            $this->rows["all\0all"] = ['dimension' => 'all', 'key' => 'all', 'label' => null, 'orders' => 0, 'delivered' => 0, 'refused' => 0,
                'cancelled' => 0, 'open' => 0, 'estimated' => 0, 'units' => 0, ...array_fill_keys(self::PARTS, 0), 'unallocated_cost' => 0, 'profit' => 0];
        }
        $rows = $this->rows;
        if (isset($rows["all\0all"])) {
            $rows["all\0all"]['unallocated_cost'] = $this->unallocated;
            $rows["all\0all"]['profit'] -= $this->unallocated;
        }
        ksort($rows, SORT_STRING);

        return array_values($rows);
    }
}
