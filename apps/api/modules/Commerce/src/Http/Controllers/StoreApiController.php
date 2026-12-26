<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Modules\Commerce\Application\Catalog\StoreCatalog;
use Modules\Commerce\Application\ImportStoreOrder;
use Modules\Commerce\Application\Shopify\UnmappableOrder;
use Modules\Commerce\Application\StoreApi\StoreApiIdempotency;
use Modules\Commerce\Application\StoreApi\StoreApiMapper;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Http\Middleware\AuthenticateStoreKey;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreApiKey;
use Modules\Orders\Application\OrderReader;

/**
 * The store API (#121), for a seller's own store or the WooCommerce plugin, authenticated by AuthenticateStoreKey
 * (which runs the request inside the store's workspace). Guide: docs/guides/en/custom-store-api.md.
 */
final class StoreApiController
{
    private const MONEY = ['integer', 'min:0', 'max:100000000'];

    public function __construct(private readonly StoreApiMapper $mapper, private readonly StoreCatalog $catalog) {}

    public function ping(Request $request): JsonResponse
    {
        $store = $this->store($request);
        /** @var StoreApiKey $key */
        $key = $request->attributes->get(AuthenticateStoreKey::KEY);

        return response()->json(['data' => ['store' => ['id' => $store->id, 'name' => $store->name, 'platform' => $store->platform->value], 'scopes' => array_values($key->scopes)]]);
    }

    public function pushOrder(Request $request, StoreApiIdempotency $idempotency, ImportStoreOrder $import, OrderReader $orders): JsonResponse
    {
        $store = $this->store($request);
        if ($store->platform !== Platform::Custom) {
            throw Problem::conflict('orders-through-platform', 'Orders of this store arrive from its platform; only custom stores send orders here.');
        }

        return $idempotency->run($request, $store->id, function () use ($request, $store, $import, $orders): JsonResponse {
            $data = $this->validate($request->all(), [
                'external_id' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9._:-]+$/'],
                'number' => ['sometimes', 'string', 'max:32'],
                'placed_at' => ['sometimes', 'date'], 'updated_at' => ['sometimes', 'date'],
                'customer' => ['required', 'array:phone,name'], 'customer.phone' => ['required', 'string', 'max:32'], 'customer.name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'address' => ['sometimes', 'array:line,governorate,area,street'], 'address.line' => ['sometimes', 'nullable', 'string', 'max:500'],
                'address.governorate' => ['sometimes', 'nullable', 'string', 'max:60'], 'address.area' => ['sometimes', 'nullable', 'string', 'max:120'], 'address.street' => ['sometimes', 'nullable', 'string', 'max:200'],
                'items' => ['required', 'array', 'min:1', 'max:100'], 'items.*' => ['array:title,quantity,unit_price,sku,variant,product_id'],
                'items.*.title' => ['required', 'string', 'max:255'], 'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'], 'items.*.unit_price' => ['required', ...self::MONEY],
                'items.*.sku' => ['sometimes', 'nullable', 'string', 'max:100'], 'items.*.variant' => ['sometimes', 'nullable', 'string', 'max:255'], 'items.*.product_id' => ['sometimes', 'nullable', 'string', 'max:64'],
                'shipping' => ['sometimes', ...self::MONEY], 'discount' => ['sometimes', ...self::MONEY], 'total' => ['sometimes', ...self::MONEY],
                'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'], 'payment_method' => ['sometimes', 'in:cod,prepaid'],
                'status' => ['sometimes', 'in:cancelled,shipped,delivered,returned'], 'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'tracking' => ['sometimes', 'array:courier,number,url'], 'tracking.courier' => ['sometimes', 'nullable', 'string', 'max:60'],
                'tracking.number' => ['sometimes', 'nullable', 'string', 'max:100'], 'tracking.url' => ['sometimes', 'nullable', 'url:https,http', 'max:500'],
            ], ['external_id', 'number', 'placed_at', 'updated_at', 'customer', 'address', 'items', 'shipping', 'discount', 'total', 'currency', 'payment_method', 'status', 'note', 'tracking']);

            try {
                $mapped = $this->mapper->order($data, $store);
                $existed = $orders->findByExternal('custom', $mapped->externalId) !== null;
                $result = $import->handle($store->id, $mapped);
            } catch (UnmappableOrder $e) {
                throw Problem::unprocessable('invalid-order', $e->getMessage(), ['reason' => $e->reason]);
            } catch (\InvalidArgumentException $e) {
                throw Problem::unprocessable('invalid-order', $e->getMessage());
            }
            $order = $orders->findByExternal('custom', $mapped->externalId) ?? throw Problem::notFound('order-not-found', 'The order was not recorded.');

            return response()->json(['data' => [...StoreApiMapper::present($order, $orders->lines($order->id)), 'result' => $result]], $existed ? 200 : 201);
        });
    }

    public function order(Request $request, string $external_id, OrderReader $orders): JsonResponse
    {
        $store = $this->store($request);
        $order = strlen($external_id) <= 50 ? $orders->findByExternal($store->platform === Platform::Custom ? 'custom' : $store->platform->value, $store->orderKey($external_id)) : null;
        if ($order === null) {
            throw Problem::notFound('order-not-found', 'No order with this id from your store.');
        }

        return response()->json(['data' => StoreApiMapper::present($order, $orders->lines($order->id))]);
    }

    public function products(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $data = $this->validate($request->all(), [
            'products' => ['required', 'array', 'min:1', 'max:100'],
            'products.*' => ['array:external_id,title,sku,price,currency,stock,status,image_url,url,updated_at,variants'],
            'products.*.external_id' => ['required', 'string', 'max:64'], 'products.*.title' => ['required', 'string', 'max:500'],
            'products.*.sku' => ['sometimes', 'nullable', 'string', 'max:100'], 'products.*.price' => ['sometimes', 'nullable', ...self::MONEY],
            'products.*.currency' => ['sometimes', 'nullable', 'regex:/^[A-Z]{3}$/'], 'products.*.stock' => ['sometimes', 'nullable', 'integer', 'min:-1000000', 'max:100000000'],
            'products.*.status' => ['sometimes', 'in:active,draft,archived,deleted'], 'products.*.image_url' => ['sometimes', 'nullable', 'url:https,http', 'max:1000'],
            'products.*.url' => ['sometimes', 'nullable', 'url:https,http', 'max:1000'], 'products.*.updated_at' => ['sometimes', 'date'],
            'products.*.variants' => ['sometimes', 'array', 'max:100'], 'products.*.variants.*' => ['array:external_id,title,sku,price,stock'],
            'products.*.variants.*.external_id' => ['required', 'string', 'max:64'], 'products.*.variants.*.title' => ['required', 'string', 'max:255'],
            'products.*.variants.*.sku' => ['sometimes', 'nullable', 'string', 'max:100'], 'products.*.variants.*.price' => ['sometimes', 'nullable', ...self::MONEY],
            'products.*.variants.*.stock' => ['sometimes', 'nullable', 'integer', 'min:-1000000', 'max:100000000'],
        ], ['products']);

        return $this->batch(count($data['products']), $this->catalog->products($store, array_values(array_map(fn (array $p) => $this->mapper->product($p), $data['products']))));
    }

    public function customers(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $data = $this->validate($request->all(), [
            'customers' => ['required', 'array', 'min:1', 'max:100'],
            'customers.*' => ['array:external_id,phone,name,email,orders_count,total_spent,accepts_marketing,updated_at'],
            'customers.*.external_id' => ['required', 'string', 'max:64'], 'customers.*.phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'customers.*.name' => ['sometimes', 'nullable', 'string', 'max:255'], 'customers.*.email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'customers.*.orders_count' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'], 'customers.*.total_spent' => ['sometimes', 'nullable', ...self::MONEY],
            'customers.*.accepts_marketing' => ['sometimes', 'nullable', 'boolean'], 'customers.*.updated_at' => ['sometimes', 'date'],
        ], ['customers']);

        return $this->batch(count($data['customers']), $this->catalog->customers($store, array_values(array_map(fn (array $c) => $this->mapper->customer($c), $data['customers']))));
    }

    public function carts(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $data = $this->validate($request->all(), [
            'carts' => ['required', 'array', 'min:1', 'max:100'],
            'carts.*' => ['array:external_id,phone,name,email,currency,total,items,recovery_url,completed,updated_at'],
            'carts.*.external_id' => ['required', 'string', 'max:128'], 'carts.*.phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'carts.*.name' => ['sometimes', 'nullable', 'string', 'max:255'], 'carts.*.email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'carts.*.currency' => ['sometimes', 'nullable', 'regex:/^[A-Z]{3}$/'], 'carts.*.total' => ['sometimes', 'nullable', ...self::MONEY],
            'carts.*.items' => ['sometimes', 'array', 'max:100'], 'carts.*.items.*' => ['array:title,quantity,unit_price,sku,product_id'],
            'carts.*.items.*.title' => ['required', 'string', 'max:255'], 'carts.*.items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'carts.*.items.*.unit_price' => ['sometimes', 'nullable', ...self::MONEY], 'carts.*.items.*.sku' => ['sometimes', 'nullable', 'string', 'max:100'],
            'carts.*.items.*.product_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'carts.*.recovery_url' => ['sometimes', 'nullable', 'url:https,http', 'max:1000'], 'carts.*.completed' => ['sometimes', 'boolean'], 'carts.*.updated_at' => ['sometimes', 'date'],
        ], ['carts']);

        return $this->batch(count($data['carts']), $this->catalog->carts($store, array_values(array_map(fn (array $c) => $this->mapper->cart($c), $data['carts']))));
    }

    private function store(Request $request): Store
    {
        $store = Store::query()->find((string) $request->attributes->get(AuthenticateStoreKey::STORE));

        return $store ?? throw Problem::make(401, 'invalid-api-key', 'This key no longer works.');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $allowed  top-level fields (anything else is refused, as the contract says)
     * @return array<string, mixed>
     */
    private function validate(array $input, array $rules, array $allowed): array
    {
        $unknown = array_diff(array_keys($input), $allowed);
        if ($unknown !== []) {
            throw Problem::invalid([(string) reset($unknown) => ['This field is not part of the store API.']]);
        }

        return Validator::make($input, $rules)->validate();
    }

    /** @param array{applied: int, stale: int} $result */
    private function batch(int $received, array $result): JsonResponse
    {
        return response()->json(['data' => ['received' => $received, 'applied' => $result['applied'], 'stale' => $result['stale']]]);
    }
}
