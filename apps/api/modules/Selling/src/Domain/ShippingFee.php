<?php

declare(strict_types=1);

namespace Modules\Selling\Domain;

/**
 * The delivery fee of one rate (#122): the base fee covers `included_grams`; each started kilogram above it adds
 * `per_kg_fee`; at or above `free_over` (the subtotal after discounts) delivery is free.
 */
final class ShippingFee
{
    public static function of(int $baseFee, int $includedGrams, int $perKgFee, ?int $freeOver, int $weightGrams, int $subtotal): int
    {
        if ($freeOver !== null && $subtotal >= $freeOver) {
            return 0;
        }
        $extra = max(0, $weightGrams - $includedGrams);

        return $baseFee + intdiv($extra + 999, 1000) * $perKgFee;
    }
}
