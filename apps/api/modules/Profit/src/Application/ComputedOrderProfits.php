<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Features\Features;
use App\Support\Profit\OrderProfits;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Orders' net profit as last computed (profit_orders), for the orders list, its filter and its export. */
final class ComputedOrderProfits implements OrderProfits
{
    /** ProfitReport::costed() in SQL */
    private const string COSTED = <<<'SQL'
        not (product_cost = 0 and missing @> '["product_cost"]'::jsonb)
        SQL;

    public function __construct(private readonly TenantContext $tenant) {}

    public function visible(): bool
    {
        return Features::enabled('profit', $this->tenant->id()) && Gate::allows('profit.finance.read');
    }

    public function forOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $out = [];
        foreach (DB::table('profit_orders')->where('workspace_id', $this->tenant->require())->whereIn('order_id', $orderIds)
            ->get(['order_id', 'profit', 'currency', 'outcome', 'missing', 'product_cost']) as $r) {
            $missing = ProfitReport::missing($r->missing);
            $out[(string) $r->order_id] = [
                'amount' => (int) $r->profit,
                'currency' => trim((string) $r->currency),
                // as in ProfitReport::order(): still open, or with a cost the seller hasn't entered
                'estimated' => $r->outcome === 'open' || $missing !== [],
                'costed' => ProfitReport::costed($missing, (int) $r->product_cost),
            ];
        }

        return $out;
    }

    public function orderIds(string $sign): Builder
    {
        return DB::table('profit_orders')->select('order_id')->where('workspace_id', $this->tenant->require())
            ->where('profit', $sign === 'loss' ? '<' : '>=', 0)->whereRaw(self::COSTED);
    }

    public function signs(): Builder
    {
        return DB::table('profit_orders')->select('order_id')->selectRaw("case when profit < 0 then 'loss' else 'profitable' end as profit")
            ->where('workspace_id', $this->tenant->require())->whereRaw(self::COSTED);
    }
}
