<?php

declare(strict_types=1);

namespace App\Support\Profit;

use Illuminate\Database\Query\Builder;

/**
 * Orders' computed net profit (#220), for the lists of the Orders module. Read inside the active workspace; an order not
 * computed yet is left out. Implemented by the Profit module (Profit depends on Orders, so Orders asks through here).
 */
interface OrderProfits
{
    /** May the current person see profit here: the `profit` feature and `profit.finance.read`? */
    public function visible(): bool;

    /**
     * @param  list<string>  $orderIds
     * @return array<string, array{amount: int, currency: string, estimated: bool}> order id => net profit (minor units of the workspace's currency)
     */
    public function forOrders(array $orderIds): array;

    /**
     * The ids of the workspace's orders that make money (`profitable`, zero included) or lose it (`loss`), as a subquery.
     *
     * @param  'profitable'|'loss'  $sign
     */
    public function orderIds(string $sign): Builder;

    /** Every computed order's `order_id` and `profit` sign (`profitable` or `loss`), as a subquery to join and count. */
    public function signs(): Builder;
}
