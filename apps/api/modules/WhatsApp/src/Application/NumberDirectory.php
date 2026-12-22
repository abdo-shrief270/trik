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

    /**
     * A connected number's phone, as digits (wa.me format), in the active workspace; null when it isn't connected or
     * its phone isn't known yet (click-to-chat links, #139).
     */
    public function phoneDigits(string $numberId): ?string
    {
        $phone = WhatsAppNumber::query()->whereKey($numberId)->where('status', 'active')->value('display_phone_number');
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return strlen($digits) >= 6 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * The phones of the active workspace's connected business numbers, as digits (international, no plus), oldest first;
     * never the test number (#268) or a number whose phone isn't known yet. For signals such as Trik HQ's check that a
     * workspace's declared country matches its number's calling code (Billing, owner decision 2026-12-21).
     *
     * @return list<string>
     */
    public function businessPhones(): array
    {
        $phones = [];
        foreach (WhatsAppNumber::query()->where('status', 'active')->where('is_test', false)->orderBy('created_at')->limit(20)->pluck('display_phone_number') as $phone) {
            $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
            if (strlen($digits) >= 6 && strlen($digits) <= 15) {
                $phones[] = $digits;
            }
        }

        return $phones;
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
