<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Outbound;

use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\StoreApi\StoreApiMapper;
use Modules\Commerce\Domain\Platform;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Application\OrderReader;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * Turns order changes into a store's outbound webhook events (#121), after commit:
 *  - order.created:          the order was recorded in Trik (its Trik id and number, also for the store's own pushes);
 *  - order.status_changed:   a status change made in Trik (an agent, the confirmation engine, a courier, Google Sheets);
 *  - order.address_fixed:    the address was fixed in Trik;
 *  - order.items_changed:    items, delivery fee or discount were changed in Trik (with the customer, an accepted add-on);
 *  - order.payment_changed:  the customer paid a deposit or online through Trik: `amount_to_collect` went down;
 *  - order.delivery_changed: where the parcel is, unless the store itself said so.
 * Changes the store made itself (OrderChanged::origin = its platform) are not echoed back. System Lab workspaces never
 * call out. Nothing is read unless the workspace has an active endpoint (one indexed lookup per change). Order events
 * are published inside the order's transaction: the event is queued after it commits (never for a rolled-back change,
 * and the store's order version row is there by then).
 */
final class OutboundWebhookListener
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly OutboundWebhooks $webhooks,
        private readonly SandboxWorkspaces $sandbox,
    ) {}

    public function orderChanged(OrderChanged $e): void
    {
        $event = match (true) {
            $e->change === 'created' => 'order.created',
            $e->change === 'status_changed' && $e->origin === null => 'order.status_changed',
            $e->change === 'address_fixed' && $e->origin === null => 'order.address_fixed',
            $e->change === 'updated' && $e->part === 'items' && $e->origin === null => 'order.items_changed',
            $e->change === 'updated' && $e->part === 'payment' && $e->origin === null => 'order.payment_changed',
            default => null,
        };
        if ($event !== null) {
            $this->send($e->workspaceId, $e->orderId, $event, $e->from?->value, null);
        }
    }

    public function deliveryChanged(OrderDeliveryChanged $e): void
    {
        $this->send($e->workspaceId, $e->orderId, 'order.delivery_changed', null, $e->by);
    }

    private function send(string $workspaceId, string $orderId, string $event, ?string $previous, ?string $by): void
    {
        DB::afterCommit(fn () => $this->enqueue($workspaceId, $orderId, $event, $previous, $by));
    }

    private function enqueue(string $workspaceId, string $orderId, string $event, ?string $previous, ?string $by): void
    {
        if (! DB::table('commerce_webhook_endpoints')->where('active', true)->exists() || $this->sandbox->is($workspaceId)) {
            return;
        }
        $order = $this->orders->find($orderId);
        if ($order === null || $order->externalId === null || Platform::tryFrom((string) $order->source) === null || $by === $order->source) {
            return;
        }
        $storeId = DB::table('commerce_order_versions')->where('external_id', $order->externalId)->value('store_id');
        if (! is_string($storeId)) {
            return;
        }
        $this->webhooks->enqueue($storeId, $event, array_filter(['order' => StoreApiMapper::present($order, $this->orders->lines($orderId)), 'previous_status' => $previous], fn (mixed $v): bool => $v !== null));
    }
}
