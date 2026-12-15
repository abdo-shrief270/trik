<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Connectors;

use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreWebhookEvent;

/**
 * A seller's own store (#121): it pushes orders, products, customers and carts through the store API with a store
 * API key, and hears back through signed outbound webhooks (OutboundWebhooks). Nothing to pull, nothing to call.
 */
final class CustomConnector implements StoreConnector
{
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
        // the store hears about changes through its webhook endpoints (OutboundWebhookListener)
    }

    public function backfill(Store $store): void
    {
        throw new BackfillUnsupported;
    }
}
