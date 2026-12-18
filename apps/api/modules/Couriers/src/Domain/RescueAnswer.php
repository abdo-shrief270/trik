<?php

declare(strict_types=1);

namespace Modules\Couriers\Domain;

/**
 * The buttons of a delivery rescue message (#196): reply payloads `trik:dr1:<choice>:<rescue id>`, where the choice is
 * `tomorrow`, `later` (show more days), `addr` (correct the address) or `d<YYYYMMDD>` (a day).
 */
final class RescueAnswer
{
    public const PREFIX = 'trik:dr1:';

    public static function payload(string $choice, string $rescueId): string
    {
        return self::PREFIX.$choice.':'.$rescueId;
    }

    /** @return array{0: string, 1: string}|null [choice, rescue id] */
    public static function parse(?string $replyId): ?array
    {
        if ($replyId === null || ! str_starts_with($replyId, self::PREFIX)) {
            return null;
        }
        $parts = explode(':', substr($replyId, strlen(self::PREFIX)));
        if (count($parts) !== 2 || preg_match('/^(tomorrow|later|addr|d\d{8})$/', $parts[0]) !== 1
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $parts[1]) !== 1) {
            return null;
        }

        return [$parts[0], $parts[1]];
    }
}
