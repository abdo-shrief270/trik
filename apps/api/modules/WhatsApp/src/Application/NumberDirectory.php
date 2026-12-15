<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/** Which numbers the active workspace can send from, for other modules. */
final class NumberDirectory
{
    public function isActive(string $numberId): bool
    {
        return WhatsAppNumber::query()->whereKey($numberId)->where('status', 'active')->exists();
    }

    /** The workspace's first connected number, when nothing more specific is set (never the test number, #268). */
    public function defaultNumberId(): ?string
    {
        $id = WhatsAppNumber::query()->where('status', 'active')->where('is_test', false)->orderBy('created_at')->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * Each number's default team for new conversations (#267), in the active workspace: number id => team id (or null).
     * One query for the batch; numbers that don't exist here are left out.
     *
     * @param  list<string>  $numberIds
     * @return array<string, string|null>
     */
    public function defaultTeams(array $numberIds): array
    {
        if ($numberIds === []) {
            return [];
        }

        /** @var array<string, string|null> $teams */
        $teams = WhatsAppNumber::query()->whereIn('id', array_values(array_unique($numberIds)))->pluck('default_team_id', 'id')->all();

        return $teams;
    }
}
