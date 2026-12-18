<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

/**
 * One plan of the catalogue (`billing_plans`, edited in Trik HQ), or the copy of its terms a subscription keeps for its
 * current term (`billing_subscriptions.terms`). Money in integer minor units of `$currency` (piastres, halalas, fils,
 * cents). Plans differ by price, the monthly bundle of processed orders (ADR 0007), the price of each order past it,
 * people, WhatsApp numbers and the daily broadcast limit.
 *
 * A catalogue plan carries its prices in every currency it is sold in (`$prices`, from `billing_plan_prices`, #147);
 * `in()` gives the plan priced in one of them. A subscription's copy holds one currency (`$currency`; copies taken
 * before currencies existed are EGP).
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
        public string $currency = 'EGP',
        /** @var array<string, array{monthly_price: int, overage_price: int}> the catalogue's prices per currency */
        public array $prices = [],
    ) {}

    /** The plan priced in $currency (its monthly and overage prices), null when it isn't sold in it. */
    public function in(string $currency): ?self
    {
        $price = $this->prices[$currency] ?? null;
        if ($price === null) {
            return null;
        }

        return new self($this->key, $this->name, $price['monthly_price'], $this->includedOrders, $price['overage_price'], $this->seats,
            $this->numbers, $this->annualDiscountPercent, $this->dailyBroadcastLimit, $this->nameAr, $this->active, $this->sortOrder,
            $this->version, $currency, $this->prices);
    }

    /** @return list<string> the currencies it is sold in */
    public function currencies(): array
    {
        return array_keys($this->prices);
    }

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
     * @return array{key: string, currency: string, name_en: string, name_ar: string, monthly_price: int, included_orders: int, overage_price: int, seats: int, numbers: int, daily_broadcast_limit: int, annual_discount_percent: int, version: int}
     */
    public function terms(): array
    {
        return [
            'key' => $this->key,
            'currency' => $this->currency,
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
     * numbers and the version; a copy without a currency is EGP, the only currency before #147).
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, array{monthly_price: int, overage_price: int}>  $prices
     */
    public static function fromArray(array $row, bool $active = true, int $sortOrder = 0, array $prices = []): self
    {
        $int = static fn (string $k, int $min = 0): int => max($min, is_numeric($row[$k] ?? null) ? (int) $row[$k] : $min);
        $key = (string) ($row['key'] ?? '');
        $name = (string) ($row['name_en'] ?? $key);

        return new self(
            $key, $name, $int('monthly_price'), $int('included_orders'), $int('overage_price'), $int('seats', 1), $int('numbers', 1),
            min(100, $int('annual_discount_percent')), $int('daily_broadcast_limit'), (string) ($row['name_ar'] ?? $name),
            $active, $sortOrder, $int('version', 1),
            is_string($row['currency'] ?? null) && strlen(trim($row['currency'])) === 3 ? strtoupper(trim($row['currency'])) : 'EGP', $prices,
        );
    }
}
