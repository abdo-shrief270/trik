<?php

declare(strict_types=1);

namespace Modules\Team\Domain;

use InvalidArgumentException;

/**
 * Opening hours per weekday (#59): any number of ranges a day (up to 4), "HH:MM" to "HH:MM" in the workspace's time
 * zone, the end excluded ("24:00" closes at midnight). A shift that crosses midnight is two ranges (22:00–24:00 on one
 * day, 00:00–02:00 on the next). Used for the workspace's business hours and an agent's own shift.
 */
final readonly class WeeklyHours
{
    /** ISO weekday order (1 = Monday). */
    public const array DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public const int MAX_RANGES_PER_DAY = 4;

    /** @param array<int, list<array{0: int, 1: int}>> $ranges ISO weekday => [start, end) in minutes, sorted */
    private function __construct(private array $ranges) {}

    /**
     * @param  array<mixed>  $days  {"mon": [{"from": "09:00", "to": "17:00"}], …}; a missing day is closed
     *
     * @throws InvalidArgumentException with a message for the person who typed it
     */
    public static function fromArray(array $days): self
    {
        $ranges = [];
        foreach ($days as $day => $list) {
            $iso = array_search($day, self::DAYS, true);
            if ($iso === false) {
                throw new InvalidArgumentException("Unknown day \"{$day}\": use mon, tue, wed, thu, fri, sat or sun.");
            }
            if (! is_array($list) || ! array_is_list($list) || count($list) > self::MAX_RANGES_PER_DAY) {
                throw new InvalidArgumentException("{$day}: give a list of at most ".self::MAX_RANGES_PER_DAY.' ranges.');
            }
            $parsed = [];
            foreach ($list as $range) {
                if (! is_array($range) || ! is_string($range['from'] ?? null) || ! is_string($range['to'] ?? null)) {
                    throw new InvalidArgumentException("{$day}: each range needs \"from\" and \"to\".");
                }
                $from = self::minutes($range['from']);
                $to = self::minutes($range['to']);
                if ($from === null || $to === null || $from >= $to || $from >= 1440) {
                    throw new InvalidArgumentException("{$day}: {$range['from']}–{$range['to']} is not a valid range (HH:MM, from before to, up to 24:00).");
                }
                $parsed[] = [$from, $to];
            }
            usort($parsed, fn (array $a, array $b): int => $a[0] <=> $b[0]);
            for ($i = 1; $i < count($parsed); $i++) {
                if ($parsed[$i][0] < $parsed[$i - 1][1]) {
                    throw new InvalidArgumentException("{$day}: the ranges overlap.");
                }
            }
            if ($parsed !== []) {
                $ranges[$iso + 1] = $parsed;
            }
        }
        ksort($ranges);

        return new self($ranges);
    }

    /** @return array<string, list<array{from: string, to: string}>> every day, closed days as [] */
    public function toArray(): array
    {
        $out = [];
        foreach (self::DAYS as $i => $day) {
            $out[$day] = array_map(fn (array $r): array => ['from' => self::clock($r[0]), 'to' => self::clock($r[1])], $this->ranges[$i + 1] ?? []);
        }

        return $out;
    }

    public function isEmpty(): bool
    {
        return $this->ranges === [];
    }

    /** @return list<array{0: int, 1: int}> */
    public function rangesFor(int $isoDay): array
    {
        return $this->ranges[$isoDay] ?? [];
    }

    public function openAt(int $isoDay, int $minute): bool
    {
        foreach ($this->rangesFor($isoDay) as [$from, $to]) {
            if ($minute >= $from && $minute < $to) {
                return true;
            }
        }

        return false;
    }

    private static function minutes(string $clock): ?int
    {
        if (preg_match('/^([01]\d|2[0-4]):([0-5]\d)$/', $clock, $m) !== 1) {
            return null;
        }
        $minutes = (int) $m[1] * 60 + (int) $m[2];

        return $minutes > 1440 ? null : $minutes;
    }

    private static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
