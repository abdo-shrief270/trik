<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\Plan;

/** The plan catalogue (config `billing.plans`, placeholders until Abdo sets prices). Stateless. */
final class Plans
{
    /** @return list<Plan> cheapest first */
    public function all(): array
    {
        $discount = max(0, min(100, (int) config('billing.annual_discount_percent', 0)));
        $plans = [];
        foreach ((array) config('billing.plans', []) as $key => $p) {
            $p = (array) $p;
            $plans[] = new Plan((string) $key, (string) ($p['name'] ?? $key), max(0, (int) ($p['monthly_price'] ?? 0)),
                max(0, (int) ($p['included_orders'] ?? 0)), max(0, (int) ($p['overage_price'] ?? 0)),
                max(1, (int) ($p['seats'] ?? 1)), max(1, (int) ($p['numbers'] ?? 1)), $discount);
        }
        usort($plans, fn (Plan $a, Plan $b): int => $a->monthlyPrice <=> $b->monthlyPrice);

        return $plans;
    }

    public function find(?string $key): ?Plan
    {
        foreach ($this->all() as $plan) {
            if ($plan->key === $key) {
                return $plan;
            }
        }

        return null;
    }

    /** A known plan; an unknown key (a plan removed from config) reads as the trial plan's terms. */
    public function get(string $key): Plan
    {
        return $this->find($key) ?? $this->find($this->trialPlan()) ?? $this->all()[0];
    }

    public function trialPlan(): string
    {
        return (string) config('billing.trial.plan', 'growth');
    }

    public function currency(): string
    {
        return (string) config('billing.currency', 'EGP');
    }

    /** @return array<string, mixed> */
    public function present(Plan $plan): array
    {
        return [
            'key' => $plan->key,
            'name' => $plan->name,
            'currency' => $this->currency(),
            'monthly_price' => $plan->monthlyPrice,
            'annual_price' => $plan->price(Interval::Year),
            'annual_discount_percent' => $plan->annualDiscountPercent,
            'included_orders' => $plan->includedOrders,
            'overage_price' => $plan->overagePrice,
            'seats' => $plan->seats,
            'numbers' => $plan->numbers,
        ];
    }
}
