<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Identity\UserLookup;
use App\Support\Limits\Limit;
use App\Support\Limits\LimitScope;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Per-account limit overrides from Trik HQ (#424). An override wins over config `trik.limits.<key>.default`; clearing
 * it (null) returns the account to the default. Staff with platform.accounts.manage can set any value up to the
 * config ceiling, and lower any value; a value above the ceiling (and above the current one) also needs
 * platform.limits.above_ceiling. Every change has a reason and is audited (`limit.changed`) in the same transaction.
 * The seller is not notified.
 */
final class LimitOverrides
{
    public function __construct(
        private readonly PlatformAudit $audit,
        private readonly StaffContext $staff,
        private readonly UserLookup $users,
    ) {}

    /**
     * Every limit of the scope, read from the catalog (not the cache).
     *
     * `default` is what applies without an override: the plan's value for the daily broadcast limit where billing is
     * on (`source` plan, `plan` names it), else config.
     *
     * @return list<array{key: string, scope: string, value: int, default: int, ceiling: int, source: string, plan: string|null, overridden_by: array{id: string|null, email: string|null}|null, reason: string|null, updated_at: string|null}>
     */
    public function list(LimitScope $scope, string $subjectId): array
    {
        $rows = Catalog::table('platform_limit_overrides')->where(PlatformAccountLimits::column($scope), $subjectId)->get()->keyBy('key');
        $by = $this->users->find(array_values(array_unique(array_filter($rows->pluck('updated_by')->map(fn (mixed $id): string => (string) $id)->all()))));

        return array_map(function (Limit $limit) use ($rows, $by, $scope, $subjectId): array {
            $row = $rows[$limit->value] ?? null;
            $staffId = $row?->updated_by !== null ? (string) $row->updated_by : null;
            $baseline = PlatformAccountLimits::baseline($limit, $subjectId);

            return [
                'key' => $limit->value,
                'scope' => $scope->value,
                'value' => $row !== null ? (int) $row->value : $baseline['value'],
                'default' => $baseline['value'],
                'ceiling' => $limit->ceiling(),
                'source' => $row !== null ? 'override' : $baseline['source'],
                'plan' => $baseline['plan'],
                'overridden_by' => $row === null ? null : ['id' => $staffId, 'email' => $staffId !== null ? ($by[$staffId]['email'] ?? null) : null],
                'reason' => $row !== null ? (string) $row->reason : null,
                'updated_at' => $row !== null ? Carbon::parse((string) $row->updated_at)->toIso8601String() : null,
            ];
        }, Limit::forScope($scope));
    }

    /**
     * Sets the override ($value) or clears it (null).
     *
     * @param  bool  $mayExceedCeiling  the staff member has platform.limits.above_ceiling
     */
    public function set(Limit $limit, string $subjectId, ?int $value, string $reason, bool $mayExceedCeiling): void
    {
        $scope = $limit->scope();
        $column = PlatformAccountLimits::column($scope);

        Catalog::transaction(function () use ($limit, $scope, $column, $subjectId, $value, $reason, $mayExceedCeiling): void {
            // one change at a time per account and key: the audit's "before" is exact, and two first overrides can't
            // both insert
            Catalog::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["limit:{$scope->value}:{$subjectId}:{$limit->value}"]);

            $existing = Catalog::table('platform_limit_overrides')->where($column, $subjectId)->where('key', $limit->value)->first();
            $overrideBefore = $existing !== null ? (int) $existing->value : null;
            $baseline = PlatformAccountLimits::baseline($limit, $subjectId)['value'];
            $before = $overrideBefore ?? $baseline;
            $ceiling = $limit->ceiling();

            // lowering is always allowed; raising past the ceiling is the owner's call
            if ($value !== null && $value > $ceiling && $value > $before && ! $mayExceedCeiling) {
                throw Problem::forbidden('limit-above-ceiling', "Above {$ceiling} needs the platform.limits.above_ceiling permission.");
            }

            if ($value === null) {
                Catalog::table('platform_limit_overrides')->where($column, $subjectId)->where('key', $limit->value)->delete();
            } elseif ($existing !== null) {
                Catalog::table('platform_limit_overrides')->where('id', $existing->id)->update([
                    'value' => $value, 'reason' => mb_substr($reason, 0, 500), 'updated_by' => $this->staff->userId(), 'updated_at' => now(),
                ]);
            } else {
                Catalog::table('platform_limit_overrides')->insert([
                    'id' => (string) Str::uuid7(), $column => $subjectId, 'key' => $limit->value, 'value' => $value,
                    'reason' => mb_substr($reason, 0, 500), 'updated_by' => $this->staff->userId(), 'updated_at' => now(),
                ]);
            }

            // a new cache generation now (Redis down: the change rolls back) and again once committed or rolled back,
            // so a read that loaded the old value before the commit can't be cached where readers look next
            PlatformAccountLimits::invalidate($scope, $subjectId);

            $this->audit->record('limit.changed', (string) $this->staff->email(), [$scope->value, $subjectId],
                $scope === LimitScope::Workspace ? $subjectId : null,
                $scope === LimitScope::Organization ? $subjectId : null,
                $reason,
                [
                    'key' => $limit->value,
                    'before' => $before,
                    'after' => $value ?? $baseline,
                    'override_before' => $overrideBefore,
                    'override' => $value,
                    'ceiling' => $ceiling,
                    'above_ceiling' => $value !== null && $value > $ceiling,
                ],
            );
        });
    }
}
