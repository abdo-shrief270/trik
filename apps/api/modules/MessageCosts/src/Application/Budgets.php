<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use Illuminate\Support\Facades\DB;
use Modules\MessageCosts\Domain\BudgetLevels;
use Modules\MessageCosts\Domain\PricingCategory;
use Modules\MessageCosts\Infrastructure\Models\Budget;
use Modules\MessageCosts\Infrastructure\Models\BudgetAlert;
use Modules\Workspaces\Application\AuditLog;

/** The message budget (#136): read with this month's spend, set by owners and admins. Inside the workspace. */
final class Budgets
{
    public function __construct(private readonly MonthSpend $spend, private readonly AuditLog $audit) {}

    /** True when the workspace has set a budget or a category cap. */
    public function has(string $workspaceId): bool
    {
        $budget = Budget::query()->find($workspaceId);

        return $budget !== null && ($budget->monthly_micros !== null || self::caps($budget) !== []);
    }

    /** @return array<string, mixed> the `MessageCostBudget` shape */
    public function status(string $workspaceId): array
    {
        $budget = Budget::query()->find($workspaceId);
        $spend = $this->spend->of($workspaceId);
        $caps = $budget === null ? [] : self::caps($budget);
        $alerts = BudgetAlert::query()->where('month', $spend['start']->toDateString())->orderBy('created_at')->orderBy('level')->get();

        return [
            'currency' => 'USD',
            'monthly_micros' => $budget?->monthly_micros,
            'categories' => array_merge(array_fill_keys(PricingCategory::values(), null), $caps),
            'hard_stop_marketing' => $budget !== null && $budget->hard_stop_marketing,
            'month' => $spend['month'],
            'spent_micros' => $spend['total'],
            'spent_by_category' => (object) $spend['by_category'],
            'percent' => $budget?->monthly_micros === null ? null : BudgetLevels::percent($spend['total'], $budget->monthly_micros),
            'alerts' => $alerts->map(fn (BudgetAlert $a): array => ['scope' => $a->scope, 'level' => $a->level, 'at' => $a->created_at->toIso8601String()])->values()->all(),
            'updated_at' => $budget?->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array{monthly_micros?: int|null, categories?: array<string, int|null>, hard_stop_marketing?: bool}  $changes
     * @return array<string, mixed>
     */
    public function update(string $workspaceId, array $changes, ?string $actorId): array
    {
        DB::transaction(function () use ($workspaceId, $changes, $actorId): void {
            $budget = Budget::query()->lockForUpdate()->find($workspaceId) ?? new Budget;
            $before = ['monthly_micros' => $budget->monthly_micros, 'categories' => self::caps($budget), 'hard_stop_marketing' => $budget->hard_stop_marketing];
            if (array_key_exists('monthly_micros', $changes)) {
                $budget->monthly_micros = $changes['monthly_micros'];
            }
            if (array_key_exists('categories', $changes)) {
                $caps = self::caps($budget);
                foreach ($changes['categories'] as $category => $micros) {
                    if ($micros === null) {
                        unset($caps[$category]);
                    } else {
                        $caps[$category] = (int) $micros;
                    }
                }
                $budget->categories = $caps;
            }
            if (array_key_exists('hard_stop_marketing', $changes)) {
                $budget->hard_stop_marketing = $changes['hard_stop_marketing'];
            }
            $budget->updated_by = $actorId;
            $budget->save();
            $after = ['monthly_micros' => $budget->monthly_micros, 'categories' => self::caps($budget), 'hard_stop_marketing' => $budget->hard_stop_marketing];
            if ($after !== $before) {
                $this->audit->workspace($workspaceId, 'message_costs.budget_updated', $actorId, null, ['before' => $before, 'after' => $after]);
            }
        });

        return $this->status($workspaceId);
    }

    /** @return array<string, int> category => micros */
    public static function caps(Budget $budget): array
    {
        $out = [];
        foreach ((array) $budget->categories as $category => $micros) {
            if (in_array($category, PricingCategory::values(), true) && is_numeric($micros)) {
                $out[(string) $category] = (int) $micros;
            }
        }

        return $out;
    }
}
