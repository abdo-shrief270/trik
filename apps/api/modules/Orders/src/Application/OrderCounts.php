<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Cache\BriefAnswer;
use App\Support\Profit\OrderProfits;
use App\Support\Tenancy\TenantContext;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Domain\PaymentKind;
use Modules\Orders\Infrastructure\Models\Order;
use stdClass;

/**
 * The numbers next to the orders list's filters (W5): how many orders each status, payment, courier, store, profit sign,
 * governorate and branch (#291) holds, each counted under all the other filters (so choosing one never empties its own list). One grouped query
 * for all of them over the workspace's orders, kept CACHE_SECONDS: the list itself never waits for it.
 */
final class OrderCounts
{
    public const int CACHE_SECONDS = 10;

    /** The couriers shown at most (a courier's name is free text on orders from stores). */
    private const int COURIERS = 30;

    public function __construct(private readonly TenantContext $tenant, private readonly OrderListFilters $filters, private readonly OrderProfits $profits) {}

    /**
     * @param  array<string, mixed>  $filters  normalized (OrderListFilters)
     * @return array<string, mixed>
     */
    public function of(array $filters): array
    {
        $profit = $this->profits->visible();
        // the previous release keeps its own shape (without `branch`) under `orders:facets` beside this one during a deploy
        $key = 'orders:facets-branch:'.$this->tenant->require().':'.hash('xxh128', serialize([$filters, $profit]));

        /** @var array<string, mixed> */
        return BriefAnswer::remember($key, self::CACHE_SECONDS, fn (): array => $this->count($filters, $profit));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function count(array $filters, bool $profit): array
    {
        // the facets' own filters are applied to the groups below; everything else (dates, the search…) in the query
        $wanted = array_intersect_key($filters, array_flip(OrderListFilters::FACETS));
        $counts = [
            'status' => array_fill_keys(array_map(fn (OrderStatus $s): string => $s->value, OrderStatus::cases()), 0),
            'payment' => array_fill_keys(PaymentKind::values(), 0),
            'courier' => [],
            'source' => array_fill_keys(array_map(fn (OrderSource $s): string => $s->value, OrderSource::cases()), 0),
            'profit' => ['profitable' => 0, 'loss' => 0],
            'governorate' => [],
            'branch_id' => [],
        ];
        $total = 0;
        foreach ($this->groups(array_diff_key($filters, $wanted), $profit) as $row) {
            $n = (int) $row['n'];
            // which facets' filters this group fails: none = in the list; only its own = still counted for that facet
            $fails = array_keys(array_filter($wanted, fn (mixed $value, string $facet): bool => ! in_array($row[$facet] ?? null, (array) $value, true), ARRAY_FILTER_USE_BOTH));
            $total += $fails === [] ? $n : 0;
            foreach (array_keys($counts) as $facet) {
                if (($row[$facet] ?? null) !== null && array_diff($fails, [$facet]) === []) {
                    $counts[$facet][(string) $row[$facet]] = ($counts[$facet][(string) $row[$facet]] ?? 0) + $n;
                }
            }
        }
        arsort($counts['courier']);
        arsort($counts['governorate']);
        $couriers = array_slice($counts['courier'], 0, self::COURIERS, true);

        return [
            'total' => $total,
            'status' => $counts['status'],
            'payment' => $counts['payment'],
            'courier' => array_map(fn (string|int $name, int $n): array => ['courier' => (string) $name, 'count' => $n], array_keys($couriers), array_values($couriers)),
            'source' => $counts['source'],
            'profit' => $profit ? $counts['profit'] : null,
            // every region with orders, the most first; `none`: the address names none. The code is what the filter takes.
            'governorate' => array_map(fn (string|int $code, int $n): array => ['code' => (string) $code, 'count' => $n], array_keys($counts['governorate']), array_values($counts['governorate'])),
            // the branches with orders; an order without one is in none of them
            'branch' => array_map(fn (string $id, int $n): array => ['branch_id' => $id, 'count' => $n], array_keys($counts['branch_id']), array_values($counts['branch_id'])),
        ];
    }

    /**
     * The orders grouped by every facet at once: one pass, a few hundred groups at most.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function groups(array $filters, bool $profit): array
    {
        $query = $this->filters->apply(Order::query(), $filters)->toBase()
            ->select(['status', 'courier', 'source', 'branch_id'])
            ->selectRaw("case when payment_method <> 'cod' then 'prepaid' when deposit_status in ('requested', 'paid') then 'deposit' else 'cod' end as payment")
            ->selectRaw('count(*) as n')
            ->selectRaw("coalesce(address->>'governorate', '".OrderRegions::NONE."') as governorate")
            ->groupBy('status', 'courier', 'source', 'branch_id', 'payment', 'governorate');
        if ($profit) {
            // an order whose profit isn't computed yet is neither
            $query->leftJoinSub($this->profits->signs(), 'p', 'p.order_id', '=', 'orders_orders.id')->addSelect('p.profit')->groupBy('p.profit');
        }

        return array_values(array_map(fn (stdClass $r): array => get_object_vars($r), $query->get()->all()));
    }
}
