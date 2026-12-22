<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

/**
 * The VAT rate of an invoice: it follows the **invoice's currency**, not the workspace's declared country (owner decision
 * 2026-12-22, replacing the country rule of 2026-12-21). An EGP invoice carries Egyptian VAT (14%) whatever country the
 * workspace declares (an EGP-locked Egyptian seller who declares Saudi Arabia still pays it on EGP invoices); SAR, AED and
 * USD invoices carry their own rate, 0 until Trik registers there. Only when `billing.vat.enabled` is on. The rates are
 * per currency in `billing.vat.rates` (currency => basis points; a currency not listed: none). Renewals, prorations,
 * overage and start invoices all go through Invoices::issue(), which asks this once per invoice; the public plan list
 * shows the listed currency's rate. Stateless (Octane).
 */
final class Vat
{
    /** The rate in basis points (1400 = 14%) for an invoice in $currency; 0 when none applies or VAT is off. */
    public static function rate(string $currency): int
    {
        if (! (bool) config('billing.vat.enabled', false)) {
            return 0;
        }
        $rates = (array) config('billing.vat.rates', []);
        $rate = $rates[strtoupper(trim($currency))] ?? 0;

        return is_int($rate) || is_string($rate) ? max(0, (int) $rate) : 0;
    }
}
