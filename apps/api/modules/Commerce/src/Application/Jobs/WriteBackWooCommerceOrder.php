<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Domain\Address;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\WooCommerce\WooCommerceClient;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\OrderStatus;

/**
 * Tells WooCommerce what happened to one of its orders in Trik (#118), from the order's state when the job runs:
 *  - status (write_status):   confirmed → `processing` (commerce.woocommerce.confirmed_status), cancelled → `cancelled`,
 *                             with a private order note saying Trik did it;
 *  - address (write_address): a private order note with the fixed address.
 * The order.updated webhook WooCommerce then sends is a store change, never written back (no loop).
 */
final class WriteBackWooCommerceOrder implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 8;

    public int $uniqueFor = 300;

    /** @param 'status'|'address' $what */
    public function __construct(public readonly string $workspaceId, public readonly string $orderId, public readonly string $what)
    {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return "commerce-woocommerce-writeback:{$this->orderId}:{$this->what}";
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(TenantContext $context, OrderReader $orders, WooCommerceClient $client): void
    {
        $context->run($this->workspaceId, function () use ($orders, $client): void {
            $order = $orders->find($this->orderId);
            if ($order === null || $order->source !== 'woocommerce' || $order->externalId === null) {
                return;
            }
            $storeId = DB::table('commerce_order_versions')->where('external_id', $order->externalId)->value('store_id');
            $store = is_string($storeId) ? Store::query()->find($storeId) : null;
            if ($store === null || $store->status !== StoreStatus::Active || $store->access_token === null) {
                return;
            }
            $id = (int) Store::storeOrderId($order->externalId);

            try {
                $done = null;
                if ($this->what === 'status' && $store->setting('write_status')) {
                    $status = match ($order->status) {
                        OrderStatus::Confirmed => (string) config('commerce.woocommerce.confirmed_status', 'processing'),
                        OrderStatus::Cancelled => 'cancelled',
                        default => null,
                    };
                    if ($status !== null) {
                        $client->put($store, "orders/{$id}", ['status' => $status]);
                        $client->post($store, "orders/{$id}/notes", ['note' => $order->status === OrderStatus::Confirmed ? 'تريك: الطلب اتأكد مع العميل على WhatsApp.' : 'تريك: الطلب اتلغى.', 'customer_note' => false]);
                        $done = 'status:'.$status;
                    }
                }

                $address = Address::fromArray($order->address);
                if ($this->what === 'address' && $store->setting('write_address') && $order->addressFixed && $address->isDeliverable()) {
                    $client->post($store, "orders/{$id}/notes", ['note' => 'تريك: العنوان اتصلّح ← '.$address->line(), 'customer_note' => false]);
                    $done = 'address-note';
                }
            } catch (StoreCallFailed $e) {
                if ($e->retryAfter === null && ! $e->unauthorized) {
                    OrderTimeline::add($order->id, 'store_update_failed', null, ['store' => 'woocommerce', 'what' => $this->what, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                    StoreHealth::failed($store, $e->reason ?? 'store-error', $e->getMessage());

                    return;
                }
                StoreHealth::afterFailure($store, $e, $this);

                return;
            }

            if ($done !== null) {
                OrderTimeline::add($order->id, 'store_updated', null, ['store' => 'woocommerce', 'what' => [$done]]);
                StoreHealth::ok($store);
            }
        });
    }
}
