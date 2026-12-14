<?php

declare(strict_types=1);

namespace Modules\Team\Domain;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * When a workspace (or an agent on a shift) is open (#59), and business-hours arithmetic for response targets (#231).
 * Without hours it is always open (closures then don't apply either: they close days of a schedule).
 */
final readonly class BusinessCalendar
{
    /** How far ahead to look for opening time before giving up (an empty schedule). */
    private const int HORIZON_DAYS = 400;

    public function __construct(private ?WeeklyHours $hours, private Closures $closures, private DateTimeZone $zone) {}

    public static function alwaysOpen(DateTimeZone $zone): self
    {
        return new self(null, Closures::fromArray([]), $zone);
    }

    public function hasHours(): bool
    {
        return $this->hours !== null;
    }

    public function isOpen(DateTimeInterface $at): bool
    {
        if ($this->hours === null) {
            return true;
        }
        $local = DateTimeImmutable::createFromInterface($at)->setTimezone($this->zone);
        if ($this->closures->covers($local->format('Y-m-d'))) {
            return false;
        }

        return $this->hours->openAt((int) $local->format('N'), (int) $local->format('G') * 60 + (int) $local->format('i'));
    }

    /**
     * `$minutes` of opening time after `$start`: the moment a response target falls due. Null when the schedule has no
     * opening time at all within the horizon.
     */
    public function addOpenMinutes(DateTimeInterface $start, int $minutes): ?DateTimeImmutable
    {
        $start = DateTimeImmutable::createFromInterface($start);
        if ($this->hours === null) {
            return $start->add(new DateInterval('PT'.max(0, $minutes).'M'));
        }

        $remaining = max(0, $minutes) * 60;
        $cursor = $start->setTimezone($this->zone);
        $day = $cursor->setTime(0, 0);

        for ($i = 0; $i < self::HORIZON_DAYS; $i++) {
            if (! $this->closures->covers($day->format('Y-m-d'))) {
                foreach ($this->hours->rangesFor((int) $day->format('N')) as [$from, $to]) {
                    $open = $this->at($day, $from);
                    $close = $this->at($day, $to);
                    $segmentStart = $cursor > $open ? $cursor : $open;
                    if ($segmentStart >= $close) {
                        continue;
                    }
                    $available = $close->getTimestamp() - $segmentStart->getTimestamp();
                    if ($remaining <= $available) {
                        return $segmentStart->setTimestamp($segmentStart->getTimestamp() + $remaining);
                    }
                    $remaining -= $available;
                }
            }
            $day = $day->modify('+1 day')->setTime(0, 0);
        }

        return null;
    }

    /** A local time on a local day ("24:00" is the next midnight). */
    private function at(DateTimeImmutable $day, int $minutes): DateTimeImmutable
    {
        return $minutes >= 1440 ? $day->modify('+1 day')->setTime(0, 0) : $day->setTime(intdiv($minutes, 60), $minutes % 60);
    }
}
