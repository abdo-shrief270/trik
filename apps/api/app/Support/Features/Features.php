<?php

declare(strict_types=1);

namespace App\Support\Features;

use App\Support\Cache\Generational;
use App\Support\Sharding\Catalog;

/**
 * Which features a workspace has (#422). In order:
 *  1. an override in `workspace_features` (set by staff in Trik HQ, with a reason), on or off;
 *  2. System Lab (sandbox) workspaces get every feature (ADR 0014);
 *  3. the config default, `trik.features.*`: 'all', 'none', or a comma-separated list of workspace ids.
 *
 * A workspace's overrides and sandbox flag are cached in the shared cache (Redis) for 5 minutes under a generation
 * (Generational, #514) that every change bumps, so all Octane workers see a change at once and a read in flight during
 * the change can't put the old state back. Cache down: read from the catalog directly. Reads `workspaces` and
 * `workspace_features` directly: both are registry tables (no row-level security), and this runs outside any one module.
 */
final class Features
{
    private const string NAME = 'features';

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

    /**
     * Every known feature and whether it is on for the workspace (what clients show or hide, #32): the same rules as
     * enabled() and the "feature:" middleware, from one cached read.
     *
     * @return array<string, bool>
     */
    public static function all(string $workspaceId): array
    {
        $state = self::state($workspaceId);
        $features = [];
        foreach (self::known() as $feature) {
            $features[$feature] = $state['overrides'][$feature] ?? ($state['sandbox'] || self::byConfig($feature, $workspaceId));
        }

        return $features;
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
        return Generational::remember(self::NAME, $workspaceId, self::TTL, function () use ($workspaceId): array {
            $overrides = [];
            foreach (Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->get(['feature', 'enabled']) as $row) {
                $overrides[(string) $row->feature] = (bool) $row->enabled;
            }

            return ['sandbox' => (bool) Catalog::table('workspaces')->where('id', $workspaceId)->value('sandbox'), 'overrides' => $overrides];
        });
    }

    /** Call in the transaction that changes a workspace's overrides or sandbox flag (bumps again after commit). */
    public static function invalidate(string $workspaceId): void
    {
        Generational::invalidate(self::NAME, $workspaceId);
    }

    /** The name callers used before generations: the same as invalidate(). */
    public static function forget(string $workspaceId): void
    {
        self::invalidate($workspaceId);
    }
}
