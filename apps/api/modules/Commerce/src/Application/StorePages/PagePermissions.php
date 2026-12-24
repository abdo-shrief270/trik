<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\StorePages;

/**
 * What Trik's pages inside a store let its people do that the app guards with permissions of their own. The grant ceiling:
 * a member opens the pages to a store (a key with the pages' scopes, a shop linked from inside Shopify) only with these.
 */
final class PagePermissions
{
    /** @var array<string, list<string>> by scope */
    public const array NEED = [
        'pages:read' => ['orders.orders.view', 'confirmation.settings.view'],
        'pages:write' => ['orders.orders.confirm', 'confirmation.settings.manage', 'whatsapp.numbers.manage'],
    ];

    /** @return list<string> for somebody inside the store who may read and write, as Shopify's staff */
    public static function all(): array
    {
        return array_merge(...array_values(self::NEED));
    }
}
