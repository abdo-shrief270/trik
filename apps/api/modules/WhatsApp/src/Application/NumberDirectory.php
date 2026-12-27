<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Database\Kept;
use App\Support\Tenancy\TenantContext;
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

    /**
     * The workspace's first connected number for the setup checklist: a real one before the test number. Null: none yet.
     *
     * @return array{phone: string|null, test: bool, connected_at: string|null}|null
     */
    public function first(): ?array
    {
        $number = WhatsAppNumber::query()->where('status', 'active')->orderBy('is_test')->orderBy('created_at')->first(['id', 'display_phone_number', 'is_test', 'created_at']);

        return $number === null ? null : [
            'phone' => $number->display_phone_number,
            'test' => (bool) $number->is_test,
            'connected_at' => $number->created_at?->toIso8601String(),
        ];
    }

    /** The workspace's first connected number, when nothing more specific is set (never the test number, #268). */
    public function defaultNumberId(): ?string
    {
        $id = WhatsAppNumber::query()->where('status', 'active')->where('is_test', false)->orderBy('created_at')->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * The number the store's orders are confirmed from, for a status line: the preferred one, else the first connected one,
     * else the one disconnected last. Never the test number unless it is the preferred one. Null when there never was one.
     *
     * @return array{id: string, connected: bool, phone: string|null, quality: 'good'|'medium'|'low'|null, disconnected_at: string|null, verified: bool}|null
     */
    public function standing(?string $preferredId): ?array
    {
        $number = $preferredId === null ? null : WhatsAppNumber::query()->whereKey($preferredId)->first();
        if ($number?->status !== 'active') { // the sender falls back to another connected number too (ConfirmationEngine)
            $number = WhatsAppNumber::query()->where('status', 'active')->where('is_test', false)->orderBy('created_at')->first() ?? $number
                ?? WhatsAppNumber::query()->where('is_test', false)->orderByRaw('disconnected_at desc nulls last')->orderByDesc('created_at')->first();
        }

        return $number === null ? null : [
            'id' => $number->id,
            'connected' => $number->status === 'active',
            'phone' => $number->display_phone_number,
            'quality' => match (strtoupper((string) $number->quality_rating)) {
                'GREEN' => 'good', 'YELLOW' => 'medium', 'RED' => 'low', default => null,
            },
            'disconnected_at' => $number->status === 'active' ? null : $number->disconnected_at?->toIso8601String(),
            'verified' => $number->webhook_verified_at !== null,
        ];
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

        $rows = Kept::select('select id, default_team_id from whatsapp_numbers where id = any(?::uuid[]) and workspace_id = ?', [Kept::array(array_unique($numberIds)), app(TenantContext::class)->require()]);
        /** @var array<string, string|null> $teams */
        $teams = array_column($rows, 'default_team_id', 'id');

        return $teams;
    }
}
