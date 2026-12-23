<?php

declare(strict_types=1);

namespace App\Support\Features;

/**
 * A workspace's place in a feature's percent steps: a stable hash of the feature and the workspace, 0 to 99. A
 * workspace is in a step of p percent when its place is below p, so raising the percent never turns anyone off, and
 * each feature orders the workspaces differently (the same shops aren't always first).
 */
final class Rollout
{
    public static function place(string $feature, string $workspaceId): int
    {
        return (int) (hexdec(substr(hash('sha256', $feature.':'.strtolower($workspaceId)), 0, 8)) % 100);
    }

    public static function in(string $feature, string $workspaceId, int $percent): bool
    {
        return $percent >= 100 || ($percent > 0 && self::place($feature, $workspaceId) < $percent);
    }
}
