<?php

declare(strict_types=1);

namespace Modules\Inbox\Domain;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

/**
 * When a snoozed conversation wakes (#67), in the workspace's time zone: an ISO 8601 time (without an offset it is
 * read in that zone), or a preset at 09:00 local time. Between one minute and 90 days ahead.
 */
final class SnoozeTime
{
    public const array PRESETS = ['tomorrow', 'next_week'];

    public const int MAX_DAYS = 90;

    public static function resolve(?string $until, ?string $preset, string $timezone, DateTimeInterface $now): DateTimeImmutable
    {
        $zone = new DateTimeZone($timezone);
        $local = DateTimeImmutable::createFromInterface($now)->setTimezone($zone);

        if ($preset !== null) {
            $at = match ($preset) {
                'tomorrow' => $local->modify('+1 day')->setTime(9, 0),
                'next_week' => $local->modify('+7 days')->setTime(9, 0),
                default => throw new InvalidArgumentException('Unknown snooze preset.'),
            };
        } elseif ($until !== null && $until !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/', $until) !== 1) {
                throw new InvalidArgumentException('Use an ISO 8601 date and time, e.g. 2026-12-20T09:00 or 2026-12-20T09:00:00+02:00.');
            }
            try {
                $at = new DateTimeImmutable($until, $zone); // an explicit offset wins over the zone
            } catch (Exception) {
                throw new InvalidArgumentException('That date and time does not exist.');
            }
        } else {
            throw new InvalidArgumentException('Give a time (until) or a preset.');
        }

        $seconds = $at->getTimestamp() - $now->getTimestamp();
        if ($seconds < 60 || $seconds > self::MAX_DAYS * 86400) {
            throw new InvalidArgumentException('Snooze between one minute and 90 days from now.');
        }

        return $at;
    }
}
