<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * True profit of one order (#220):
 *
 *   profit = revenue − product cost − shipping − return shipping − COD fee − payment fee − message cost − ad spend
 *
 * by where the order ended:
 *  - delivered: revenue is the order's total (what the customer paid, shipping charged included, discounts off); every
 *    cost counts;
 *  - refused at the door (`returned`): no revenue and no product cost (the goods come back), but shipping both ways
 *    (outbound, then the return leg: `return_cost`, or the outbound amount again when not set). Once the courier has
 *    settled the parcel, its fee is the whole charge (return leg included) and no return leg is added;
 *  - cancelled: no revenue, product or shipping; the messages and ads it took still count;
 *  - still open (new → shipped): the expected profit as if delivered, marked estimated.
 * Shipping is the courier's own fee for the parcel when known (it includes its collection fee, so no COD fee is added),
 * otherwise the seller's `shipping_cost` plus the COD fee (`cod_fee_bps` of the cash collected, plus `cod_fee_fixed`).
 * Prepaid orders pay `payment_fee_bps` of the total. Message cost and ad spend are the order's allocated shares.
 * A cost that isn't entered counts as 0 and is listed in `missing`: the profit is then an estimate.
 */
final class ProfitFormula
{
    public static function outcome(string $status): string
    {
        return match ($status) {
            'delivered' => 'delivered',
            'returned' => 'refused',
            'cancelled' => 'cancelled',
            default => 'open',
        };
    }

    public static function compute(OrderFacts $o, CostSettings $s): ProfitBreakdown
    {
        $outcome = self::outcome($o->status);
        $sells = $outcome === 'delivered' || $outcome === 'open';
        $ships = $outcome !== 'cancelled';
        $missing = [];

        $revenue = $sells ? $o->total : 0;
        $productCost = $sells ? $o->productCost : 0;
        if ($sells && ! $o->productCostKnown) {
            $missing[] = 'product_cost';
        }

        $shipping = 0;
        $codFee = 0;
        if ($ships) {
            if ($o->courierFee !== null) {
                $shipping = $o->courierFee;
            } elseif ($s->shippingCost !== null) {
                $shipping = $s->shippingCost;
            } else {
                $missing[] = 'shipping_cost';
            }
            if ($o->courierFee === null && $sells && $o->paymentMethod === 'cod') {
                if ($s->codFeeBps === null && $s->codFeeFixed === null) {
                    $missing[] = 'cod_fee';
                } else {
                    $collected = $o->codAmount > 0 ? $o->codAmount : $o->total;
                    $codFee = (int) round($collected * ($s->codFeeBps ?? 0) / 10_000, 0, PHP_ROUND_HALF_UP) + ($s->codFeeFixed ?? 0);
                }
            }
        }
        // a settled courier fee is what the courier charged for the parcel, the return leg included: never added twice
        $return = $outcome === 'refused' && $o->courierFee === null ? ($s->returnCost ?? $shipping) : 0;

        $paymentFee = 0;
        if ($sells && $o->paymentMethod === 'prepaid') {
            if ($s->paymentFeeBps === null) {
                $missing[] = 'payment_fee';
            } else {
                $paymentFee = (int) round($o->total * $s->paymentFeeBps / 10_000, 0, PHP_ROUND_HALF_UP);
            }
        }
        if (! $o->converted) {
            $missing[] = 'fx_rate';
        }

        return new ProfitBreakdown(
            outcome: $outcome,
            revenue: $revenue,
            productCost: $productCost,
            shippingCost: $shipping,
            returnCost: $return,
            codFee: $codFee,
            paymentFee: $paymentFee,
            messageCost: $s->includeMessageCosts ? $o->messageCost : 0,
            adCost: $o->adCost,
            missing: $missing,
        );
    }
}
