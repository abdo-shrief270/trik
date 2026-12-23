<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Risk\RiskThreshold;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Domain\RiskBand;

/**
 * The confirmation queue in numbers (W3): the orders still waiting for the customer, by risk band and by city. One
 * indexed pass over the open orders (orders_orders_board_idx), inside the active workspace.
 */
final class BoardFacets
{
    private const int CITIES = 40;

    public function __construct(private readonly TenantContext $tenant, private readonly RiskThreshold $threshold) {}

    /** @return array{open: int, risk: array<string, int>, risk_bands: array{high_from: int, medium_from: int}, governorates: list<array{code: string|null, count: int}>} */
    public function open(): array
    {
        $high = $this->threshold->high();
        $medium = RiskBand::mediumFrom($high);
        $rows = DB::select(<<<'SQL'
            select grouping(o.city) as total, o.city, count(*) as n,
                   count(*) filter (where o.risk_score >= ?) as high,
                   count(*) filter (where o.risk_score >= ? and o.risk_score < ?) as medium,
                   count(*) filter (where o.risk_score < ?) as low,
                   count(*) filter (where o.risk_score is null) as unscored
              from (select address->>'governorate' as city, risk_score from orders_orders
                     where workspace_id = ?::uuid and stage in ('new', 'awaiting_customer', 'needs_call')) o
             group by grouping sets ((), (o.city)) order by 1 desc, count(*) desc, o.city
            SQL, [$high, $medium, $high, $medium, $this->tenant->require()]);

        $all = $rows[0] ?? null; // the grand total: always one row, even without orders
        $cities = array_map(fn (object $r): array => ['code' => is_string($r->city ?? null) ? $r->city : null, 'count' => (int) ($r->n ?? 0)],
            array_slice($rows, 1, self::CITIES));

        return [
            'open' => (int) ($all->n ?? 0),
            'risk' => ['high' => (int) ($all->high ?? 0), 'medium' => (int) ($all->medium ?? 0), 'low' => (int) ($all->low ?? 0), 'unscored' => (int) ($all->unscored ?? 0)],
            'risk_bands' => ['high_from' => $high, 'medium_from' => $medium],
            'governorates' => array_values($cities),
        ];
    }
}
