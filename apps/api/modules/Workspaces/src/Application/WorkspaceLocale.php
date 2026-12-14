<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Sharding\ShardMirror;
use App\Support\Sharding\Shards;
use DateTimeZone;
use Modules\Workspaces\Infrastructure\Models\Workspace;

/**
 * Local formats of a workspace (#92): time zone (default Africa/Cairo) and currency (default EGP). Read by the risk
 * score (the hour an order was placed) and the messages Trik sends customers (amounts).
 */
final class WorkspaceLocale
{
    public const DEFAULT_TIMEZONE = 'Africa/Cairo';

    public const DEFAULT_CURRENCY = 'EGP';

    public const CURRENCIES = ['EGP', 'SAR', 'AED', 'KWD', 'QAR', 'BHD', 'OMR', 'JOD', 'USD', 'EUR'];

    /** How amounts are written in Arabic messages. */
    private const SYMBOLS_AR = ['EGP' => 'ج.م', 'SAR' => 'ر.س', 'AED' => 'د.إ', 'KWD' => 'د.ك', 'QAR' => 'ر.ق', 'BHD' => 'د.ب', 'OMR' => 'ر.ع', 'JOD' => 'د.أ'];

    public function __construct(private readonly AuditLog $audit, private readonly ShardMirror $mirror, private readonly Shards $shards) {}

    /** @return array{timezone: string, currency: string} */
    public function get(string $workspaceId): array
    {
        // workspaces is a registry table (no RLS); each shard keeps a copy of its rows
        $row = Workspace::query()->whereKey($workspaceId)->first(['timezone', 'currency']);

        return [
            'timezone' => is_string($row?->getAttribute('timezone')) ? $row->getAttribute('timezone') : self::DEFAULT_TIMEZONE,
            'currency' => is_string($row?->getAttribute('currency')) ? trim($row->getAttribute('currency')) : self::DEFAULT_CURRENCY,
        ];
    }

    public function timezone(string $workspaceId): string
    {
        return $this->get($workspaceId)['timezone'];
    }

    /**
     * @param  array{timezone?: string, currency?: string}  $changes
     * @return array{timezone: string, currency: string}
     */
    public function update(string $workspaceId, array $changes, ?string $actorId): array
    {
        $before = $this->get($workspaceId);
        $after = [...$before, ...array_intersect_key($changes, $before)];
        if ($after === $before) {
            return $before;
        }

        $this->shards->catalogTransaction(function () use ($workspaceId, $before, $after, $actorId): void {
            Workspace::query()->whereKey($workspaceId)->update($after);
            $this->mirror->workspace($workspaceId);
            $this->audit->workspace($workspaceId, 'workspace.settings_changed', $actorId, data: ['from' => array_diff_assoc($before, $after), 'to' => array_diff_assoc($after, $before)]);
        });

        return $after;
    }

    public static function validTimezone(string $tz): bool
    {
        return in_array($tz, DateTimeZone::listIdentifiers(), true);
    }

    /** "950 ج.م" (Arabic) or "950 EGP": Western digits, minor units in. */
    public static function money(int $minor, string $currency, string $language = 'ar'): string
    {
        $amount = number_format($minor / 100, $minor % 100 === 0 ? 0 : 2);

        return $amount.' '.($language === 'ar' ? (self::SYMBOLS_AR[$currency] ?? $currency) : $currency);
    }
}
