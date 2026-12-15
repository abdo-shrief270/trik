<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Illuminate\Support\Carbon;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;

/**
 * Other orders that look like this one (#198): the same phone, or the same written address, placed within a window
 * around it and not cancelled. Two indexed queries (the phone index; the workspace's placed_at range for the address).
 */
final class DuplicateOrders
{
    /** An address shorter than this ("Cairo") matches too much to mean anything. */
    private const int MIN_ADDRESS_LENGTH = 12;

    /** @return array{phone: list<string>, address: list<string>} the other orders' numbers */
    public function find(OrderSnapshot $order, int $windowHours): array
    {
        $at = Carbon::instance($order->placedAt ?? now());
        $from = $at->copy()->subHours($windowHours);
        $to = $at->copy()->addHours($windowHours);
        $base = fn () => Order::query()->where('id', '!=', $order->id)->where('status', '!=', OrderStatus::Cancelled)
            ->whereBetween('placed_at', [$from, $to])->orderBy('placed_at')->limit(5);

        $phone = $base()->where('customer_phone', $order->customerPhone)->pluck('number')->all();

        $address = [];
        $raw = self::normalise((string) ($order->address['raw'] ?? ''));
        if (mb_strlen($raw) >= self::MIN_ADDRESS_LENGTH) {
            $address = $base()->where('customer_phone', '!=', $order->customerPhone)
                ->whereRaw("lower(regexp_replace(trim(address->>'raw'), '\\s+', ' ', 'g')) = ?", [$raw])->pluck('number')->all();
        }

        return [
            'phone' => array_values(array_map('strval', $phone)),
            'address' => array_values(array_map('strval', $address)),
        ];
    }

    private static function normalise(string $text): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($text)));
    }
}
