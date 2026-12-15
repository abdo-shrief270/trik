<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use Carbon\CarbonImmutable;
use Modules\MessageCosts\Domain\Market;
use Modules\MessageCosts\Domain\PricingCategory;
use Modules\MessageCosts\Infrastructure\Models\Budget;

/**
 * What a send would cost (#125): recipients by market at today's rate for the category, less the recipients inside a
 * free entry point, and the month's budget after it. An estimate: Meta bills what is delivered, and a free window can
 * close before the message arrives. Inside the active workspace.
 */
final class CostEstimate
{
    public function __construct(private readonly RateCatalog $rates, private readonly MonthSpend $spend) {}

    /** @return array<int|string, string> country calling code => market, for grouping recipients by phone */
    public static function countryCodes(): array
    {
        return array_map(fn (Market $m): string => $m->value, Market::PREFIXES);
    }

    /** The market of a number (international digits). */
    public static function marketOf(string $phone): string
    {
        return Market::fromPhone($phone)->value;
    }

    /**
     * @param  array<string, int>  $recipients  market => recipients
     * @param  array<string, int>  $free  market => of them, inside a free entry point
     * @return array<string, mixed> the `CampaignCostEstimate` shape
     */
    public function estimate(string $workspaceId, string $category, array $recipients, array $free = []): array
    {
        $cat = PricingCategory::tryFrom($category) ?? PricingCategory::Marketing;
        $rates = $this->rates->forCategory($cat, CarbonImmutable::now());
        $rows = [];
        $total = 0;
        foreach (Market::cases() as $market) {
            $n = $recipients[$market->value] ?? 0;
            if ($n <= 0) {
                continue;
            }
            $f = min($n, max(0, $free[$market->value] ?? 0));
            $cost = ($n - $f) * $rates[$market->value];
            $total += $cost;
            $rows[] = ['market' => $market->value, 'recipients' => $n, 'free' => $f, 'rate_micros' => $rates[$market->value], 'cost_micros' => $cost];
        }

        return [
            'currency' => 'USD',
            'category' => $cat->value,
            'recipients' => array_sum(array_column($rows, 'recipients')),
            'free' => array_sum(array_column($rows, 'free')),
            'by_market' => $rows,
            'cost_micros' => $total,
            'local_estimate' => LocalEstimate::egp($total),
            'budget' => $this->budget($workspaceId, $cat, $total),
        ];
    }

    /** @return array<string, mixed>|null */
    private function budget(string $workspaceId, PricingCategory $category, int $cost): ?array
    {
        $budget = Budget::query()->find($workspaceId);
        $caps = $budget === null ? [] : Budgets::caps($budget);
        if ($budget === null || ($budget->monthly_micros === null && ! isset($caps[$category->value]))) {
            return null;
        }
        $spend = $this->spend->of($workspaceId);
        $catCap = $caps[$category->value] ?? null;
        $catSpent = $spend['by_category'][$category->value] ?? 0;
        $exceeds = ($budget->monthly_micros !== null && $budget->monthly_micros < $spend['total'] + $cost)
            || ($catCap !== null && $catSpent + $cost > $catCap);

        return [
            'monthly_micros' => $budget->monthly_micros,
            'category_micros' => $catCap,
            'spent_micros' => $spend['total'],
            'remaining_after_micros' => $budget->monthly_micros === null ? null : $budget->monthly_micros - $spend['total'] - $cost,
            'exceeds' => $exceeds,
            // the same test as BudgetGate on send: the monthly budget or the marketing cap
            'hard_stop' => $exceeds && $budget->hard_stop_marketing && $category === PricingCategory::Marketing,
        ];
    }
}
