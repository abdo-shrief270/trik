<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

/**
 * One plan of the catalogue (`billing_plans`, edited in Trik HQ), or the copy of its terms a subscription keeps for its
 * current term (`billing_subscriptions.terms`). Money in piastres. Plans differ by price, the monthly bundle of
 * processed orders (ADR 0007), the price of each order past it, people, WhatsApp numbers and the daily broadcast limit.
 */
final readonly class Plan
{
    public function __construct(
        public string $key,
        public string $name,
        public int $monthlyPrice,
        public int $includedOrders,
        public int $overagePrice,
        public int $seats,
        public int $numbers,
        public int $annualDiscountPercent,
        public int $dailyBroadcastLimit = 0,
        public string $nameAr = '',
        public bool $active = true,
        public int $sortOrder = 0,
        public int $version = 1,
    ) {}

    /** The price of one term: a month, or twelve months less the annual discount (rounded down to the piastre). */
    public function price(Interval $interval): int
    {
        return $interval === Interval::Year
            ? intdiv($this->monthlyPrice * 12 * (100 - $this->annualDiscountPercent), 100)
            : $this->monthlyPrice;
    }

    /**
     * The terms a subscription keeps a copy of when a term begins (never the plan's place in the list or whether it
     * is still offered).
     *
     * @return array{key: string, name_en: string, name_ar: string, monthly_price: int, included_orders: int, overage_price: int, seats: int, numbers: int, daily_broadcast_limit: int, annual_discount_percent: int, version: int}
     */
    public function terms(): array
    {
        return [
            'key' => $this->key,
            'name_en' => $this->name,
            'name_ar' => $this->nameAr,
            'monthly_price' => $this->monthlyPrice,
            'included_orders' => $this->includedOrders,
            'overage_price' => $this->overagePrice,
            'seats' => $this->seats,
            'numbers' => $this->numbers,
            'daily_broadcast_limit' => $this->dailyBroadcastLimit,
            'annual_discount_percent' => $this->annualDiscountPercent,
            'version' => $this->version,
        ];
    }

    /**
     * A plan from a catalogue row or a subscription's copy of the terms (missing values read as 0, or 1 for seats,
     * numbers and the version).
     *
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row, bool $active = true, int $sortOrder = 0): self
    {
        $int = static fn (string $k, int $min = 0): int => max($min, is_numeric($row[$k] ?? null) ? (int) $row[$k] : $min);
        $key = (string) ($row['key'] ?? '');
        $name = (string) ($row['name_en'] ?? $key);

        return new self(
            $key, $name, $int('monthly_price'), $int('included_orders'), $int('overage_price'), $int('seats', 1), $int('numbers', 1),
            min(100, $int('annual_discount_percent')), $int('daily_broadcast_limit'), (string) ($row['name_ar'] ?? $name),
            $active, $sortOrder, $int('version', 1),
        );
    }
}
