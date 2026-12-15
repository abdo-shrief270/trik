<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Connectors;

use Modules\Commerce\Domain\Platform;

/** The connector for each platform (resolved per call: connectors keep no state). */
final class Connectors
{
    /** @var array<string, class-string<StoreConnector>> */
    private const MAP = [
        'shopify' => ShopifyConnector::class,
        'easyorders' => EasyOrdersConnector::class,
        'woocommerce' => WooCommerceConnector::class,
        'sheets' => SheetsConnector::class,
        'custom' => CustomConnector::class,
    ];

    public function for(Platform $platform): StoreConnector
    {
        return app(self::MAP[$platform->value]);
    }

    public function forSource(?string $source): ?StoreConnector
    {
        $platform = $source === null ? null : Platform::tryFrom($source);

        return $platform === null ? null : $this->for($platform);
    }
}
