<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Modules\Commerce\Application\Jobs\PublishShopifyButton;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\Shopify\ShopifyApps;
use Modules\Commerce\Application\Shopify\ShopifyCallFailed;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Commerce\Application\Shopify\ShopifyLink;
use Modules\Commerce\Application\Shopify\ShopifyTokens;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Http\Middleware\AuthenticateShopifyStaff;
use Modules\Commerce\Http\ShopifyPage;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\StoreRouter;
use Modules\Workspaces\Application\AuditLog;

/**
 * Trik's pages inside the Shopify admin:
 *  - GET  /shopify-page/{page?}            the document in Shopify's frame (the embedded host's `/`, infra/edge/Caddyfile)
 *  - GET  /v1/shopify-page/session         is this shop linked to a Trik workspace, and may its pages be used
 *  - POST /v1/shopify-page/link            begin linking it (ShopifyLink, step 1)
 *  - POST /v1/shopify-page/link/finish     the digits (step 3)
 * Everything else the pages show comes from the store pages API, with the same token (ShopifyCaller).
 */
final class ShopifyPageController
{
    /** The document. Shopify signs the address it opens (HMAC, ten minutes); the frame is allowed for that shop only. */
    public function page(Request $request): Response
    {
        $host = parse_url((string) config('commerce.shopify.embedded_url'), PHP_URL_HOST);
        if (ShopifyApps::embedded() === [] || $request->getHost() !== $host) {
            abort(404); // never on the API's own host
        }

        $query = $request->query();
        $app = ShopifyApps::signerOfQuery($query);
        $timestamp = is_numeric($query['timestamp'] ?? null) ? (int) $query['timestamp'] : 0;
        if ($app === null || abs(now()->getTimestamp() - $timestamp) > ShopifyInstall::maxAge()) {
            return ShopifyPage::refused($request);
        }
        try {
            $shop = ShopDomain::fromShopify(is_string($query['shop'] ?? null) ? $query['shop'] : '');
        } catch (InvalidArgumentException) {
            return ShopifyPage::refused($request);
        }

        return ShopifyPage::response($request, $app, $shop);
    }

    public function session(Request $request, StoreRouter $router, TenantContext $tenant, ShopifyTokens $tokens): JsonResponse
    {
        $visitor = AuthenticateShopifyStaff::visitor($request);
        $route = $router->byShop(Platform::Shopify, $visitor->shop->value);
        if ($route === null) {
            return self::state('unlinked');
        }
        if (! self::on($route['workspace_id'])) {
            return self::state('off');
        }

        $shop = $tenant->run($route['workspace_id'], function () use ($route, $visitor, $tokens): ?string {
            $store = Store::query()->find($route['store_id']);
            if ($store === null) {
                return null;
            }
            try {
                $tokens->adopt($store, $visitor->app, $visitor->token);
            } catch (ShopifyCallFailed $e) {
                report($e); // the page still opens: Trik's own data is here, and the next opening tries again
            }
            PublishShopifyButton::dispatchIfChanged($store);

            return $store->name;
        });

        return self::state('linked', $shop);
    }

    public function link(Request $request, ShopifyLink $link, StoreRouter $router): JsonResponse
    {
        $visitor = AuthenticateShopifyStaff::visitor($request);
        if ($router->byShop(Platform::Shopify, $visitor->shop->value) !== null) {
            throw Problem::conflict('already-linked', 'This shop is already linked to a Trik workspace.');
        }

        return response()->json(['data' => $link->start($visitor)], 201);
    }

    public function finish(Request $request, ShopifyLink $link, AuditLog $audit): JsonResponse
    {
        $visitor = AuthenticateShopifyStaff::visitor($request);
        $data = $request->validate(['digits' => ['required', 'string', 'regex:/^[0-9]{'.ShopifyLink::DIGITS.'}$/D']]);

        try {
            $store = $link->finish($visitor, $data['digits']);
        } catch (InstallFailed $e) {
            throw match ($e->reason) {
                'wrong-digits' => Problem::unprocessable('wrong-digits', 'These are not the digits Trik showed. Check them and try again.'),
                'session-expired' => AuthenticateShopifyStaff::refused(),
                'forbidden' => Problem::conflict('not-allowed', 'The person who agreed in Trik can no longer connect stores there.'),
                'store-connected-elsewhere' => Problem::conflict('store-connected-elsewhere', 'This shop is connected to another Trik workspace. Disconnect it there first.'),
                'shopify-error' => Problem::make(502, 'shopify-error', 'Shopify did not answer. Try again in a moment.'),
                default => Problem::notFound('link-not-found', 'This link has expired. Start again.'),
            };
        }
        $audit->workspace($store->workspace_id, 'commerce.store_linked', $store->installed_by, null,
            ['store_id' => $store->id, 'channel' => 'shopify', 'shop' => $store->shop_domain, 'shopify_user' => $visitor->userId]);

        return self::on($store->workspace_id) ? self::state('linked', $store->name) : self::state('off');
    }

    private static function on(string $workspaceId): bool
    {
        return Features::enabled('commerce', $workspaceId) && Features::enabled('orders', $workspaceId) && Features::enabled('store_pages', $workspaceId) && ! WorkspaceStatus::suspended($workspaceId);
    }

    /** @param 'linked'|'unlinked'|'off' $state `off`: linked, but these pages aren't switched on for the workspace */
    private static function state(string $state, ?string $shop = null): JsonResponse
    {
        return response()->json(['data' => ['state' => $state, 'shop' => $shop]]);
    }
}
