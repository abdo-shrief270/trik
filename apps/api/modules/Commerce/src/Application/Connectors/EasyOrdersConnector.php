<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Connectors;

use Illuminate\Support\Str;
use Modules\Commerce\Application\Jobs\RefreshEasyOrdersOrder;
use Modules\Commerce\Application\Jobs\WriteBackEasyOrdersOrder;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreWebhookEvent;

/** EasyOrders (#117): authorized-app install, unsigned webhooks read back with the store's key, status / note back. */
final class EasyOrdersConnector implements StoreConnector
{
    public function platform(): Platform
    {
        return Platform::EasyOrders;
    }

    public function capabilities(): array
    {
        return ['orders_in', 'status_out', 'api_keys', 'webhooks_out'];
    }

    /** EasyOrders deliveries are only a hint which order changed: it is read back with the store's key. */
    public function handle(StoreWebhookEvent $event, Store $store): string
    {
        if ($store->status !== StoreStatus::Active) {
            return 'ignored:store-inactive';
        }
        $orderId = $event->payload['order_id'] ?? $event->payload['id'] ?? null;
        if (! is_string($orderId) || ! Str::isUuid($orderId)) {
            return 'skipped:no-order';
        }
        RefreshEasyOrdersOrder::dispatch($store->workspace_id, $store->id, strtolower($orderId))->afterCommit();

        return 'refresh-queued';
    }

    public function writeBack(string $workspaceId, string $orderId, string $what): void
    {
        if ($what !== 'fulfillment') {
            WriteBackEasyOrdersOrder::dispatch($workspaceId, $orderId, $what);
        }
    }

    public function backfill(Store $store): void
    {
        throw new BackfillUnsupported;
    }
}
