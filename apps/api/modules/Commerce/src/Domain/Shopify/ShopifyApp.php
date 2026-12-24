<?php

declare(strict_types=1);

namespace Modules\Commerce\Domain\Shopify;

/**
 * One Shopify app of Trik's: its client id and its secrets (the current one first, then the previous one while it is
 * being rotated). Trik may have several at once: the one sellers connect from Trik, one per pilot shop (custom
 * distribution installs an app on one shop only) and the App Store's; Shopify never lets an app change its distribution.
 */
final readonly class ShopifyApp
{
    /** @param non-empty-list<string> $secrets */
    public function __construct(
        public string $clientId,
        #[\SensitiveParameter]
        public array $secrets,
        public bool $embedded,
    ) {}

    /** The secret Trik signs in to Shopify with (the previous one only verifies). */
    public function secret(): string
    {
        return $this->secrets[0];
    }
}
