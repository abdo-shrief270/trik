<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Features\Features;
use App\Support\Sharding\Catalog;
use InvalidArgumentException;

/**
 * Feature flags per workspace, from Trik HQ (#422). An override (on or off) wins over config `trik.features.*`;
 * clearing it returns the workspace to the config default. Every change has a reason and is audited.
 */
final class WorkspaceFeatures
{
    public function __construct(private readonly PlatformAudit $audit, private readonly StaffContext $staff) {}

    /** @return list<array{feature: string, enabled: bool, source: string, default: bool, reason: string|null, updated_at: string|null}> */
    public function list(string $workspaceId): array
    {
        $rows = Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->get()->keyBy('feature');
        $sandbox = Features::state($workspaceId)['sandbox'];

        return array_map(function (string $feature) use ($rows, $sandbox, $workspaceId): array {
            $row = $rows[$feature] ?? null;
            $default = Features::byConfig($feature, $workspaceId);

            return [
                'feature' => $feature,
                'enabled' => Features::enabled($feature, $workspaceId),
                'source' => $row !== null ? 'override' : ($sandbox ? 'lab' : 'default'),
                'default' => $default,
                'reason' => $row !== null ? (string) $row->reason : null,
                'updated_at' => $row !== null ? (string) $row->updated_at : null,
            ];
        }, Features::known());
    }

    /** Turn a feature on or off for a workspace, or clear the override (null) to follow the config default. */
    public function set(string $workspaceId, string $feature, ?bool $enabled, string $reason): void
    {
        if (! in_array($feature, Features::known(), true)) {
            throw new InvalidArgumentException("Unknown feature {$feature}.");
        }
        $before = Features::enabled($feature, $workspaceId);

        Catalog::transaction(function () use ($workspaceId, $feature, $enabled, $reason, $before): void {
            if ($enabled === null) {
                Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->where('feature', $feature)->delete();
            } else {
                Catalog::table('workspace_features')->upsert(
                    [['workspace_id' => $workspaceId, 'feature' => $feature, 'enabled' => $enabled, 'reason' => mb_substr($reason, 0, 500), 'updated_by' => $this->staff->userId(), 'updated_at' => now()]],
                    ['workspace_id', 'feature'],
                    ['enabled', 'reason', 'updated_by', 'updated_at'],
                );
            }
            Features::forget($workspaceId);
            // "after" below refills the cache inside this transaction: forget it again once committed, so a rollback
            // can never leave a value in the cache that didn't happen
            Catalog::afterCommit(fn () => Features::forget($workspaceId));
            $this->audit->record('flags.changed', (string) $this->staff->email(), ['workspace', $workspaceId], $workspaceId, null, $reason, [
                'feature' => $feature,
                'before' => $before,
                'override' => $enabled,
                'after' => Features::enabled($feature, $workspaceId),
            ]);
        });
    }
}
