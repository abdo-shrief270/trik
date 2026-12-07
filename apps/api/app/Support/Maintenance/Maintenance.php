<?php

declare(strict_types=1);

namespace App\Support\Maintenance;

use App\Support\Sharding\Catalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Read-only maintenance mode (#434, ADR 0013 §8), set by Trik staff in Trik HQ. Read on every app write, so it is
 * cached (10 s) and forgotten on change; if it can't be read, the app stays writable (failing open: an unreadable
 * flag must not take the product down).
 */
final class Maintenance
{
    private const string KEY = 'platform-maintenance';

    private const int TTL = 10;

    /** @return array{enabled: bool, message_ar: string|null, message_en: string|null, since: string|null} */
    public static function state(): array
    {
        try {
            /** @var array{enabled: bool, message_ar: string|null, message_en: string|null, since: string|null} */
            return Cache::remember(self::KEY, self::TTL, function (): array {
                $row = Catalog::table('platform_maintenance')->where('id', 1)->first();

                return [
                    'enabled' => (bool) ($row->enabled ?? false),
                    'message_ar' => isset($row->message_ar) ? (string) $row->message_ar : null,
                    'message_en' => isset($row->message_en) ? (string) $row->message_en : null,
                    'since' => isset($row->changed_at) && ($row->enabled ?? false) ? Carbon::parse((string) $row->changed_at)->utc()->toIso8601String() : null,
                ];
            });
        } catch (Throwable $e) {
            report($e);

            return ['enabled' => false, 'message_ar' => null, 'message_en' => null, 'since' => null];
        }
    }

    public static function enabled(): bool
    {
        return self::state()['enabled'];
    }

    public static function forget(): void
    {
        Cache::forget(self::KEY);
        Catalog::afterCommit(fn () => Cache::forget(self::KEY));
    }
}
