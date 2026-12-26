<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use App\Support\Commerce\OrderStock;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;

/**
 * Is what the customer ordered there (#199)? A shop's number already counts the orders placed in it, so "0 left" after an
 * order usually means that this order has the last piece. Read plainly, it would stop every last piece sold. So:
 *
 *  - **An order from a store** is compared with that store's own products only. Its number counts the order when it is from
 *    after it was placed: below zero, the store sold more than it has. An older number says nothing about this order. The
 *    missing pieces are the last orders': one sold after this order, and still waiting for its yes, goes without first.
 *  - **A chat checkout** took its built-in stock when it was placed: those pieces are the customer's.
 *  - **Any other order** (the inbox form, the API) reserved nothing: the number must cover its quantity. A store's number is
 *    read only while it is fresh (`commerce.stock_fresh_hours`).
 *
 * Everything unclear is not short: no SKU, two products with it, stock not tracked, sold without stock on purpose.
 */
final class OrderStockCheck implements OrderStock
{
    public function __construct(private readonly OrderReader $orders) {}

    public function lines(string $orderId): array
    {
        $order = $this->orders->find($orderId);
        if ($order === null) {
            return [];
        }
        $lines = $this->orders->receipt($orderId)['items'] ?? [];
        $storeId = $order->externalId === null || $order->source === 'chat' ? null
            : DB::table('commerce_order_versions')->where('external_id', $order->externalId)->value('store_id');
        $fromStore = $order->source !== 'chat';
        $goods = $fromStore && ! is_string($storeId) ? [] : $this->goods($lines, is_string($storeId) ? $storeId : null);

        $of = [];
        $wanted = [];
        foreach ($lines as $i => $line) {
            $of[$i] = self::certain($line, $goods);
            if ($of[$i] !== null) {
                $wanted[$of[$i]['key']] = ($wanted[$of[$i]['key']] ?? 0) + $line['quantity']; // two lines of one product share its stock
            }
        }

        return array_values(array_map(fn (array $line, int $i): array => [
            'title' => $line['title'], 'variant' => $line['variant'], 'quantity' => $line['quantity'],
            'short' => $of[$i] !== null && $this->isShort($order, $fromStore ? (string) $storeId : null, $line['external_id'], $of[$i], $wanted[$of[$i]['key']], $goods),
        ], $lines, array_keys($lines)));
    }

    /**
     * @param  string|null  $storeId  the store the order is from, if one
     * @param  array{key: string, sku: string, stock: int|null, tracked: bool|null, source: string, platform: string|null, source_updated_at: string, updated_at: string, ...}  $g
     * @param  list<array{key: string, reference: string, sku: string, variant: string, stock: int|null, tracked: bool|null, source: string, platform: string|null, source_updated_at: string, updated_at: string}>  $goods
     */
    private function isShort(OrderSnapshot $order, ?string $storeId, ?string $reference, array $g, int $quantity, array $goods): bool
    {
        if ($g['stock'] === null) {
            return false; // not tracked, or sold without stock on purpose
        }
        if ($g['stock'] <= 0 && $g['platform'] === 'shopify' && $g['tracked'] !== true) {
            return false; // Shopify's webhook gives a number for a product whose stock it doesn't track, too: 0, or what it was once
        }
        if ($storeId !== null) {
            return $g['stock'] < 0 && $order->placedAt !== null && strtotime($g['source_updated_at']) >= $order->placedAt->getTimestamp()
                && $this->waitingAfter($order, $storeId, $g, $goods) < -$g['stock'];
        }
        if ($g['source'] === 'builtin') {
            // a checkout's line names its product and took its stock; once the items were edited nobody knows what is held
            return $reference === null && ! $order->itemsEdited && $g['stock'] < $quantity;
        }
        if (strtotime($g['updated_at']) < now()->subHours((int) config('commerce.stock_fresh_hours', 24))->getTimestamp()) {
            return false;
        }

        return $g['stock'] < $quantity;
    }

    /**
     * How many pieces of these goods the store's later orders took that still wait for a yes, as far as its number counts them.
     *
     * @param  array{key: string, sku: string, source_updated_at: string, ...}  $g
     * @param  list<array{key: string, reference: string, sku: string, variant: string, stock: int|null, tracked: bool|null, source: string, platform: string|null, source_updated_at: string, updated_at: string}>  $goods
     */
    private function waitingAfter(OrderSnapshot $order, string $storeId, array $g, array $goods): int
    {
        $lines = array_filter($this->orders->waitingAfter($order, [$g['sku']], new DateTimeImmutable($g['source_updated_at'])),
            fn (array $l): bool => (self::certain([...$l, 'external_id' => null], $goods)['key'] ?? null) === $g['key']);
        $here = $lines === [] ? [] : DB::table('commerce_order_versions')->where('store_id', $storeId)->whereIn('external_id', array_values(array_unique(array_column($lines, 'order'))))->pluck('external_id')->flip()->all();

        return array_sum(array_map(fn (array $l): int => isset($here[$l['order']]) ? $l['quantity'] : 0, $lines));
    }

    /**
     * Everything that could be one of the lines: each product without variants, and each variant.
     *
     * @param  list<array{title: string, variant: string|null, quantity: int, sku: string|null, external_id: string|null, ...}>  $lines
     * @return list<array{key: string, reference: string, sku: string, variant: string, stock: int|null, tracked: bool|null, source: string, platform: string|null, source_updated_at: string, updated_at: string}>
     */
    private function goods(array $lines, ?string $storeId): array
    {
        $skus = array_values(array_unique(array_filter(array_map(fn (array $l): string => mb_strtolower(trim((string) $l['sku'])), $lines), fn (string $s): bool => $s !== '')));
        $ids = [];
        foreach ($storeId === null ? $lines : [] as $l) {
            if (preg_match('#^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(/.+)?$#', (string) $l['external_id'], $m) === 1) {
                $ids[] = $m[1]; // the catalogue reference of a chat checkout
            }
        }
        if ($skus === [] && $ids === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, max(1, count($skus)), '?'));
        $bind = $skus === [] ? [''] : $skus;
        $rows = DB::table('commerce_products as p')->leftJoin('commerce_stores as s', 's.id', '=', 'p.store_id')
            ->where('p.status', '<>', 'deleted')
            ->when($storeId !== null, fn ($q) => $q->where('p.store_id', $storeId))
            ->where(fn ($q) => $q->whereIn('p.id', $ids === [] ? ['00000000-0000-0000-0000-000000000000'] : $ids)
                ->orWhereRaw("lower(p.sku) in ({$in})", $bind)
                ->orWhereRaw("exists (select 1 from jsonb_array_elements(p.variants) v where lower(v->>'sku') in ({$in}))", $bind))
            ->limit(500)->get(['p.id', 'p.source', 'p.sku', 'p.stock', 'p.variants', 'p.source_updated_at', 'p.updated_at', 's.platform']);

        $out = [];
        foreach ($rows as $r) {
            $base = ['source' => (string) $r->source, 'platform' => $r->platform === null ? null : (string) $r->platform, 'source_updated_at' => (string) $r->source_updated_at, 'updated_at' => (string) $r->updated_at];
            $variants = json_decode((string) $r->variants, true);
            if (! is_array($variants) || $variants === []) {
                $out[] = [...$base, 'key' => (string) $r->id, 'reference' => (string) $r->id, 'sku' => mb_strtolower(trim((string) $r->sku)), 'variant' => '', 'stock' => $r->stock === null ? null : (int) $r->stock, 'tracked' => null];
            }
            foreach (is_array($variants) ? $variants : [] as $v) {
                $id = (string) ($v['external_id'] ?? $v['id'] ?? '');
                $out[] = [...$base, 'key' => $r->id.'/'.$id, 'reference' => $r->id.'/'.$id, 'sku' => mb_strtolower(trim((string) ($v['sku'] ?? ''))), 'variant' => (string) ($v['title'] ?? ''),
                    'stock' => is_int($v['stock'] ?? null) ? $v['stock'] : null, 'tracked' => is_bool($v['tracked'] ?? null) ? $v['tracked'] : null];
            }
        }

        return $out;
    }

    /**
     * The one product or variant this line is, or null when none or more than one could be.
     *
     * @param  array{variant: string|null, sku: string|null, external_id: string|null, ...}  $line
     * @param  list<array{key: string, reference: string, sku: string, variant: string, stock: int|null, tracked: bool|null, source: string, platform: string|null, source_updated_at: string, updated_at: string}>  $goods
     * @return array{key: string, reference: string, sku: string, variant: string, stock: int|null, tracked: bool|null, source: string, platform: string|null, source_updated_at: string, updated_at: string}|null
     */
    private static function certain(array $line, array $goods): ?array
    {
        $found = $line['external_id'] === null ? [] : array_values(array_filter($goods, fn (array $g): bool => $g['reference'] === $line['external_id']));
        if ($found === []) {
            $sku = mb_strtolower(trim((string) $line['sku']));
            $found = $sku === '' ? [] : array_values(array_filter($goods, fn (array $g): bool => $g['sku'] === $sku));
        }
        if (count($found) > 1) { // one SKU for every size: the size tells
            $text = self::norm($line['variant']);
            $found = array_values(array_filter($found, fn (array $g): bool => $text !== '' && self::norm($g['variant']) === $text));
        }

        return count($found) === 1 ? $found[0] : null;
    }

    private static function norm(?string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $s));
    }
}
