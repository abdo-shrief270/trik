<?php

declare(strict_types=1);

namespace Modules\Commerce\Domain;

/** A store platform Trik connects to. */
enum Platform: string
{
    case Shopify = 'shopify';
    case EasyOrders = 'easyorders';
    case WooCommerce = 'woocommerce';
    case Sheets = 'sheets';
    case Custom = 'custom';

    /** The feature flag that turns the connector on, on top of `commerce`. */
    public function feature(): ?string
    {
        return match ($this) {
            self::WooCommerce => 'commerce_woocommerce',
            self::Sheets => 'commerce_sheets',
            self::Custom => 'commerce_custom',
            default => null,
        };
    }
}
