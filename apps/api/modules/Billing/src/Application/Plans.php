<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Cache\Generational;
use App\Support\Sharding\Catalog;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\Plan;
use Modules\Billing\Infrastructure\Models\Subscription;

/**
 * The plan catalogue (`billing_plans` on the catalog, edited in Trik HQ by owner staff: PlanEditor): the one place code
 * reads plan terms from. A subscription's own terms are the copy it took when its term began (forSubscription()), so a
 * price change never reaches a running term; it applies to new subscriptions and from the next renewal.
 *
 * Prices per currency (#147): each plan has a price (and an overage price) in some of EGP, SAR, AED and USD
 * (`billing_plan_prices`). A workspace is billed in its country's currency when that is one of them, else in USD
 * (`billing.fallback_currency`), unless Trik HQ overrides it (BillingCurrencies); a plan without a price in that
 * currency is not offered to it.
 *
 * The catalogue is cached for 5 minutes under a generation (Generational `billing-plans-v2`; v2 carries the prices),
 * bumped by PlanEditor in the write's transaction: every worker sees an edit at once. Redis down: read from the
 * catalog. Stateless (Octane).
 */
final class Plans
{
    /** The currencies plans can be priced and billed in (the table's check says the same). */
    public const array CURRENCIES = ['EGP', 'SAR', 'AED', 'USD'];

    private const string NAME = 'billing-plans-v2';

    /** The previous release's cache name: bumped too, so its workers see an edit made here. */
    private const string LEGACY_NAME = 'billing-plans';

    private const string ID = 'catalogue';

    private const int TTL = 300;

    /** @return list<Plan> every plan, hidden ones too, in display order (then cheapest first) */
    public function all(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = Generational::remember(self::NAME, self::ID, self::TTL, static fn (): array => self::read());

        return array_values(array_map(static fn (array $r): Plan => self::plan($r), $rows));
    }

    /**
     * The catalogue rows with their prices, straight from the catalog (the cache's loader, and HQ's list).
     *
     * @return list<array<string, mixed>>
     */
    public static function read(): array
    {
        // EGP is the plan row's own price; the other currencies are rows of billing_plan_prices
        $prices = [];
        foreach (Catalog::table('billing_plan_prices')->orderBy('plan_key')->orderBy('currency')->get() as $p) {
            $prices[(string) $p->plan_key][(string) $p->currency] = ['monthly_price' => (int) $p->monthly_price, 'overage_price' => (int) $p->overage_price];
        }
        $ordered = [];
        foreach (Catalog::table('billing_plans')->orderBy('sort_order')->orderBy('monthly_price')->orderBy('key')->get() as $r) {
            $row = (array) $r;
            $row['prices'] = self::sortPrices(['EGP' => ['monthly_price' => (int) $row['monthly_price'], 'overage_price' => (int) $row['overage_price']]]
                + ($prices[(string) $row['key']] ?? []));
            $ordered[] = $row;
        }

        return $ordered;
    }

    /** @param array<string, mixed> $row a row of read() */
    public static function plan(array $row): Plan
    {
        $prices = [];
        foreach (is_array($row['prices'] ?? null) ? $row['prices'] : [] as $currency => $price) {
            if (is_array($price)) {
                $prices[(string) $currency] = ['monthly_price' => (int) ($price['monthly_price'] ?? 0), 'overage_price' => (int) ($price['overage_price'] ?? 0)];
            }
        }

        return Plan::fromArray($row, (bool) $row['active'], (int) $row['sort_order'], $prices);
    }

    /**
     * @param  array<string, array{monthly_price: int, overage_price: int}>  $prices
     * @return array<string, array{monthly_price: int, overage_price: int}> in the order of CURRENCIES
     */
    private static function sortPrices(array $prices): array
    {
        $sorted = [];
        foreach (self::CURRENCIES as $currency) {
            if (isset($prices[$currency])) {
                $sorted[$currency] = $prices[$currency];
            }
        }

        return $sorted;
    }

    /**
     * The plans offered to new subscribers (not hidden); with a currency, those sold in it, priced in it.
     *
     * @return list<Plan>
     */
    public function offered(?string $currency = null): array
    {
        $plans = [];
        foreach ($this->all() as $plan) {
            $priced = $currency === null ? $plan : $plan->in($currency);
            if ($plan->active && $priced !== null) {
                $plans[] = $priced;
            }
        }

        return $plans;
    }

    /** A plan of the catalogue, hidden or not. */
    public function find(?string $key): ?Plan
    {
        foreach ($this->all() as $plan) {
            if ($plan->key === $key) {
                return $plan;
            }
        }

        return null;
    }

    /** A plan a seller may choose now (offered, and sold in $currency), priced in that currency. */
    public function offer(?string $key, string $currency): ?Plan
    {
        $plan = $this->find($key);

        return $plan !== null && $plan->active ? $plan->in($currency) : null;
    }

    /**
     * The currency a workspace is billed in (BillingCurrencies): Trik HQ's override, else the currency locked by its first
     * payment, else its **country's** (Egypt EGP, Saudi Arabia SAR, the UAE AED, else `billing.fallback_currency`: a
     * Kuwaiti or Omani workspace pays in USD). The display currency of Settings → Localisation never decides it.
     */
    public function billingCurrency(string $workspaceId): string
    {
        return app(BillingCurrencies::class)->current($workspaceId);
    }

    /**
     * The currency the public plan list shows a visitor from $country (ISO alpha-2, from the edge): the billing currency
     * a workspace in that country would have (BillingCurrencies::ofCountry: EGP, SAR, AED, else the fallback) when plans
     * are offered in it, else EGP (owner decision 2026-12-21).
     */
    public function visitorCurrency(string $country): string
    {
        $currency = BillingCurrencies::ofCountry($country);

        return $currency !== 'EGP' && $this->offered($currency) === [] ? 'EGP' : $currency;
    }

    public static function fallbackCurrency(): string
    {
        $fallback = strtoupper((string) config('billing.fallback_currency', 'USD'));

        return in_array($fallback, self::CURRENCIES, true) ? $fallback : 'USD';
    }

    /** A known plan's current terms; an unknown key reads as the trial plan's terms. */
    public function get(string $key): Plan
    {
        return $this->find($key) ?? $this->find($this->trialPlan()) ?? $this->all()[0]
            ?? throw new \LogicException('The plan catalogue (billing_plans) is empty.');
    }

    /**
     * The terms that apply to a subscription now: the copy it took when its term began (a price change in HQ waits
     * for the next renewal), or the catalogue's for a row that has no copy yet.
     */
    public function forSubscription(Subscription $sub): Plan
    {
        return $this->fromRow($sub->plan, $sub->terms);
    }

    /**
     * The terms of a subscription row read with the query builder (`plan`, `terms` as stored).
     */
    public function fromRow(string $planKey, mixed $terms): Plan
    {
        $decoded = is_string($terms) ? json_decode($terms, true) : $terms;

        return is_array($decoded) && ($decoded['key'] ?? null) === $planKey ? Plan::fromArray($decoded) : $this->get($planKey);
    }

    /**
     * Puts a plan's current terms on the subscription (the caller saves it): when a term begins (the first one, a
     * renewal, an upgrade) or a plan is chosen during the trial. Priced in $currency (the workspace's billing currency;
     * default the subscription's), which becomes the subscription's currency. A plan no longer sold in it is priced in
     * the subscription's own currency; sold in neither, the subscription keeps the terms it has (a renewal at the same
     * terms, never a price in another currency), or for a first copy the plan's EGP terms with the currency unchanged
     * (a trial: nothing is invoiced during a trial, and only plans sold in the currency can be chosen).
     */
    public function snapshot(Subscription $sub, string $planKey, ?string $currency = null): Plan
    {
        $own = self::subscriptionCurrency($sub);
        $plan = $this->get($planKey);
        $priced = $plan->in($currency ?? $own) ?? $plan->in($own);
        if ($priced === null) {
            $current = is_array($sub->terms) && ($sub->terms['key'] ?? null) !== null ? $this->forSubscription($sub) : null;
            if ($current !== null) {
                return $current;
            }
            $priced = $plan->in('EGP') ?? $plan;
            $sub->forceFill(['plan' => $priced->key, 'terms' => $priced->terms()]);

            return $priced;
        }
        $sub->forceFill(['plan' => $priced->key, 'terms' => $priced->terms(), 'currency' => $priced->currency]);

        return $priced;
    }

    public static function subscriptionCurrency(Subscription $sub): string
    {
        $currency = strtoupper(trim((string) $sub->getAttribute('currency')));

        return in_array($currency, self::CURRENCIES, true) ? $currency : 'EGP';
    }

    public function trialPlan(): string
    {
        return (string) config('billing.trial.plan', 'growth');
    }

    /**
     * Call in the catalog transaction that changes a plan: a new generation now (Redis down: the change rolls back) and
     * again once it commits or rolls back.
     */
    public static function invalidate(): void
    {
        Generational::invalidate(self::NAME, self::ID);
        Generational::invalidate(self::LEGACY_NAME, self::ID);
    }

    /** @return array<string, mixed> */
    public function present(Plan $plan): array
    {
        return [
            'key' => $plan->key,
            'name' => $plan->name,
            'names' => ['ar' => $plan->nameAr !== '' ? $plan->nameAr : $plan->name, 'en' => $plan->name],
            'currency' => $plan->currency,
            'monthly_price' => $plan->monthlyPrice,
            'annual_price' => $plan->price(Interval::Year),
            'annual_discount_percent' => $plan->annualDiscountPercent,
            'included_orders' => $plan->includedOrders,
            'overage_price' => $plan->overagePrice,
            'seats' => $plan->seats,
            'numbers' => $plan->numbers,
            'daily_broadcast_limit' => $plan->dailyBroadcastLimit,
        ];
    }
}
