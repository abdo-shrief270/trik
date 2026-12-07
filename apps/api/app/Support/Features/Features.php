<?php

declare(strict_types=1);

namespace App\Support\Features;

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Cache;

/**
 * Which features a workspace has (#422). In order:
 *  1. an override in `workspace_features` (set by staff in Trik HQ, with a reason), on or off;
 *  2. System Lab (sandbox) workspaces get every feature (ADR 0014);
 *  3. the config default, `trik.features.*`: 'all', 'none', or a comma-separated list of workspace ids.
 *
 * A workspace's overrides and sandbox flag are cached in the shared cache (Redis) for 5 minutes and forgotten on every
 * change, so all Octane workers see a change at once. Reads `workspaces` and `workspace_features` directly: both are
 * registry tables (no row-level security), and this runs outside any one module.
 */
final class Features
{
    private const int TTL = 300;

    /** @return list<string> the features Trik knows (the config keys) */
    public static function known(): array
    {
        /** @var array<string, mixed> $config */
        $config = config('trik.features', []);

        return array_keys($config);
    }

    public static function enabled(string $feature, ?string $workspaceId): bool
    {
        if ($workspaceId !== null) {
            $state = self::state($workspaceId);
            if (array_key_exists($feature, $state['overrides'])) {
                return $state['overrides'][$feature];
            }
            if ($state['sandbox']) {
                return true;
            }
        }

        return self::byConfig($feature, $workspaceId);
    }

    /** What the config alone says (the default staff see next to an override). */
    public static function byConfig(string $feature, ?string $workspaceId): bool
    {
        $setting = trim((string) config("trik.features.{$feature}", 'none'));

        return match ($setting) {
            'all' => true,
            'none', '' => false,
            default => $workspaceId !== null && in_array($workspaceId, array_map('trim', explode(',', $setting)), true),
        };
    }

    /** @return array{sandbox: bool, overrides: array<string, bool>} */
    public static function state(string $workspaceId): array
    {
        /** @var array{sandbox: bool, overrides: array<string, bool>} */
        return Cache::remember(self::key($workspaceId), self::TTL, function () use ($workspaceId): array {
            $overrides = [];
            foreach (Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->get(['feature', 'enabled']) as $row) {
                $overrides[(string) $row->feature] = (bool) $row->enabled;
            }

            return ['sandbox' => (bool) Catalog::table('workspaces')->where('id', $workspaceId)->value('sandbox'), 'overrides' => $overrides];
        });
    }

    /** Call after changing a workspace's overrides or sandbox flag. */
    public static function forget(string $workspaceId): void
    {
        Cache::forget(self::key($workspaceId));
    }

    private static function key(string $workspaceId): string
    {
        return "features:{$workspaceId}";
    }
}
