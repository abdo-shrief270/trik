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
 * The catalogue is cached for 5 minutes under a generation (Generational `billing-plans`), bumped by PlanEditor in the
 * write's transaction: every worker sees an edit at once. Redis down: read from the catalog. Stateless (Octane).
 */
final class Plans
{
    private const string NAME = 'billing-plans';

    private const string ID = 'catalogue';

    private const int TTL = 300;

    /** @return list<Plan> every plan, hidden ones too, in display order (then cheapest first) */
    public function all(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = Generational::remember(self::NAME, self::ID, self::TTL, static fn (): array => Catalog::table('billing_plans')
            ->orderBy('sort_order')->orderBy('monthly_price')->orderBy('key')->get()
            ->map(static fn (object $r): array => (array) $r)->values()->all());

        return array_values(array_map(static fn (array $r): Plan => Plan::fromArray($r, (bool) $r['active'], (int) $r['sort_order']), $rows));
    }

    /** @return list<Plan> the plans offered to new subscribers (not hidden) */
    public function offered(): array
    {
        return array_values(array_filter($this->all(), static fn (Plan $p): bool => $p->active));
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

    /** A plan a seller may choose now (offered). */
    public function offer(?string $key): ?Plan
    {
        $plan = $this->find($key);

        return $plan !== null && $plan->active ? $plan : null;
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
     * renewal, an upgrade) or a plan is chosen during the trial.
     */
    public function snapshot(Subscription $sub, string $planKey): Plan
    {
        $plan = $this->get($planKey);
        $sub->forceFill(['plan' => $plan->key, 'terms' => $plan->terms()]);

        return $plan;
    }

    public function trialPlan(): string
    {
        return (string) config('billing.trial.plan', 'growth');
    }

    public function currency(): string
    {
        return (string) config('billing.currency', 'EGP');
    }

    /**
     * Call in the catalog transaction that changes a plan: a new generation now (Redis down: the change rolls back) and
     * again once it commits or rolls back.
     */
    public static function invalidate(): void
    {
        Generational::invalidate(self::NAME, self::ID);
    }

    /** @return array<string, mixed> */
    public function present(Plan $plan): array
    {
        return [
            'key' => $plan->key,
            'name' => $plan->name,
            'names' => ['ar' => $plan->nameAr !== '' ? $plan->nameAr : $plan->name, 'en' => $plan->name],
            'currency' => $this->currency(),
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
