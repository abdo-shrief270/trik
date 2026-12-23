<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Which courier carried which orders (the name on the order), for the returns queue. Inside the active workspace. */
final class OrderCouriers
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** The ids of the orders a courier carried, as a subquery. */
    public function orderIds(string $courier): Builder
    {
        return DB::table('orders_orders')->select('id')->where('workspace_id', $this->tenant->require())->where('courier', $courier);
    }

    /**
     * How many of these rows each courier carried, most first (orders without a courier are left out). One row per
     * entry of `$orderIds`, so an order named twice counts twice.
     *
     * @param  Builder  $orderIds  a query selecting `order_id`
     * @return list<array{courier: string, count: int}>
     */
    public function counts(Builder $orderIds): array
    {
        $rows = DB::query()->fromSub($orderIds, 'x')->join('orders_orders as o', 'o.id', '=', 'x.order_id')
            ->where('o.workspace_id', $this->tenant->require())->whereNotNull('o.courier')
            ->groupBy('o.courier')->orderByRaw('count(*) desc, o.courier')->limit(30)->selectRaw('o.courier, count(*) as n')->get();

        return array_values($rows->map(fn (object $r): array => ['courier' => (string) ($r->courier ?? ''), 'count' => (int) ($r->n ?? 0)])->all());
    }
}
