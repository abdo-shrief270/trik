<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use App\Support\Commerce\InStockProducts;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * InStockProducts for the other modules: a product is in stock when it is active and its stock is not tracked or above
 * zero (a product with variants keeps their sum in `stock`). Chunked, one query per 1,000 ids.
 */
final class ProductStock implements InStockProducts
{
    private const int CHUNK = 1000;

    public function inStock(array $productIds): array
    {
        return $this->among(DB::table('commerce_products'), $productIds);
    }

    public function inStockOn(ConnectionInterface $db, array $productIds): array
    {
        return $this->among($db->table('commerce_products'), $productIds);
    }

    /**
     * @param  list<string>  $productIds
     * @return list<string>
     */
    private function among(Builder $table, array $productIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($productIds)), self::CHUNK) as $chunk) {
            $ids = (clone $table)->whereIn('id', $chunk)->where('status', 'active')
                ->where(fn ($w) => $w->whereNull('stock')->orWhere('stock', '>', 0))->pluck('id')->all();
            foreach ($ids as $id) {
                $out[] = (string) $id;
            }
        }

        return $out;
    }
}
