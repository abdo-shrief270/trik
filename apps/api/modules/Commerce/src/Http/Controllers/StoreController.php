<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Commerce\Application\Connectors\BackfillUnsupported;
use Modules\Commerce\Application\Connectors\Connectors;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Modules\Commerce\Application\DisconnectStore;
use Modules\Commerce\Application\EasyOrders\EasyOrdersInstall;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Commerce\Application\Shopify\ShopifyLink;
use Modules\Commerce\Application\StorePresenter;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;

/** Connected stores of the current workspace. */
final class StoreController
{
    public function __construct(private readonly StorePresenter $presenter) {}

    public function index(): JsonResponse
    {
        $stores = Store::query()->orderByDesc('created_at')->limit(50)->get();
        $counts = $this->presenter->counts(array_values($stores->pluck('id')->map(fn (mixed $id): string => (string) $id)->all()));

        return response()->json(['data' => $stores->map(fn (Store $s): array => $this->presenter->present($s, $counts[$s->id]))->values()]);
    }

    /** Step 1 of connecting Shopify: where to send the browser. */
    public function installShopify(Request $request, ShopifyInstall $install, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate(['shop' => ['required', 'string', 'max:255']]);

        try {
            $shop = ShopDomain::fromUserInput($data['shop']);
        } catch (InvalidArgumentException) {
            throw Problem::invalid(['shop' => ['Enter the store\'s myshopify.com address, e.g. laila.myshopify.com.']]);
        }

        // the consent is bound to this browser: Shopify's callback refuses without the cookie (#564 review)
        [$hash, $cookie] = BrowserBinding::issue(BrowserBinding::SHOPIFY, ShopifyInstall::maxAge());

        return response()->json(['data' => [
            'authorize_url' => $install->start($tenant->require(), (string) $request->user()?->getAuthIdentifier(), $shop, $hash),
            'shop_domain' => $shop->value,
        ]])->withCookie($cookie);
    }

    /**
     * An install started in Shopify (App Store, install link) waits in the browser that did it: a signed-in member takes it
     * into this workspace. Only that browser has the cookie; single use.
     */
    public function claimShopify(Request $request, ShopifyInstall $install, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate(['shop' => ['required', 'string', 'max:255']]);
        try {
            $shop = ShopDomain::fromUserInput($data['shop']);
        } catch (InvalidArgumentException) {
            throw Problem::invalid(['shop' => ['Enter the store\'s myshopify.com address, e.g. laila.myshopify.com.']]);
        }

        try {
            $store = $install->claim($tenant->require(), (string) $request->user()?->getAuthIdentifier(), $shop, BrowserBinding::nonce($request, BrowserBinding::SHOPIFY_CLAIM));
        } catch (InstallFailed $e) {
            throw match ($e->reason) {
                'shop-mismatch' => Problem::conflict('shop-mismatch', 'The install waiting in this browser is for another shop.'),
                'store-connected-elsewhere' => Problem::conflict('store-connected-elsewhere', 'This store is connected to another Trik workspace. Disconnect it there first.'),
                'forbidden' => Problem::forbidden('forbidden', 'You can\'t connect stores in this workspace.'),
                default => Problem::notFound('install-not-found', 'No Shopify install is waiting in this browser (it expired, or it was started in another browser). Install Trik from Shopify again.'),
            };
        }

        return response()->json(['data' => $this->presenter->present($store)], 201)->withCookie(BrowserBinding::forget(BrowserBinding::SHOPIFY_CLAIM));
    }

    /**
     * A shop asks, from inside Shopify, to be linked to a workspace (ShopifyLink): the signed-in member agrees for this one
     * and gets the digits to type back in Shopify. Nothing is connected until they are typed there.
     */
    public function linkShopify(Request $request, ShopifyLink $link, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate(['shop' => ['required', 'string', 'max:255'], 'link' => ['required', 'string', 'regex:/^[A-Za-z0-9]{40}$/D']]);
        try {
            $shop = ShopDomain::fromShopify($data['shop']);
        } catch (InvalidArgumentException) {
            throw Problem::invalid(['shop' => ['This is not a Shopify shop.']]);
        }

        try {
            $digits = $link->approve($tenant->require(), (string) $request->user()?->getAuthIdentifier(), $shop, $data['link']);
        } catch (InstallFailed $e) {
            throw match ($e->reason) {
                'shop-mismatch' => Problem::conflict('shop-mismatch', 'This link is for another shop.'),
                'store-connected-elsewhere' => Problem::conflict('store-connected-elsewhere', 'This store is connected to another Trik workspace. Disconnect it there first.'),
                'forbidden' => Problem::forbidden('forbidden', 'You can\'t connect stores in this workspace.'),
                default => Problem::notFound('link-not-found', 'This link has expired or was already used. Open Trik in Shopify and start again.'),
            };
        }

        return response()->json(['data' => ['digits' => $digits, 'shop_domain' => $shop->value]])->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** Connecting EasyOrders: where to send the browser (EasyOrders' authorized-app screen). */
    public function installEasyOrders(Request $request, EasyOrdersInstall $install, TenantContext $tenant): JsonResponse
    {
        return response()->json(['data' => [
            'install_url' => $install->start($tenant->require(), (string) $request->user()?->getAuthIdentifier()),
        ]]);
    }

    /** What Trik writes back to the store (Store::SETTINGS for its platform); only the keys given change. */
    public function update(Request $request, string $store): JsonResponse
    {
        $model = $this->find($store);
        $keys = array_keys($model->settingDefaults());

        $data = $request->validate([
            'settings' => ['required', 'array:'.implode(',', $keys)],
            ...array_combine(array_map(fn (string $k): string => "settings.{$k}", $keys), array_fill(0, count($keys), ['sometimes', 'boolean'])),
        ]);

        $model->update(['settings' => [...$model->effectiveSettings(), ...array_map(fn (mixed $v): bool => (bool) $v, $data['settings'])]]);

        return response()->json(['data' => $this->presenter->present($model)]);
    }

    /** Drops the token and stops routing the shop's webhooks here. The app stays in the store until removed there. */
    public function destroy(string $store, DisconnectStore $disconnect): Response
    {
        $disconnect->handle($this->find($store)->id); // the same path as Trik support's force-disconnect

        return response()->noContent();
    }

    /**
     * Runs the import again (after a failure, or once Shopify grants read_all_orders); for Google Sheets, a sync now.
     * The store's connector does the work (Connectors).
     */
    public function backfill(string $store, Connectors $connectors): JsonResponse
    {
        $model = $this->find($store);
        $connector = $connectors->for($model->platform);

        if (! in_array('backfill', $connector->capabilities(), true) && $model->platform !== Platform::Sheets) {
            throw Problem::conflict('backfill-unsupported', 'This platform has no way to list past orders; new orders arrive as they are placed.');
        }
        if ($model->status !== StoreStatus::Active) {
            throw Problem::conflict('store-not-connected', 'Reconnect the store first.');
        }
        if (in_array($model->backfill['status'] ?? null, ['running', 'importing'], true)) {
            throw Problem::conflict('backfill-running', 'The orders are already being imported.');
        }

        try {
            $connector->backfill($model);
        } catch (BackfillUnsupported $e) {
            throw Problem::conflict($e->reason, $e->getMessage());
        }

        return response()->json(['data' => $this->presenter->present($model)], 202);
    }

    private function find(string $id): Store
    {
        // another workspace's store is invisible here (row-level security), so it is a 404 like any unknown id
        $model = Str::isUuid($id) ? Store::query()->find($id) : null;

        return $model ?? throw Problem::notFound('store-not-found', 'No such store.');
    }
}
