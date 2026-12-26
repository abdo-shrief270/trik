<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WriteBack;

use Illuminate\Support\Facades\DB;
use Modules\Commerce\Infrastructure\Models\Store;

/**
 * What Trik last told a store about an order (commerce_order_writes), as a fingerprint: a note isn't added twice, and an
 * address the store changed since is recognised. Call inside the store's workspace.
 */
final class WriteLog
{
    /** @param 'address'|'items'|'payment' $what */
    public static function said(string $orderId, string $what, string $text): bool
    {
        return DB::table('commerce_order_writes')->where('order_id', $orderId)->where('what', $what)->value('fingerprint') === self::fingerprint($orderId, $text);
    }

    /** @param 'address'|'items'|'payment' $what */
    public static function record(Store $store, string $orderId, string $what, string $text): void
    {
        DB::table('commerce_order_writes')->upsert([[
            'workspace_id' => $store->workspace_id, 'store_id' => $store->id, 'order_id' => $orderId, 'what' => $what,
            'fingerprint' => self::fingerprint($orderId, $text), 'written_at' => now(),
        ]], ['order_id', 'what'], ['store_id', 'fingerprint', 'written_at']);
    }

    /** Salted with the order: the same address on two orders doesn't look the same here. */
    private static function fingerprint(string $orderId, string $text): string
    {
        return hash('sha256', $orderId.'|'.$text);
    }
}
