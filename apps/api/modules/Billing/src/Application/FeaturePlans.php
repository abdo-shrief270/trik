<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Features\WorkspacePlans;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use Illuminate\Database\DatabaseManager;
use Modules\Billing\Domain\Plan;
use stdClass;

/**
 * The plan each workspace is on, for features sold by plan (feature flags v2). Read outside the workspace (the
 * "feature:" gate, jobs, Trik HQ) through the narrow definer functions billing_feature_plan() and
 * billing_feature_plans() on the workspace's shard: the plan key (`trial` during the trial), the trial's end and the
 * term's end, nothing else. Cached by App\Support\Features with the workspace's other feature state; every write to a
 * subscription calls AccessCache::invalidate(), which invalidates that too. Stateless (Octane).
 */
final class FeaturePlans implements WorkspacePlans
{
    public function __construct(private readonly ShardDirectory $directory, private readonly Shards $shards, private readonly DatabaseManager $db, private readonly Plans $plans) {}

    public function of(string $workspaceId): ?array
    {
        /** @var stdClass|null $row */
        $row = $this->directory->connection($workspaceId)->selectOne('select plan, until, period_end from billing_feature_plan(?)', [$workspaceId]);

        return $row === null ? null : self::row($row);
    }

    public function all(): array
    {
        $out = [];
        $seen = [];
        foreach ($this->shards->ids() as $id) {
            $connection = $this->shards->app($id);
            if (isset($seen[$connection])) {
                continue;
            }
            $seen[$connection] = true;
            /** @var list<stdClass> $rows */
            $rows = $this->db->connection($connection)->select('select workspace_id, plan, until, period_end from billing_feature_plans()');
            foreach ($rows as $row) {
                $out[(string) $row->workspace_id] = self::row($row);
            }
        }

        return $out;
    }

    public function keys(): array
    {
        return [self::TRIAL, ...self::cheapestFirst($this->plans->all())];
    }

    public function offered(): array
    {
        return self::cheapestFirst(array_values(array_filter($this->plans->all(), static fn (Plan $p): bool => $p->active)));
    }

    public function names(): array
    {
        $names = [];
        foreach ($this->plans->all() as $plan) {
            $names[$plan->key] = ['ar' => $plan->nameAr !== '' ? $plan->nameAr : $plan->name, 'en' => $plan->name];
        }

        return $names;
    }

    /**
     * @param  list<Plan>  $plans
     * @return list<string>
     */
    private static function cheapestFirst(array $plans): array
    {
        usort($plans, static fn (Plan $a, Plan $b): int => [$a->monthlyPrice, $a->key] <=> [$b->monthlyPrice, $b->key]);

        return array_values(array_filter(array_map(static fn (Plan $p): string => $p->key, $plans), static fn (string $key): bool => $key !== self::TRIAL));
    }

    /** @return array{plan: string, until: string|null, period_end: string|null} */
    private static function row(stdClass $row): array
    {
        return [
            'plan' => (string) $row->plan,
            'until' => $row->until !== null ? (string) $row->until : null,
            'period_end' => $row->period_end !== null ? (string) $row->period_end : null,
        ];
    }
}
