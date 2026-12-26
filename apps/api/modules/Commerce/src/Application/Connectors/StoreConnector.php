<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Connectors;

use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreWebhookEvent;

/**
 * What every store connector plugs into (WP11). The shared machinery stays outside the connectors:
 *  - inbound deliveries are stored once (AcceptStoreWebhook: idempotent per store + delivery id) and drained on the queue
 *    (ProcessStoreWebhooks: per workspace, SKIP LOCKED, retries, parked after 5 attempts), which calls handle();
 *  - orders go through ImportStoreOrder (versioned by the store's updated_at, locked per order) into RecordOrder;
 *    products, customers and carts through StoreCatalog (versioned the same way);
 *  - write-back is triggered by WriteBackListener for changes made in Trik only (no loops), which calls writeBack();
 *  - health (StoreHealth: last sync, last error code), per-store call budgets (StoreCallBudget) and SSRF-checked calls
 *    to addresses sellers type (App\Support\Http\SafeUrl).
 */
interface StoreConnector
{
    /** orders_in, status_out, backfill, products, customers, carts, fulfillment_out, orders_out, status_in, api_keys, webhooks_out */
    public const CAPABILITIES = ['orders_in', 'status_out', 'backfill', 'products', 'customers', 'carts', 'fulfillment_out', 'orders_out', 'status_in', 'api_keys', 'webhooks_out'];

    public function platform(): Platform;

    /** @return list<string> what this connector does (a subset of CAPABILITIES), for the settings screen */
    public function capabilities(): array;

    /** One stored delivery, inside the store's workspace and a transaction. Returns the outcome kept on the delivery. */
    public function handle(StoreWebhookEvent $event, Store $store): string;

    /**
     * Queues telling the store about a change made in Trik, from the order's state when the job runs.
     *
     * @param  'status'|'address'|'fulfillment'|'items'|'payment'  $what
     */
    public function writeBack(string $workspaceId, string $orderId, string $what): void;

    /** Starts importing past orders (or a sync). @throws BackfillUnsupported */
    public function backfill(Store $store): void;
}
