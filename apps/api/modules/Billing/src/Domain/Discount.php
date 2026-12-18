<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

/**
 * A coupon's terms as applied to a subscription (#292): a percent off or a fixed amount off the plan's price (never
 * the overage), for one invoice, a number of invoices, or for as long as the subscription runs.
 */
final readonly class Discount
{
    /**
     * @param  'percent'|'fixed'  $kind
     * @param  int  $value  percent 1–100, or minor units of $currency
     * @param  int|null  $cyclesLeft  invoices it still applies to; null: forever
     * @param  string|null  $currency  a fixed amount's currency (#147; null for a percent)
     */
    public function __construct(public string $kind, public int $value, public ?int $cyclesLeft, public ?string $currency = null) {}

    /** A percent applies in any currency; a fixed amount only to an invoice in its own (never converted). */
    public function usableIn(string $currency): bool
    {
        return $this->kind === 'percent' || ($this->currency ?? 'EGP') === $currency;
    }

    public function applies(): bool
    {
        return $this->cyclesLeft === null || $this->cyclesLeft > 0;
    }

    /** The amount off $price (never more than it). */
    public function off(int $price): int
    {
        if (! $this->applies() || $price <= 0) {
            return 0;
        }

        return min($price, $this->kind === 'percent' ? intdiv($price * min(100, max(0, $this->value)), 100) : max(0, $this->value));
    }
}
