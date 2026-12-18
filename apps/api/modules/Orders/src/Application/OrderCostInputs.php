<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * What the true profit (#220, Profit module) needs of the orders placed in a time range, inside the active workspace:
 * amounts, status, where they came from and their items. Two queries (orders, then their items), through the
 * (workspace_id, placed_at) index; a day's orders at most, so the result stays bounded.
 */
final class OrderCostInputs
{
    /**
     * @return list<array{id: string, status: string, payment_method: string, currency: string, total: int, cod_amount: int, source: string, governorate: string|null, courier: string|null, owner_id: string|null, items: list<array{sku: string|null, title: string, quantity: int, total: int}>}>
     */
    public function placedBetween(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $rows = DB::select(
            "select id, status, payment_method, currency, total, cod_amount, source, address->>'governorate' as governorate, courier, owner_id
             from orders_orders where placed_at >= ?::timestamptz and placed_at < ?::timestamptz order by id",
            [$from->format(DATE_ATOM), $to->format(DATE_ATOM)],
        );
        if ($rows === []) {
            return [];
        }
        $orders = [];
        foreach ($rows as $r) {
            $orders[(string) $r->id] = [
                'id' => (string) $r->id, 'status' => (string) $r->status, 'payment_method' => (string) $r->payment_method,
                'currency' => trim((string) $r->currency), 'total' => (int) $r->total, 'cod_amount' => (int) $r->cod_amount,
                'source' => (string) $r->source,
                'governorate' => is_string($r->governorate) && trim($r->governorate) !== '' ? mb_substr(trim($r->governorate), 0, 140) : null,
                'courier' => is_string($r->courier) && $r->courier !== '' ? $r->courier : null,
                'owner_id' => $r->owner_id === null ? null : (string) $r->owner_id,
            ];
        }
        $items = [];
        foreach (array_chunk(array_keys($orders), 5000) as $chunk) {
            foreach (DB::select(
                'select order_id, sku, title, quantity, total from orders_items where order_id = any(?::uuid[]) order by order_id, position, id',
                ['{'.implode(',', $chunk).'}'],
            ) as $i) {
                $items[(string) $i->order_id][] = [
                    'sku' => is_string($i->sku) && trim($i->sku) !== '' ? trim($i->sku) : null,
                    'title' => (string) $i->title, 'quantity' => (int) $i->quantity, 'total' => (int) $i->total,
                ];
            }
        }

        $out = [];
        foreach ($orders as $id => $o) {
            $out[] = [...$o, 'items' => $items[$id] ?? []];
        }

        return $out;
    }

    /**
     * The days (in the time zone) these orders were placed on, each once.
     *
     * @param  list<string>  $orderIds
     * @return list<string>
     */
    public function placedDays(array $orderIds, string $timezone): array
    {
        $days = [];
        foreach (array_chunk($orderIds, 5000) as $chunk) {
            foreach (DB::select(
                'select distinct (placed_at at time zone ?)::date::text as day from orders_orders where id = any(?::uuid[])',
                [$timezone, '{'.implode(',', $chunk).'}'],
            ) as $r) {
                $days[(string) $r->day] = true;
            }
        }

        return array_map('strval', array_keys($days));
    }

    /** The order's placed time, or null when it isn't in the active workspace. */
    public function placedAt(string $orderId): ?string
    {
        $at = DB::table('orders_orders')->where('id', $orderId)->value('placed_at');

        return is_string($at) ? $at : null;
    }
}
