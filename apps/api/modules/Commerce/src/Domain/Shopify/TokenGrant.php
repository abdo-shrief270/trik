<?php

declare(strict_types=1);

namespace Modules\Commerce\Domain\Shopify;

/**
 * What Shopify's token endpoint gave: an offline access token, and for an expiring one (required of every app created
 * since December 2026) the refresh token that renews it. An app from before may still get a token with no expiry.
 */
final readonly class TokenGrant
{
    /** @param int|null $expiresAt when the access token stops working, a Unix time (null: it has no expiry) */
    public function __construct(
        #[\SensitiveParameter]
        public string $accessToken,
        public string $scope,
        #[\SensitiveParameter]
        public ?string $refreshToken = null,
        public ?int $expiresAt = null,
        public ?int $refreshExpiresAt = null,
    ) {}
}
