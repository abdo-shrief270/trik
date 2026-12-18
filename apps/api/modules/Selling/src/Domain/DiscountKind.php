<?php

declare(strict_types=1);

namespace Modules\Selling\Domain;

/** How a discount takes money off (#216). */
enum DiscountKind: string
{
    /** `value` percent of the subtotal (1–100), capped by `max_discount` when set. */
    case Percent = 'percent';
    /** `value` minor units off the subtotal (never more than the subtotal). */
    case Fixed = 'fixed';
    /** The delivery fee is waived. */
    case FreeShipping = 'free_shipping';

    /** The amount taken off the subtotal (free shipping takes nothing off it: the fee is waived instead). */
    public function amount(int $value, ?int $maxDiscount, int $subtotal): int
    {
        $amount = match ($this) {
            self::Percent => intdiv($subtotal * max(0, min(100, $value)), 100),
            self::Fixed => min($value, $subtotal),
            self::FreeShipping => 0,
        };

        return max(0, $maxDiscount !== null ? min($amount, $maxDiscount) : $amount);
    }
}
