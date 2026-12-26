<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Connectors;

use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\WriteBack\WriteRefused;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreWebhookEvent;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderTimeline;

/**
 * A seller's own store (#121): it pushes orders, products, customers and carts through the store API with a store
 * API key, and hears back through signed outbound webhooks (OutboundWebhooks). Nothing to pull, nothing to call.
 */
final class CustomConnector implements StoreConnector
{
    public function __construct(private readonly OrderReader $orders) {}

    public function platform(): Platform
    {
        return Platform::Custom;
    }

    public function capabilities(): array
    {
        return ['orders_in', 'products', 'customers', 'carts', 'api_keys', 'webhooks_out'];
    }

    public function handle(StoreWebhookEvent $event, Store $store): string
    {
        return 'ignored:topic'; // custom stores push through the store API, not inbound webhooks
    }

    public function writeBack(string $workspaceId, string $orderId, string $what): void
    {
        // the store hears about changes through its webhook endpoints (OutboundWebhookListener); one that never asked for
        // these events would go on with the old items or the full amount, so the order says it wasn't told
        $event = match ($what) {
            'items' => 'order.items_changed',
            'payment' => 'order.payment_changed',
            default => null,
        };
        $externalId = $event === null ? null : $this->orders->find($orderId)?->externalId;
        if ($event === null || $externalId === null) {
            return;
        }
        $told = DB::table('commerce_webhook_endpoints as e')->join('commerce_order_versions as v', 'v.store_id', '=', 'e.store_id')
            ->where('v.external_id', $externalId)->where('e.active', true)->whereJsonContains('e.events', $event)->exists();
        if (! $told) {
            OrderTimeline::add($orderId, 'store_update_failed', null, ['store' => 'custom', 'what' => $what, 'reason' => WriteRefused::NO_WEBHOOK]);
        }
    }

    public function backfill(Store $store): void
    {
        throw new BackfillUnsupported;
    }
}
