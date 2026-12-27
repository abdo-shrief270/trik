<?php

declare(strict_types=1);

namespace App\Support\Workspaces;

use App\Support\Cache\Generational;
use App\Support\Realtime\Live;
use App\Support\Sharding\Catalog;

/**
 * Is a workspace suspended by Trik staff (#423)? Read on every workspace request and every send, so it's cached in the
 * shared cache (Redis) for a minute under a generation (Generational, #514): a suspension reaches every Octane worker at
 * once, and a read that was in flight while staff suspended the workspace can't put "active" back in the cache.
 * Cache down: the `workspaces` table is read directly, so a suspended workspace is never treated as active.
 * Reads the `workspaces` registry table directly (no row-level security), outside any module.
 */
final class WorkspaceStatus
{
    private const string NAME = 'ws-suspended';

    private const int TTL = 60;

    public static function suspended(string $workspaceId): bool
    {
        return Generational::remember(self::NAME, $workspaceId, self::TTL, fn (): bool => Catalog::table('workspaces')
            ->where('id', $workspaceId)->whereNotNull('suspended_at')->exists()) === true;
    }

    /** Call in the transaction that suspends, reactivates or deletes the workspace (bumps again after commit). */
    public static function invalidate(string $workspaceId): void
    {
        Generational::invalidate(self::NAME, $workspaceId);
        Live::changed($workspaceId, 'workspace');
    }

    /** The name callers used before generations: the same as invalidate(). */
    public static function forget(string $workspaceId): void
    {
        self::invalidate($workspaceId);
    }
}
