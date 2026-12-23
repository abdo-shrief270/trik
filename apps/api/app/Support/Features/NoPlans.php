<?php

declare(strict_types=1);

namespace App\Support\Features;

/** No billing: no workspace is on a plan, so features sold by plan are only on for picked customers. */
final class NoPlans implements WorkspacePlans
{
    public function of(string $workspaceId): ?array
    {
        return null;
    }

    public function all(): array
    {
        return [];
    }

    public function keys(): array
    {
        return [self::TRIAL];
    }

    public function offered(): array
    {
        return [];
    }

    public function names(): array
    {
        return [];
    }
}
