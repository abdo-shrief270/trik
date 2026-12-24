<?php

declare(strict_types=1);

namespace Modules\StorePages\Http\Controllers;

use App\Support\Http\KeyIdempotency;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Commerce\Application\StorePages\ConnectedStore;
use Modules\Commerce\Application\StorePages\ConnectedStores;
use Modules\Commerce\Application\WooCommerce\PluginConnect;
use Modules\Confirmation\Application\ShopperCodes;
use Modules\StorePages\Application\OrderBoxes;
use Modules\StorePages\Application\PageSettings;
use Modules\StorePages\Application\StoreLimits;
use Modules\StorePages\Application\StoreSummary;
use Modules\StorePages\Application\StoreWrites;
use Modules\StorePages\Http\Middleware\AuthenticateStore;

/** `/v1/store-pages/*`: AuthenticateStore verified the store and opened its workspace. */
final class StorePagesController
{
    /** The store's own order ids: digits in Shopify and WooCommerce. */
    private const array ORDER_ID = ['string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/D'];

    public function __construct(private readonly ConnectedStores $stores, private readonly KeyIdempotency $idempotency) {}

    public function summary(Request $request, StoreSummary $summary): JsonResponse
    {
        return response()->json(['data' => $summary->of($this->store($request))]);
    }

    public function settings(Request $request, PageSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->show($this->store($request))]);
    }

    public function updateSettings(Request $request, PageSettings $settings): JsonResponse
    {
        $data = $request->validate(PageSettings::rules());
        if (($unknown = array_diff(array_keys($request->json()->all()), array_keys($data))) !== []) {
            throw Problem::invalid(array_fill_keys(array_map(strval(...), array_values($unknown)), ['This page can\'t change that. Change it in Trik.']));
        }

        return response()->json(['data' => $settings->save($this->store($request), $data, AuthenticateStore::caller($request))]);
    }

    public function lookup(Request $request, OrderBoxes $boxes): JsonResponse
    {
        /** @var array{external_ids: list<string>} $data */
        $data = $request->validate(['external_ids' => ['required', 'list', 'min:1', 'max:'.OrderBoxes::MAX], 'external_ids.*' => ['distinct', ...self::ORDER_ID]]);

        return response()->json(['data' => $boxes->of($this->store($request), $data['external_ids'])]);
    }

    public function sendAgain(Request $request, string $external_id, StoreWrites $writes): JsonResponse
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,50}$/D', $external_id) !== 1) {
            throw Problem::notFound('order-not-found', 'No order with this id from your store.');
        }
        $store = $this->store($request);
        $caller = AuthenticateStore::caller($request);

        return $this->idempotency->run($request, 'store-pages:idem:', $store->id, 'store-api', function () use ($writes, $store, $external_id, $caller): JsonResponse {
            return response()->json(['data' => $writes->sendAgain($store, $external_id, $caller)], 202);
        });
    }

    public function testMessage(Request $request, StoreWrites $writes): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:32']]);
        $store = $this->store($request);
        $caller = AuthenticateStore::caller($request);

        return $this->idempotency->run($request, 'store-pages:idem:', $store->id, 'store-api', function () use ($writes, $store, $data, $request, $caller): JsonResponse {
            return response()->json(['data' => $writes->test($store, $data['phone'], $request, $caller)], 202);
        });
    }

    /**
     * The plugin was disconnected or deleted in WordPress: its key stops now (PluginConnect::disconnect). Only for a store
     * key: a platform's session is any of the store's staff, and they must not end the whole connection. That is done in Trik.
     */
    public function disconnect(Request $request, PluginConnect $plugin): JsonResponse
    {
        $caller = AuthenticateStore::caller($request);
        if ($caller->actor['type'] !== 'store_key') {
            throw Problem::forbidden('store-key-only', 'Disconnect the store in Trik, or uninstall the app in the store.');
        }

        return response()->json(['data' => ['store_disconnected' => $plugin->disconnect($caller->storeId, $caller->actor['id'])]]);
    }

    /**
     * The wa.me link of the shop's thank-you page. It says nothing about the order, not even whether Trik has it: the
     * answer is the same for any id (ShopperCodes).
     */
    public function confirmLink(Request $request, ShopperCodes $codes): JsonResponse
    {
        $data = $request->validate(['order' => ['required', ...self::ORDER_ID], 'number' => ['sometimes', 'string', 'max:32', 'regex:/^[\p{L}\p{N}#._\/ -]+$/uD'], 'language' => ['sometimes', Rule::in(['ar', 'en'])]]);
        $caller = AuthenticateStore::caller($request);
        if ($caller->onlyOrder !== null && ! hash_equals($caller->onlyOrder, (string) $data['order'])) {
            throw Problem::forbidden('another-order', 'This credential speaks for another order.');
        }
        $store = $this->store($request);
        // one order's links: a page opened again gets the same one, so more than this is a script
        StoreLimits::hit('confirm-link:'.$store->id.':'.hash('xxh128', (string) $data['order']), 20, 3600);

        return response()->json(['data' => $codes->link($store->platform, $this->stores->orderKey($store->id, (string) $data['order']), $data['number'] ?? null, $data['language'] ?? 'ar')]);
    }

    private function store(Request $request): ConnectedStore
    {
        return $this->stores->find(AuthenticateStore::caller($request)->storeId)
            ?? throw Problem::make(401, 'invalid-store-credential', 'The store is not connected any more.');
    }
}
