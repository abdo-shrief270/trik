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
    public function __construct(private readonly TenantContext $tenant) {}

    /** An order is confirmed, or past it (the board's Confirmed). */
    public function hasConfirmed(): bool
    {
        return Order::query()->where('stage', BoardStage::Confirmed->value)->exists();
    }

    /**
     * Two counts over the workspace's orders, for a page staff open (never the seller's home).
     *
     * @return array{confirmed: int, first_confirmed_at: string|null, from_stores: int, last_from_store_at: string|null}
     */
    public function counts(): array
    {
        $row = DB::selectOne(
            'select count(*) filter (where stage = ?) as confirmed, min(confirmed_at) filter (where stage = ?) as first_confirmed_at,'
            .' count(*) filter (where source <> ?) as from_stores, max(placed_at) filter (where source <> ?) as last_from_store_at'
            .' from orders_orders where workspace_id = ?',
            [BoardStage::Confirmed->value, BoardStage::Confirmed->value, OrderSource::Chat->value, OrderSource::Chat->value, $this->tenant->require()],
        );
        $time = static fn (mixed $v): ?string => $v === null ? null : Carbon::parse((string) $v)->utc()->toIso8601String();

        return [
            'confirmed' => (int) ($row->confirmed ?? 0),
            'first_confirmed_at' => $time($row->first_confirmed_at ?? null),
            'from_stores' => (int) ($row->from_stores ?? 0),
            'last_from_store_at' => $time($row->last_from_store_at ?? null),
        ];
    }
}
