<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;

/** Which stores the active workspace has connected, for the setup checklist: platforms and the first one's date. */
final class ConnectedStores
{
    /** @return array{platforms: list<string>, since: string|null} oldest first */
    public function standing(): array
    {
        $stores = Store::query()->where('status', StoreStatus::Active->value)->orderBy('created_at')->orderBy('id')->limit(50)->get(['id', 'platform', 'installed_at', 'created_at']);

        $first = $stores->first();

        return [
            'platforms' => array_values(array_unique($stores->map(fn (Store $s): string => $s->platform->value)->all())),
            'since' => $first === null ? null : ($first->installed_at ?? $first->created_at)->toIso8601String(),
        ];
    }
}
