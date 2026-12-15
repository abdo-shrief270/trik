<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use App\Support\Http\Problem;
use Modules\MessageCosts\Infrastructure\Models\Budget;

/**
 * The budget's hard stop for marketing broadcasts (#136): when the workspace turned it on, a marketing campaign is
 * refused once the month's spend (plus the send's estimate, when given) passes the monthly budget or the marketing
 * cap. Campaigns asks it on send (with the estimate), at the start and before each later part. Two small reads,
 * only on those moves; nothing on the webhook path.
 */
final class BudgetGate
{
    public function __construct(private readonly MonthSpend $spend) {}

    /** The workspace stops marketing at 100% of a budget it has set (one read). */
    public function hardStop(string $workspaceId): bool
    {
        $budget = Budget::query()->find($workspaceId);

        return $budget !== null && $budget->hard_stop_marketing && ($budget->monthly_micros !== null || isset(Budgets::caps($budget)['marketing']));
    }

    /**
     * @return array{scope: string, limit_micros: int, spent_micros: int, estimate_micros: int}|null what is passed, or null
     */
    public function marketingBlocked(string $workspaceId, int $estimateMicros = 0): ?array
    {
        $budget = Budget::query()->find($workspaceId);
        if ($budget === null || ! $budget->hard_stop_marketing) {
            return null;
        }
        $caps = Budgets::caps($budget);
        if ($budget->monthly_micros === null && ! isset($caps['marketing'])) {
            return null;
        }

        $spend = $this->spend->of($workspaceId);
        $checks = array_filter([
            'total' => $budget->monthly_micros === null ? null : [$budget->monthly_micros, $spend['total']],
            'marketing' => isset($caps['marketing']) ? [$caps['marketing'], $spend['by_category']['marketing'] ?? 0] : null,
        ]);
        foreach ($checks as $scope => [$limit, $spent]) {
            $over = $estimateMicros > 0 ? $spent + $estimateMicros > $limit : $spent >= $limit;
            if ($over) {
                return ['scope' => $scope, 'limit_micros' => $limit, 'spent_micros' => $spent, 'estimate_micros' => $estimateMicros];
            }
        }

        return null;
    }

    /** @throws Problem 403 message-budget-reached */
    public function assertMarketingAllowed(string $workspaceId, int $estimateMicros = 0): void
    {
        $blocked = $this->marketingBlocked($workspaceId, $estimateMicros);
        if ($blocked !== null) {
            throw self::problem($blocked);
        }
    }

    /** @param array{scope: string, limit_micros: int, spent_micros: int, estimate_micros: int} $blocked */
    public static function problem(array $blocked): Problem
    {
        return Problem::make(403, 'message-budget-reached',
            'The monthly message budget stops marketing campaigns at 100%. Raise the budget or turn the hard stop off to send.', $blocked);
    }
}
