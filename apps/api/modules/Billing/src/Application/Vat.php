<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

/**
 * The VAT rate of an invoice, by its **currency** (owner decision 2026-12-22): Egyptian VAT (14%) on every EGP invoice
 * when `billing.vat.enabled` is on; SAR, AED and USD invoices carry none until Trik registers there. Not by the
 * workspace's declared country: a seller sets that in Settings → Localisation, so it would let one leave Egyptian VAT
 * by declaring another country. The billing currency is locked at the first payment and only Trik HQ changes it after
 * that. The rates are in `billing.vat.rates` (the registration's country => the currency it applies to and the rate in
 * basis points; Egypt 1400 on EGP, the Gulf 0). Renewals, prorations, overage and start invoices all go through
 * Invoices::issue(), which asks this once per invoice; the public plan list shows the same rate. Stateless (Octane).
 */
final class Vat
{
    /** The rate in basis points (1400 = 14%) for an invoice or prices in $currency; 0 when none applies. */
    public static function rate(string $currency): int
    {
        if (! (bool) config('billing.vat.enabled', false)) {
            return 0;
        }
        foreach (self::rules() as $rule) {
            if ($rule['currency'] === strtoupper(trim($currency))) {
                return $rule['basis_points'];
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
