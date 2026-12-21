<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

/**
 * The VAT rate of an invoice (owner decision 2026-12-21): only where Trik is registered. Egyptian VAT (14%) applies to an
 * **Egyptian** workspace's **EGP** invoices, and only when `billing.vat.enabled` is on; every other invoice (SAR, AED,
 * USD, or EGP for a workspace in another country) carries none until Trik registers there. The rates are per country
 * in `billing.vat.rates` (country => the currency it applies to and the rate in basis points; Egypt 1400, the Gulf 0).
 * Renewals, prorations, overage and start invoices all go through Invoices::issue(), which asks this once per invoice.
 * Stateless (Octane).
 */
final class Vat
{
    /** The rate in basis points (1400 = 14%) for an invoice in $currency of a workspace in $country; 0 when none applies. */
    public static function rate(string $country, string $currency): int
    {
        if (! (bool) config('billing.vat.enabled', false)) {
            return 0;
        }
        $rule = self::rules()[strtoupper(trim($country))] ?? null;

        return $rule !== null && $rule['currency'] === strtoupper(trim($currency)) ? $rule['basis_points'] : 0;
    }

    /** The rate shown with prices in $currency (the public plan list): the rate of the country whose currency it is. */
    public static function rateForCurrency(string $currency): int
    {
        foreach (self::rules() as $country => $rule) {
            if ($rule['currency'] === strtoupper(trim($currency))) {
                return self::rate($country, $currency);
            }
        }

        return 0;
    }

    /** @return array<string, array{currency: string, basis_points: int}> */
    private static function rules(): array
    {
        $rules = [];
        foreach ((array) config('billing.vat.rates', []) as $country => $rule) {
            if (is_string($country) && is_array($rule) && is_string($rule['currency'] ?? null)) {
                $rules[strtoupper($country)] = ['currency' => strtoupper($rule['currency']), 'basis_points' => max(0, (int) ($rule['basis_points'] ?? 0))];
            }
        }

        return $rules;
    }
}
