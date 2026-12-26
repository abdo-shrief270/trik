<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * Feature flags per workspace, from Trik HQ (#422). An override (on or off, with an optional end) wins over the
 * feature's rule and config `trik.features.*` (only an emergency off beats it); clearing it returns the workspace to
 * the rules. Every change has a reason and is audited.
 */
final class WorkspaceFeatures
{
    public function __construct(private readonly PlatformAudit $audit, private readonly StaffContext $staff) {}

    /**
     * Every feature for the workspace: on or off, and why (`rule`, the resolver's deciding rule, with `detail`: the need
     * that is off, the plan, the percent of a step it is waiting for). `source` and `default` are kept as before.
     *
     * @return list<array{feature: string, enabled: bool, source: string, default: bool, rule: string, detail: string|null, reason: string|null, ends_at: string|null, updated_at: string|null}>
     */
    public function list(string $workspaceId): array
    {
        $rows = Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->get()->keyBy('feature');
        $sandbox = Features::state($workspaceId)['sandbox'];
        $decisions = Features::decideAll($workspaceId);

        return array_map(function (string $feature) use ($rows, $sandbox, $workspaceId, $decisions): array {
            $row = $rows[$feature] ?? null;
            $decision = $decisions[$feature];
            $expired = $row !== null && $row->ends_at !== null && Registry::ts($row->ends_at) <= Registry::now();

            return [
                'feature' => $feature,
                'enabled' => $decision->on,
                'source' => $row !== null && ! $expired ? 'override' : ($sandbox ? 'lab' : 'default'),
                'default' => Features::byConfig($feature, $workspaceId),
                'rule' => $decision->rule,
                'detail' => $decision->detail,
                'reason' => $row !== null && ! $expired ? (string) $row->reason : null,
                'ends_at' => $row !== null && $row->ends_at !== null && ! $expired ? CarbonImmutable::parse((string) $row->ends_at)->toIso8601ZuluString() : null,
                'updated_at' => $row !== null ? (string) $row->updated_at : null,
            ];
        }, Features::known());
    }

    /**
     * Turn a feature on or off for a workspace, or clear the override (null) to follow the rules again. An optional end
     * (`$endsAt`): the override stops counting at that time (evaluated when read; the scheduler removes it and audits).
     */
    public function set(string $workspaceId, string $feature, ?bool $enabled, string $reason, ?CarbonImmutable $endsAt = null): void
    {
        if (! in_array($feature, Features::known(), true)) {
            throw new InvalidArgumentException("Unknown feature {$feature}.");
        }
        Catalog::transaction(function () use ($workspaceId, $feature, $enabled, $reason, $endsAt): void {
            $this->lock($workspaceId, $feature);
            $this->write($workspaceId, $feature, $enabled, $reason, $endsAt);
        });
    }

    /**
     * Turns a feature on for a workspace unless its staff already decided: an override that is on is left as it is, and one
     * that is off is never undone here (checked under the lock set() takes, so two people can't cross). True when it wrote.
     *
     * @param  array<string, string>  $data  added to the audit entry (which set it was turned on with)
     */
    public function turnOn(string $workspaceId, string $feature, string $reason, array $data = []): bool
    {
        if (! in_array($feature, Features::known(), true)) {
            throw new InvalidArgumentException("Unknown feature {$feature}.");
        }

        return Catalog::transaction(function () use ($workspaceId, $feature, $reason, $data): bool {
            $this->lock($workspaceId, $feature);
            $decided = Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->where('feature', $feature)
                ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists();
            if (! $decided) {
                $this->write($workspaceId, $feature, true, $reason, null, $data);
            }

            return ! $decided;
        });
    }

    /** One change to a workspace's feature at a time. */
    private function lock(string $workspaceId, string $feature): void
    {
        Catalog::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["workspace-feature:{$workspaceId}:{$feature}"]);
    }

    /** @param  array<string, string>  $data */
    private function write(string $workspaceId, string $feature, ?bool $enabled, string $reason, ?CarbonImmutable $endsAt, array $data = []): void
    {
        $before = Features::enabled($feature, $workspaceId);
        if ($enabled === null) {
            Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->where('feature', $feature)->delete();
        } else {
            Catalog::table('workspace_features')->upsert(
                [['workspace_id' => $workspaceId, 'feature' => $feature, 'enabled' => $enabled, 'reason' => mb_substr($reason, 0, 500), 'ends_at' => $endsAt, 'updated_by' => $this->staff->userId(), 'updated_at' => now()]],
                ['workspace_id', 'feature'],
                ['enabled', 'reason', 'ends_at', 'updated_by', 'updated_at'],
            );
        }
        // a new cache generation now (Redis down: the change rolls back), and again once committed or rolled back:
        // "after" below refills the cache inside this transaction, with a value that only exists if it commits
        Features::invalidate($workspaceId);
        $this->audit->record('flags.changed', (string) $this->staff->email(), ['workspace', $workspaceId], $workspaceId, null, $reason, [
            'feature' => $feature,
            'before' => $before,
            'override' => $enabled,
            'ends_at' => $endsAt?->toIso8601ZuluString(),
            'after' => Features::enabled($feature, $workspaceId),
            ...$data,
        ]);
    }
}
