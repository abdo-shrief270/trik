<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use App\Support\Http\Problem;
use Carbon\CarbonImmutable;

/**
 * A report's days, in the workspace's time zone: `from` and `to` (both included, YYYY-MM-DD), the last 30 days by
 * default, at most $maxDays. `fromUtc`/`toUtc` are the half-open instants [start of from, start of the day after to).
 */
final readonly class ReportRange
{
    private function __construct(
        public string $fromDay,
        public string $toDay,
        public CarbonImmutable $fromUtc,
        public CarbonImmutable $toUtc,
        public string $timezone,
    ) {}

    /** @throws Problem 422 */
    public static function of(?string $from, ?string $to, string $timezone, int $maxDays = 366): self
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $end = $to === null ? $today : self::day($to, $timezone, 'to');
        $start = $from === null ? $end->subDays(29)->startOfDay() : self::day($from, $timezone, 'from');
        if ($start->greaterThan($end) || $start->diffInDays($end) >= $maxDays) {
            throw Problem::invalid(['from' => ["Pick a start on or before the end, at most {$maxDays} days apart."]]);
        }

        return new self($start->toDateString(), $end->toDateString(), $start->utc(), $end->addDay()->startOfDay()->utc(), $timezone); // a day can start at 01:00 (Cairo, the last Friday of April)
    }

    /** @return array{from: string, to: string, timezone: string} */
    public function toArray(): array
    {
        return ['from' => $this->fromDay, 'to' => $this->toDay, 'timezone' => $this->timezone];
    }

    private static function day(string $value, string $timezone, string $field): CarbonImmutable
    {
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::createFromFormat('Y-m-d', $value, $timezone) : null;
        if ($day === null || $day->format('Y-m-d') !== $value || $day->year < 2020 || $day->year > 2100) {
            throw Problem::invalid([$field => ['Use a date as YYYY-MM-DD.']]);
        }

        return $day->startOfDay();
    }
}
