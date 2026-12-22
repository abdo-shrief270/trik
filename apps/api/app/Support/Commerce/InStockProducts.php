<?php

declare(strict_types=1);

namespace App\Support\Commerce;

use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * Which products are for sale and in stock, for modules outside Commerce (Selling's back-in-stock alerts, #587
 * follow-up): they never read `commerce_products` themselves. Bound to Commerce's ProductStock.
 */
interface InStockProducts
{
    /**
     * Of these products of the active workspace, those active and in stock (stock not tracked, or above zero).
     *
     * @param  list<string>  $productIds
     * @return list<string>
     */
    public function inStock(array $productIds): array;

    /**
     * The same on a shard's owner connection, across workspaces (the scheduler, before any workspace is active): ids in,
     * ids out. With `$changedSince`, only the products changed since then (their stock, status or anything else): the
     * scheduler's runs between full sweeps.
     *
     * @param  list<string>  $productIds
     * @return list<string>
     */
    public function inStockOn(ConnectionInterface $db, array $productIds, ?DateTimeInterface $changedSince = null): array;
}
