<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Domain\BoardStage;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;

/** How far the active workspace got with its orders, for the setup checklist: counts and times, never an order. */
final class OrderMilestones
{
    public const int COUNTED = 1000;

    public function __construct(private readonly TenantContext $tenant) {}

    /** An order is confirmed, or past it (the board's Confirmed). */
    public function hasConfirmed(): bool
    {
        return Order::query()->where('stage', BoardStage::Confirmed->value)->exists();
    }

    /**
     * How many orders were confirmed and how many came from stores, for a page staff open: up to COUNTED of each, so a shop with millions of orders is
     * as quick to look at as a new one. Beyond that `*_more` is true, and what would need all of them isn't said: when the first one was
     * confirmed. When the last one came from a store is looked up among the newest COUNTED orders (null: none of those did).
     *
     * @return array{confirmed: int, confirmed_more: bool, first_confirmed_at: string|null, from_stores: int, from_stores_more: bool, last_from_store_at: string|null}
     */
    public function counts(): array
    {
        $workspace = $this->tenant->require();
        $stores = array_values(array_filter(array_map(static fn (OrderSource $s): string => $s->value, OrderSource::cases()), static fn (string $s): bool => $s !== OrderSource::Chat->value));
        // each part reads one range of an index and stops: orders_orders_board_idx, and the unique (workspace_id, source, external_id). The order is the
        // index's: without it PostgreSQL may read the table from its start until it has found enough, past the orders of all other shops
        $fromStores = implode(' union all ', array_fill(0, count($stores), '(select placed_at from orders_orders where workspace_id = ? and source = ? order by external_id limit ?)'));
        $bindings = [$workspace, BoardStage::Confirmed->value, self::COUNTED + 1];
        foreach ($stores as $source) {
            array_push($bindings, $workspace, $source, self::COUNTED + 1);
        }
        $row = DB::selectOne(
            'with c as materialized (select confirmed_at from orders_orders where workspace_id = ? and stage = ? order by placed_at desc, id desc limit ?),'
            ." s as materialized (select placed_at from ({$fromStores}) t limit ?)"
            .' select (select count(*) from c) as confirmed, (select min(confirmed_at) from c) as first_confirmed_at,'
            .' (select count(*) from s) as from_stores, (select max(placed_at) from s) as last_from_store_at',
            [...$bindings, self::COUNTED + 1],
        );
        [$confirmed, $came] = [(int) ($row->confirmed ?? 0), (int) ($row->from_stores ?? 0)];
        $last = $came <= self::COUNTED ? $row->last_from_store_at ?? null : DB::scalar(
            'select max(placed_at) from (select placed_at, source from orders_orders where workspace_id = ? order by placed_at desc limit ?) newest where source <> ?',
            [$workspace, self::COUNTED, OrderSource::Chat->value],
        );
        $time = static fn (mixed $v): ?string => $v === null ? null : Carbon::parse((string) $v)->utc()->toIso8601String();

        return [
            'confirmed' => min($confirmed, self::COUNTED),
            'confirmed_more' => $confirmed > self::COUNTED,
            'first_confirmed_at' => $confirmed > self::COUNTED ? null : $time($row->first_confirmed_at ?? null),
            'from_stores' => min($came, self::COUNTED),
            'from_stores_more' => $came > self::COUNTED,
            'last_from_store_at' => $time($last),
        ];
    }
}
