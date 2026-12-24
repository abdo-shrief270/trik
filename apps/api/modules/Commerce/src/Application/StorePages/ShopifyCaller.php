<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\StorePages;

use App\Support\Commerce\StoreCaller;
use App\Support\Commerce\StoreCallerResolver;
use Illuminate\Http\Request;
use Modules\Commerce\Application\Shopify\ShopifyVisitor;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\StoreRouter;

/**
 * The store pages API with Shopify's own token, checked in full on every request (ShopifyVisitor):
 *  - a staff member's ID token, from Trik's page or the box on an order: read and write, as every person the shop lets open
 *    the app in its admin (Shopify's staff permissions decide who that is; Trik only learns their Shopify user id);
 *  - a checkout's token, from the thank-you page: the confirm link and nothing else. It proves the shop, not the order, so
 *    it names none; the link says nothing about an order and counts only from that order's own phone (ShopperCodes).
 * The shop's active store is looked up each time: after an uninstall or a disconnect a token still in its minute is refused.
 */
final class ShopifyCaller implements StoreCallerResolver
{
    public function __construct(private readonly StoreRouter $router) {}

    public function recognises(Request $request): bool
    {
        return ShopifyVisitor::hasToken($request);
    }

    public function resolve(Request $request): ?StoreCaller
    {
        $visitor = ShopifyVisitor::from($request);
        $route = $visitor === null ? null : $this->router->byShop(Platform::Shopify, $visitor->shop->value);
        if ($visitor === null || $route === null) {
            return null;
        }

        return new StoreCaller(
            $route['workspace_id'],
            $route['store_id'],
            'shopify',
            $visitor->userId === null ? ['type' => 'shopper', 'id' => 'checkout', 'label' => null] : ['type' => 'shopify_user', 'id' => $visitor->userId, 'label' => null],
            $visitor->userId === null ? [StoreCaller::SHOPPER] : [StoreCaller::READ, StoreCaller::WRITE],
        );
    }
}
