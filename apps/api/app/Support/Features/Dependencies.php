<?php

declare(strict_types=1);

namespace App\Support\Features;

use LogicException;

/**
 * What a feature needs to be useful, declared in code (FLAGS.md, "Rollout"). A feature whose need resolves to off
 * resolves to off, with that need as the reason, once Trik HQ's rules decide either of the two: a feature without a rule
 * whose need is off by config or by an override keeps today's behaviour, so deploying this changes nothing.
 * No cycles: DependenciesTest walks the graph.
 */
final class Dependencies
{
    /** feature => the features it needs */
    public const array NEEDS = [
        'risk_actions' => ['risk'],
        'deposits' => ['risk_actions'],
        'deposit_links' => ['deposits'],
        'commerce_woocommerce' => ['commerce'],
        'commerce_sheets' => ['commerce'],
        'commerce_custom' => ['commerce'],
        'store_pages' => ['commerce'],
        'ai_agent' => ['ai_assist'],
    ];

    /** @return list<string> */
    public static function needs(string $feature): array
    {
        return self::NEEDS[$feature] ?? [];
    }

    /** @return list<string> the features that need this one directly */
    public static function neededBy(string $feature): array
    {
        $by = [];
        foreach (self::NEEDS as $dependent => $needs) {
            if (in_array($feature, $needs, true)) {
                $by[] = $dependent;
            }
        }

        return $by;
    }

    /**
     * Every feature this one needs, directly or not, nearest first.
     *
     * @return list<string>
     */
    public static function allNeeds(string $feature): array
    {
        $seen = [];
        $queue = self::needs($feature);
        while ($queue !== []) {
            $next = array_shift($queue);
            if (isset($seen[$next])) {
                continue;
            }
            $seen[$next] = true;
            array_push($queue, ...self::needs($next));
        }

        return array_keys($seen);
    }

    /** Throws when the declared graph has a cycle (a feature that ends up needing itself). */
    public static function assertAcyclic(): void
    {
        foreach (array_keys(self::NEEDS) as $feature) {
            if (in_array($feature, self::allNeeds($feature), true)) {
                throw new LogicException("Feature {$feature} needs itself.");
            }
        }
    }
}
