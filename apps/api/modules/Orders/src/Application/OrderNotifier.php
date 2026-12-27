<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Infrastructure\Models\Order;
use Throwable;

/**
 * Tells open inboxes that an order card changed (after commit), by its id. Lists, boards and counts follow the live area `orders`
 * (config/live.php), which costs the same however many orders move. So while hundreds do (an import, a bulk action) only the first
 * NAMED in two seconds are named.
 */
final class OrderNotifier
{
    private const int NAMED = 50;

    public function __construct(private readonly Realtime $realtime) {}

    public function changed(Order $order): void
    {
        $message = [[
            'channel' => 'inbox:'.$order->workspace_id,
            'data' => [
                'type' => 'order.updated',
                'id' => $order->id,
                'contact_id' => $order->contact_id,
                'status' => $order->status->value,
                'next_action' => $order->nextAction()?->value,
            ],
        ]];

        DB::afterCommit(function () use ($message, $order): void {
            if (self::named($order->workspace_id)) {
                $this->realtime->publish($message);
            }
        });
    }

    private static function named(string $workspaceId): bool
    {
        try {
            $key = 'order-events:'.$workspaceId.':'.intdiv(now()->getTimestamp(), 2);
            Cache::add($key, 0, 10);

            return (int) Cache::increment($key) <= self::NAMED;
        } catch (Throwable) {
            return true; // Redis is away: rather one message too many
        }
    }
}
