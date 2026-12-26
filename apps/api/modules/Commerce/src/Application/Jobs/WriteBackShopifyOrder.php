<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Domain\Address;
use Modules\Commerce\Application\Shopify\ShopifyCallFailed;
use Modules\Commerce\Application\Shopify\ShopifyQueries;
use Modules\Commerce\Application\Shopify\ShopifyTokens;
use Modules\Commerce\Application\WriteBack\ShopifyItems;
use Modules\Commerce\Application\WriteBack\ShopifyPayment;
use Modules\Commerce\Application\WriteBack\StoreAddressGuard;
use Modules\Commerce\Application\WriteBack\TellsStore;
use Modules\Commerce\Application\WriteBack\WriteLog;
use Modules\Commerce\Application\WriteBack\WriteRefused;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Shopify\ShopifyAdminClient;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\OrderStatus;

/**
 * Tells Shopify what happened to one of its orders in Trik (#116, #344), from the order's state when the job
 * runs, so a burst of changes collapses into one write of the latest state:
 *  - status:  confirmed → tag trik-confirmed; cancelled → tag trik-cancelled, and (if the seller opted in)
 *             cancel the order in Shopify, restocking it, without a refund or an email to the customer;
 *  - address: a fixed address replaces the shipping address, keeping the name, phone and postcode Shopify has;
 *  - fulfillment (#116, opt-in `write_fulfillment`): the order shipped in Trik with a tracking number → its open
 *             fulfilment orders are fulfilled in Shopify with that tracking, without emailing the customer;
 *  - items (`write_items`): what was changed with the customer, as one order edit (ShopifyItems);
 *  - payment (`write_payment`): what the customer paid through Trik, as a payment or a note (ShopifyPayment).
 * A change somebody made in Shopify meanwhile (its items, its address) is never overwritten: the timeline says so.
 * Each write lands on the order timeline (store_updated / store_update_failed). Shopify's resulting
 * orders/updated webhook comes back as a store change, which never triggers a write (no loop).
 */
final class WriteBackShopifyOrder implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use TellsStore;

    public const TAG_CONFIRMED = 'trik-confirmed';

    public const TAG_CANCELLED = 'trik-cancelled';

    public int $tries = 10;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    /** @param 'status'|'address'|'fulfillment'|'items'|'payment' $what */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $orderId,
        public readonly string $what,
    ) {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return "commerce-writeback:{$this->orderId}:{$this->what}";
    }

    /** @return list<object> */
    public function middleware(): array
    {
        // credentials no key can read (#362) don't get better with retries: fail now, once
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(TenantContext $context, OrderReader $orders, ShopifyAdminClient $client, ShopifyTokens $tokens, ManageOrder $manage): void
    {
        $itemsWritten = false;
        $context->run($this->workspaceId, fn () => $this->inTurn(function () use ($orders, $client, $tokens, $manage, &$itemsWritten): void {
            $order = $orders->find($this->orderId);
            if ($order === null || $order->source !== 'shopify' || $order->externalId === null) {
                return;
            }

            $storeId = DB::table('commerce_order_versions')->where('external_id', $order->externalId)->value('store_id');
            $store = is_string($storeId) ? Store::query()->find($storeId) : null;
            if ($store === null || $store->status !== StoreStatus::Active || $store->access_token === null) {
                $this->disconnected($store, $order);

                return;
            }

            $shop = ShopDomain::fromShopify($store->shop_domain);
            $gid = 'gid://shopify/Order/'.$order->externalId;

            try {
                $token = $tokens->for($store);
                $done = match ($this->what) {
                    'address' => $this->address($client, $shop, $token, $store, $gid, $order),
                    'fulfillment' => $this->fulfillment($client, $shop, $token, $store, $gid, $order),
                    'items' => $this->items($client, $shop, $token, $store, $gid, $order, $orders, $manage),
                    'payment' => $store->setting('write_payment') && $order->amountPaid > 0 ? (new ShopifyPayment($this->caller($client, $shop, $token)))->write($gid, $order) : [],
                    default => $this->status($client, $shop, $token, $store, $gid, $order),
                };
            } catch (WriteRefused $e) {
                StoreHealth::recovered($store);
                $this->refused($order->id, 'shopify', $e);

                return;
            } catch (ShopifyCallFailed $e) {
                if ($e->retryAfter === null && ! $e->unauthorized) {
                    // Shopify refused it (bad input, missing scope): retrying won't help. Shown on the order, reported.
                    OrderTimeline::add($order->id, 'store_update_failed', null, ['store' => 'shopify', 'what' => $this->what, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                    report($e);

                    return;
                }
                StoreHealth::afterFailure($store, $e, $this); // throttled / unavailable: later; token revoked: uninstalled

                return;
            }

            StoreHealth::recovered($store);
            if ($done !== []) {
                OrderTimeline::add($order->id, 'store_updated', null, ['store' => 'shopify', 'what' => $done]);
            }
            $itemsWritten = $done === ['items'] && $order->amountPaid > 0;
        }));
        if ($itemsWritten) {
            // another worker may have looked at the money while Shopify still had the old total: once more, on the new one
            self::dispatch($this->workspaceId, $this->orderId, 'payment');
        }
    }

    /** @return list<string> what was written */
    private function status(ShopifyAdminClient $client, ShopDomain $shop, #[\SensitiveParameter] string $token, Store $store, string $gid, OrderSnapshot $order): array
    {
        $tags = match ($order->status) {
            OrderStatus::Confirmed, OrderStatus::ReadyToShip => [self::TAG_CONFIRMED, self::TAG_CANCELLED],
            OrderStatus::Cancelled => [self::TAG_CANCELLED, self::TAG_CONFIRMED],
            default => null,
        };
        if ($tags === null) {
            return [];
        }

        $done = [];

        if ($store->setting('tag_orders')) {
            $this->userErrors($client->graphql($shop, $token, ShopifyQueries::TAGS_ADD, ['id' => $gid, 'tags' => [$tags[0]]], 10), 'tagsAdd');
            $this->userErrors($client->graphql($shop, $token, ShopifyQueries::TAGS_REMOVE, ['id' => $gid, 'tags' => [$tags[1]]], 10), 'tagsRemove');
            $done[] = 'tag:'.$tags[0];
        }

        if ($order->status === OrderStatus::Cancelled && $store->setting('cancel_in_store')) {
            $current = $client->graphql($shop, $token, ShopifyQueries::ORDER_SHIPPING_ADDRESS, ['id' => $gid], 5);
            if (data_get($current, 'order.cancelledAt') === null) {
                $result = $client->graphql($shop, $token, ShopifyQueries::ORDER_CANCEL, ['orderId' => $gid, 'staffNote' => 'Cancelled in Trik'], 10);
                $this->userErrors($result, 'orderCancel', 'orderCancelUserErrors');
                $done[] = 'cancelled';
            }
        }

        return $done;
    }

    /** @return list<string> */
    private function address(ShopifyAdminClient $client, ShopDomain $shop, #[\SensitiveParameter] string $token, Store $store, string $gid, OrderSnapshot $order): array
    {
        $address = Address::fromArray($order->address);
        if (! $store->setting('write_address') || ! $order->addressFixed || ! $address->isDeliverable()) {
            return [];
        }

        $line1 = implode('، ', array_filter([$address->street, $address->building === null ? null : 'عمارة '.$address->building]));
        $line2 = implode('، ', array_filter([
            $address->floor === null ? null : 'الدور '.$address->floor,
            $address->apartment === null ? null : 'شقة '.$address->apartment,
            $address->landmark,
        ]));

        $current = (array) data_get($client->graphql($shop, $token, ShopifyQueries::ORDER_SHIPPING_ADDRESS, ['id' => $gid], 5), 'order.shippingAddress', []);
        $part = fn (string $k): ?string => is_string($current[$k] ?? null) && trim($current[$k]) !== '' ? trim($current[$k]) : null;
        $target = [mb_substr($line1, 0, 255), $line2 === '' ? null : mb_substr($line2, 0, 255), $address->area];
        if (! StoreAddressGuard::mayReplace($order->id, $address->raw, [$part('address1'), $part('address2'), $part('city'), $part('province')], $target)) {
            return []; // there already: a retry, or somebody typed the same
        }

        $input = array_filter([
            // kept from Shopify: orderUpdate replaces the whole address
            'firstName' => $current['firstName'] ?? null,
            'lastName' => $current['lastName'] ?? null,
            'phone' => $current['phone'] ?? null,
            'zip' => $current['zip'] ?? null,
            'company' => $current['company'] ?? null,
            // from Trik
            'address1' => $target[0],
            'address2' => $target[1],
            'city' => $target[2],
            // Egypt's governorate code; in the Gulf (#296) Shopify has provinces only for the UAE (the emirate: DU, AZ…)
            'provinceCode' => $address->governorate->value ?? ($address->countryCode() === 'AE' && $address->region !== null ? substr($address->region, 3) : null),
            'countryCode' => $address->countryCode(),
        ], fn (mixed $v): bool => $v !== null && $v !== '');

        $this->userErrors($client->graphql($shop, $token, ShopifyQueries::ORDER_UPDATE, ['input' => ['id' => $gid, 'shippingAddress' => $input]], 10), 'orderUpdate');
        WriteLog::record($store, $order->id, 'address', StoreAddressGuard::written($target));

        return ['address'];
    }

    /** @return list<string> */
    private function items(ShopifyAdminClient $client, ShopDomain $shop, #[\SensitiveParameter] string $token, Store $store, string $gid, OrderSnapshot $order, OrderReader $orders, ManageOrder $manage): array
    {
        $edit = $orders->itemsEdit($order->id);
        if ($edit === null || ! $store->setting('write_items')) {
            return []; // Shopify has them, or the order shipped or closed meanwhile
        }
        if (! in_array('write_order_edits', $store->grantedScopes(), true)) {
            throw new WriteRefused(WriteRefused::SCOPE, 'The seller has to approve write_order_edits: connect the store again.');
        }
        $written = (new ShopifyItems($this->caller($client, $shop, $token)))->write($gid, $edit);
        self::supersede($store->id, (string) $order->externalId, $written['updated_at']);
        $manage->itemsSynced($order->id, $edit);

        return $written['changed'] ? ['items'] : [];
    }

    /** @return Closure(string, array<string, mixed>, string): array<string, mixed> */
    private function caller(ShopifyAdminClient $client, ShopDomain $shop, #[\SensitiveParameter] string $token): Closure
    {
        return function (string $document, array $variables, string $mutation) use ($client, $shop, $token): array {
            $data = $client->graphql($shop, $token, $document, $variables, 20);
            if ($mutation !== '') {
                $this->userErrors($data, $mutation);
            }

            return $data;
        };
    }

    /** @return list<string> */
    private function fulfillment(ShopifyAdminClient $client, ShopDomain $shop, #[\SensitiveParameter] string $token, Store $store, string $gid, OrderSnapshot $order): array
    {
        if (! $store->setting('write_fulfillment') || $order->status !== OrderStatus::Shipped || $order->trackingNumber === null) {
            return [];
        }

        $open = array_values(array_filter(
            (array) data_get($client->graphql($shop, $token, ShopifyQueries::FULFILLMENT_ORDERS, ['id' => $gid], 10), 'order.fulfillmentOrders.nodes', []),
            fn (mixed $fo): bool => in_array(data_get($fo, 'status'), ['OPEN', 'IN_PROGRESS', 'SCHEDULED'], true),
        ));
        if ($open === []) {
            return []; // fulfilled in Shopify already (or nothing to ship)
        }

        $this->userErrors($client->graphql($shop, $token, ShopifyQueries::FULFILLMENT_CREATE, ['fulfillment' => [
            'lineItemsByFulfillmentOrder' => array_map(fn (mixed $fo): array => ['fulfillmentOrderId' => (string) data_get($fo, 'id')], $open),
            'trackingInfo' => array_filter(['number' => $order->trackingNumber, 'url' => $order->trackingUrl, 'company' => $order->courier], fn (?string $v): bool => $v !== null && $v !== ''),
            'notifyCustomer' => false,
        ]], 10), 'fulfillmentCreate');

        return ['fulfillment'];
    }

    /** @param array<string, mixed> $data */
    private function userErrors(array $data, string $field, string $errorsKey = 'userErrors'): void
    {
        $errors = (array) data_get($data, "{$field}.{$errorsKey}", []);
        if ($errors !== []) {
            $messages = array_map(fn (mixed $e): string => (string) data_get($e, 'message', 'error'), $errors);

            throw new ShopifyCallFailed("Shopify refused {$field}: ".mb_substr(implode('; ', $messages), 0, 300));
        }
    }
}
