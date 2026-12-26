<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Modules\Orders\Infrastructure\Models\OrderEvent;

final class OrderTimeline
{
    /** @param array<string, mixed>|null $data */
    public static function add(string $orderId, string $type, ?string $actorId = null, ?array $data = null): void
    {
        OrderEvent::query()->create(['order_id' => $orderId, 'type' => $type, 'actor_id' => $actorId, 'data' => $data]);
    }

    /** Is there an entry of this type on the order's timeline? */
    public static function has(string $orderId, string $type): bool
    {
        return OrderEvent::query()->where('order_id', $orderId)->where('type', $type)->exists();
    }

    /** @return array<string, mixed>|null what the newest entry of this type says */
    public static function latest(string $orderId, string $type): ?array
    {
        return OrderEvent::query()->where('order_id', $orderId)->where('type', $type)->orderByDesc('created_at')->orderByDesc('id')->first()?->data;
    }
}
