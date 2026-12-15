<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Domain;

/** Meta's pricing categories (per-message pricing, since 2025-07-01). */
enum PricingCategory: string
{
    case Marketing = 'marketing';
    case Utility = 'utility';
    case Authentication = 'authentication';
    case Service = 'service';

    /**
     * Meta's `pricing.category`, folded into the four rated categories: `marketing_lite` is rated as marketing,
     * `authentication_international` as authentication until its own rate is in the catalog, and
     * `referral_conversion` (the free entry point) as service. Null for anything unknown.
     */
    public static function fromMeta(?string $category): ?self
    {
        return match (strtolower((string) $category)) {
            'marketing', 'marketing_lite' => self::Marketing,
            'utility' => self::Utility,
            'authentication', 'authentication_international' => self::Authentication,
            'service', 'referral_conversion' => self::Service,
            default => null,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c): string => $c->value, self::cases());
    }
}
