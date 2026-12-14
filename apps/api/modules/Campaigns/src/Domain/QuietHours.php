<?php

declare(strict_types=1);

namespace Modules\Campaigns\Domain;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Hours when no marketing message goes out (#126), in the workspace's time zone: by default 22:00 to 09:00. A start
 * time inside them, or a send that would run into them, moves to the moment they end. The same start and end turn
 * them off.
 */
final readonly class QuietHours
{
    private const DAY = 1440;

    public function __construct(
        public int $startMinute,
        public int $endMinute,
        public DateTimeZone $zone,
    ) {
        if ($startMinute < 0 || $startMinute >= self::DAY || $endMinute < 0 || $endMinute >= self::DAY) {
            throw new InvalidArgumentException('Quiet hours are minutes of the day.');
        }
    }

    /** From "HH:MM-HH:MM" (e.g. "22:00-09:00"); "off" or an empty value turns them off. */
    public static function parse(string $range, string $timezone): self
    {
        $zone = new DateTimeZone($timezone);
        $range = trim($range);

        if ($range === '' || strtolower($range) === 'off') {
            return new self(0, 0, $zone);
        }
        if (preg_match('/^(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})$/', $range, $m) !== 1) {
            throw new InvalidArgumentException("Quiet hours look like 22:00-09:00, got {$range}.");
        }

        return new self((int) $m[1] * 60 + (int) $m[2], (int) $m[3] * 60 + (int) $m[4], $zone);
    }

    public function enabled(): bool
    {
        return $this->startMinute !== $this->endMinute;
    }

    public function isQuiet(DateTimeImmutable $at): bool
    {
        if (! $this->enabled()) {
            return false;
        }
        $local = $at->setTimezone($this->zone);
        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');

        return $this->startMinute < $this->endMinute
            ? $minute >= $this->startMinute && $minute < $this->endMinute
            : $minute >= $this->startMinute || $minute < $this->endMinute;
    }

    /** Minutes a day when sending is allowed. */
    public function openMinutes(): int
    {
        return $this->enabled() ? (($this->startMinute - $this->endMinute) % self::DAY + self::DAY) % self::DAY : self::DAY;
    }

    /**
     * The first moment at or after `$at` when a send taking `$seconds` both starts and ends outside quiet hours. A send
     * longer than the open part of the day starts at the first allowed moment. In the quiet hours' time zone.
     */
    public function nextAllowed(DateTimeImmutable $at, int $seconds = 0): DateTimeImmutable
    {
        $local = $at->setTimezone($this->zone);

        if (! $this->enabled()) {
            return $local;
        }

        $start = $this->isQuiet($local) ? $this->next($local, $this->endMinute) : $local;
        $quietFrom = $this->next($start->add(new DateInterval('PT1S')), $this->startMinute);

        if ($seconds <= 0 || $start->getTimestamp() + $seconds <= $quietFrom->getTimestamp() || $seconds > $this->openMinutes() * 60) {
            return $start;
        }

        return $this->next($quietFrom, $this->endMinute);
    }

    /** The first time at or after `$from` whose time of day is `$minute`. */
    private function next(DateTimeImmutable $from, int $minute): DateTimeImmutable
    {
        $candidate = $from->setTime(intdiv($minute, 60), $minute % 60);

        return $candidate < $from ? $candidate->modify('+1 day')->setTime(intdiv($minute, 60), $minute % 60) : $candidate;
    }
}
