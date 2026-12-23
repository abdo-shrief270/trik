<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use Modules\Notifications\Domain\NotificationEvent;
use Modules\Notifications\Infrastructure\Models\Preference;

/** A person's notification choices in the active workspace (S1): every event and channel, the defaults filled in. */
final class NotificationPreferences
{
    /** @return array<string, array<string, bool>> */
    public function of(string $userId): array
    {
        return NotificationEvent::resolve(Preference::query()->find($userId)->settings ?? []);
    }

    /**
     * Changes some choices (the others stay); stores only what differs from the defaults.
     *
     * @param  array<string, array<string, bool>>  $changes  event => channel => on
     * @return array<string, array<string, bool>>
     */
    public function update(string $userId, array $changes): array
    {
        $current = $this->of($userId);
        foreach ($changes as $event => $channels) {
            foreach ($channels as $channel => $on) {
                $current[$event][$channel] = $on;
            }
        }
        $stored = [];
        foreach ($current as $event => $channels) {
            $diff = array_diff_assoc($channels, NotificationEvent::defaults($event));
            if ($diff !== []) {
                $stored[$event] = $diff;
            }
        }
        Preference::query()->updateOrCreate(['user_id' => $userId], ['settings' => $stored, 'updated_at' => now()]);

        return $current;
    }
}
