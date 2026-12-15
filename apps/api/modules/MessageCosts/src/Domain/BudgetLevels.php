<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Domain;

/**
 * The budget's alert levels (#136): 50, 80 and 100% of the monthly budget (scope `total`) and of each category cap
 * (scope = the category), each sent once a month. `alerted` on the budget keeps the month and the highest level sent
 * per scope: `{"month": "2026-12", "total": 80, "marketing": 50}`.
 */
final class BudgetLevels
{
    public const array LEVELS = [50, 80, 100];

    /**
     * The levels reached and not alerted yet, highest per scope.
     *
     * @param  array<string, int>  $categoryCaps  category => micros
     * @param  array<string, int>  $spentByCategory
     * @param  array<string, int>  $alerted  scope => level already sent this month
     * @return list<array{scope: string, level: int, spent: int, limit: int}>
     */
    public static function crossed(?int $monthly, array $categoryCaps, int $spent, array $spentByCategory, array $alerted): array
    {
        $caps = $monthly === null ? [] : ['total' => [$monthly, $spent]];
        foreach ($categoryCaps as $category => $cap) {
            $caps[$category] = [$cap, $spentByCategory[$category] ?? 0];
        }

        $out = [];
        foreach ($caps as $scope => [$limit, $used]) {
            $level = self::level($used, $limit);
            if ($level !== null && $level > ($alerted[$scope] ?? 0)) {
                $out[] = ['scope' => (string) $scope, 'level' => $level, 'spent' => $used, 'limit' => $limit];
            }
        }

        return $out;
    }

    /** The highest level reached (null: under 50%). A budget of 0 is reached by the first cost. */
    public static function level(int $spent, int $limit): ?int
    {
        $reached = null;
        foreach (self::LEVELS as $level) {
            if ($limit <= 0 ? $spent > 0 : $spent * 100 >= $limit * $level) {
                $reached = $level;
            }
        }

        return $reached;
    }

    /** Spent out of the budget in whole percent, rounded down. */
    public static function percent(int $spent, int $limit): int
    {
        return $limit <= 0 ? 100 : intdiv($spent * 100, $limit);
    }

    /**
     * The levels alerted in $month (another month's don't count).
     *
     * @return array<string, int>
     */
    public static function alertedIn(string $month, mixed $alerted): array
    {
        if (! is_array($alerted) || ($alerted['month'] ?? null) !== $month) {
            return [];
        }
        $out = [];
        foreach ($alerted as $scope => $level) {
            if ($scope !== 'month' && is_int($level)) {
                $out[(string) $scope] = $level;
            }
        }

        return $out;
    }
}
