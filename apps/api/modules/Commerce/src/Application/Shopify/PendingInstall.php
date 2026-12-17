<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use Symfony\Component\HttpFoundation\Cookie;

/**
 * A Shopify install that started in Shopify (no Trik session) and finished OAuth: the token is kept, encrypted, for 30
 * minutes until a signed-in member claims it in the same browser. $cookie (BrowserBinding::SHOPIFY_CLAIM) goes to that
 * browser; nothing else identifies the pending install.
 */
final readonly class PendingInstall
{
    public function __construct(public string $shop, public Cookie $cookie) {}
}
