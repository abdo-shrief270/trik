<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use Modules\Commerce\Application\Connectors\Connectors;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Domain\OrderStatus;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * Queues a write-back when something happens to a store order *in Trik* (an agent, the confirmation
 * engine): a final confirmation or cancellation, a fixed address, or (Shopify) the order shipping. Changes that came
 * from the store itself (OrderChanged::origin set) are never written back, so the store's own webhooks can't loop.
 * The order's connector decides what to send (StoreConnector::writeBack).
 */
final class WriteBackListener
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly SandboxWorkspaces $sandbox,
        private readonly LabStores $lab,
        private readonly Connectors $connectors,
    ) {}

    public function orderChanged(OrderChanged $event): void
    {
        if ($event->origin !== null) {
            return;
        }

        $what = match (true) {
            $event->change === 'status_changed' && in_array($event->to, [OrderStatus::Confirmed, OrderStatus::Cancelled], true) => 'status',
            $event->change === 'status_changed' && $event->to === OrderStatus::Shipped => 'fulfillment',
            $event->change === 'address_fixed' => 'address',
            default => null,
        };
        if ($what === null) {
            return;
        }

        $source = $this->orders->find($event->orderId)?->source;
        $connector = $this->connectors->forSource($source);
        if ($connector === null) {
            return; // chat orders, or a source without a store
        }

        if ($this->sandbox->is($event->workspaceId)) {
            // System Lab (ADR 0014): what would have been written back, kept for the trace; never sent
            if ($what !== 'fulfillment' && in_array($source, ['shopify', 'easyorders', 'woocommerce'], true)) {
                $this->lab->recordWriteBack($event->workspaceId, $event->orderId, (string) $source, $what, $event->to?->value);
            }

            return;
        }

        $connector->writeBack($event->workspaceId, $event->orderId, $what);
    }
}
