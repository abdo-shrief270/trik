<?php

declare(strict_types=1);

namespace App\Support\Workspaces;

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Cache;

/**
 * Is a workspace suspended by Trik staff (#423)? Read on every workspace request and every send, so it's cached in the
 * shared cache (Redis) for a minute and cleared when staff suspend or reactivate it, so all Octane workers agree at once.
 * Reads the `workspaces` registry table directly (no row-level security), outside any module.
 */
final class WorkspaceStatus
{
    private const int TTL = 60;

    public static function suspended(string $workspaceId): bool
    {
        return (bool) Cache::remember(self::key($workspaceId), self::TTL, fn (): bool => Catalog::table('workspaces')
            ->where('id', $workspaceId)->whereNotNull('suspended_at')->exists());
    }

    public static function forget(string $workspaceId): void
    {
        Cache::forget(self::key($workspaceId));
    }

    private static function key(string $workspaceId): string
    {
        return "workspace-suspended:{$workspaceId}";
    }
}
