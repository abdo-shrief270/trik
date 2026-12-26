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
use Modules\Addresses\Domain\Currency;
use Modules\Commerce\Application\Catalog\Fields as F;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Application\WooCommerce\WooCommerceMapper;
use Modules\Commerce\Application\WriteBack\StoreAddressGuard;
use Modules\Commerce\Application\WriteBack\StoreNotes;
use Modules\Commerce\Application\WriteBack\TellsStore;
use Modules\Commerce\Application\WriteBack\WooItems;
use Modules\Commerce\Application\WriteBack\WriteLog;
use Modules\Commerce\Application\WriteBack\WriteRefused;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\WooCommerce\WooCommerceClient;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\OrderStatus;

/**
 * Tells WooCommerce what happened to one of its orders in Trik (#118), from the order's state when the job runs:
 *  - status (write_status):   confirmed → `processing` (commerce.woocommerce.confirmed_status), cancelled → `cancelled`,
 *                             with a private order note saying Trik did it;
 *  - address (write_address): the fixed address on the order (and in a private note), unless it was changed there too;
 *  - items (write_items):     what was changed with the customer, on the order itself (WooItems);
 *  - payment (write_payment): WooCommerce has no partial payment: a private note and two custom fields
 *                             (trik_amount_paid, trik_amount_to_collect) say what is left for the courier.
 * The order.updated webhook WooCommerce then sends is a store change, never written back (no loop).
 */
final class WriteBackWooCommerceOrder implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use TellsStore;

    public int $tries = 10;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    /** @param 'status'|'address'|'items'|'payment' $what */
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

    public function handle(TenantContext $context, OrderReader $orders, WooCommerceClient $client, WooCommerceMapper $mapper, ManageOrder $manage): void
    {
        $context->run($this->workspaceId, fn () => $this->inTurn(function () use ($orders, $client, $mapper, $manage): void {
            $order = $orders->find($this->orderId);
            if ($order === null || $order->source !== 'woocommerce' || $order->externalId === null) {
                return;
            }
            $storeId = DB::table('commerce_order_versions')->where('external_id', $order->externalId)->value('store_id');
            $store = is_string($storeId) ? Store::query()->find($storeId) : null;
            if ($store === null || $store->status !== StoreStatus::Active || $store->access_token === null) {
                $this->disconnected($store, $order);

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
                    $done = $this->address($client, $store, $id, $order, $address);
                }

                if ($this->what === 'items' && $store->setting('write_items') && ($edit = $orders->itemsEdit($order->id)) !== null) {
                    $written = (new WooItems($client, $mapper))->write($store, $id, $edit);
                    self::supersede($store->id, $order->externalId, $written['updated_at']);
                    $manage->itemsSynced($order->id, $edit);
                    $done = $written['changed'] ? 'items' : null;
                }

                if ($this->what === 'payment' && $store->setting('write_payment') && $order->amountPaid > 0) {
                    $client->put($store, "orders/{$id}", ['meta_data' => [
                        ['key' => 'trik_amount_paid', 'value' => Currency::plain($order->amountPaid, $order->currency)],
                        ['key' => 'trik_amount_to_collect', 'value' => Currency::plain($order->codAmount, $order->currency)],
                    ]]);
                    $done = $this->note($client, $store, $id, $order->id, 'payment', StoreNotes::payment($order)) ? 'payment-note' : null;
                }
            } catch (WriteRefused $e) {
                StoreHealth::recovered($store);
                $this->refused($order->id, 'woocommerce', $e);

                return;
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
        }));
    }

    /** The parts the order's address was read from (delivery, else billing), and a note. Null: it was there already. */
    private function address(WooCommerceClient $client, Store $store, int $id, OrderSnapshot $order, Address $address): ?string
    {
        $now = F::arr($client->get($store, "orders/{$id}")['body']);
        $shipping = F::arr($now['shipping'] ?? null);
        $billing = F::arr($now['billing'] ?? null);
        $delivery = ($shipping['address_1'] ?? '') !== '';
        $from = $delivery ? $shipping : $billing;
        $line2 = implode('، ', array_filter([
            $address->floor === null ? null : 'الدور '.$address->floor,
            $address->apartment === null ? null : 'شقة '.$address->apartment,
            $address->landmark,
        ]));
        $target = [implode('، ', array_filter([$address->street, $address->building === null ? null : 'عمارة '.$address->building])), $line2 === '' ? null : $line2, $address->area];
        $part = fn (string $k): ?string => F::str($from[$k] ?? null, 200);
        if ((F::money($now['total_tax'] ?? null, $order->currency) ?? 0) > 0) {
            // WooCommerce would work the taxes out again for the new address: the total the customer agreed to could change
            return $this->note($client, $store, $id, $order->id, null, 'تريك: العنوان اتصلّح ← '.$address->line()) ? 'address-note' : null;
        }
        if (StoreAddressGuard::mayReplace($order->id, $address->raw, [$part('address_1'), $part('address_2'), $part('city'), $part('state')], $target)) {
            $new = ['address_1' => $target[0], 'address_2' => (string) $target[1], 'city' => (string) $target[2], 'country' => $address->countryCode(),
                // WooCommerce's Egyptian states are "EG" and the governorate; elsewhere the old one would be wrong
                'state' => $address->governorate === null ? '' : 'EG'.$address->governorate->value];
            // a shop that delivers to the billing address shows only that one: both, so nobody reads the old one
            $client->put($store, "orders/{$id}", $delivery ? ['shipping' => $new] : [
                'billing' => $new, 'shipping' => ['first_name' => (string) F::str($billing['first_name'] ?? null), 'last_name' => (string) F::str($billing['last_name'] ?? null), ...$new],
            ]);
            WriteLog::record($store, $order->id, 'address', StoreAddressGuard::written($target));
        } elseif (WriteLog::said($order->id, 'address', StoreAddressGuard::written($target)) === false) {
            return null; // somebody typed the same there
        }

        return $this->note($client, $store, $id, $order->id, null, 'تريك: العنوان اتصلّح ← '.$address->line()) ? 'address' : null;
    }

    /**
     * A private note, once: WooCommerce is asked what it has, so a retry after an answer that got lost doesn't repeat it.
     *
     * @param  'items'|'payment'|null  $what  what it says, when only its latest text counts
     */
    private function note(WooCommerceClient $client, Store $store, int $id, string $orderId, ?string $what, string $text): bool
    {
        if ($what !== null && WriteLog::said($orderId, $what, $text)) {
            return false;
        }
        // newest first
        $last = null;
        foreach (F::list($client->get($store, "orders/{$id}/notes")['body']) as $n) {
            $note = trim(html_entity_decode(strip_tags((string) F::str($n['note'] ?? null, 5000)), ENT_QUOTES | ENT_HTML5));
            if (str_starts_with($note, mb_substr($text, 0, 15))) {
                $last = $note;
                break;
            }
        }
        $new = $last !== $text;
        if ($new) {
            $client->post($store, "orders/{$id}/notes", ['note' => $text, 'customer_note' => false]);
        }
        if ($what !== null) {
            WriteLog::record($store, $orderId, $what, $text);
        }

        return $new;
    }
}
