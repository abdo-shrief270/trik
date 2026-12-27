<?php

declare(strict_types=1);

namespace App\Support\Maintenance;

use App\Support\Cache\Generational;
use App\Support\Realtime\Live;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Read-only maintenance mode (#434, ADR 0013 §8), set by Trik staff in Trik HQ. Read on every app write, so it is
 * cached (10 s) under a generation that every change bumps (Generational, #514). Cache down: the catalog is read
 * directly. If neither can be read, the app stays writable (failing open: an unreadable flag must not take the product
 * down).
 */
final class Maintenance
{
    private const string NAME = 'maintenance';

    /** One platform-wide row. */
    private const string ID = 'platform';

    private const int TTL = 10;

    /** @return array{enabled: bool, message_ar: string|null, message_en: string|null, since: string|null} */
    public static function state(): array
    {
        try {
            /** @var array{enabled: bool, message_ar: string|null, message_en: string|null, since: string|null} */
            return Generational::remember(self::NAME, self::ID, self::TTL, function (): array {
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

    /** Call when the row changes, in its transaction if there is one (bumps again after commit). */
    public static function invalidate(): void
    {
        Generational::invalidate(self::NAME, self::ID);
        Live::everyone('notices');
    }

    /** The name callers used before generations: the same as invalidate(). */
    public static function forget(): void
    {
        self::invalidate();
    }
}
