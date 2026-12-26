<?php

declare(strict_types=1);

use App\Support\Scheduling\Overlap;
use Cron\CronExpression;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/*
 * A scheduler that is killed during a run leaves the command's mark standing. Laravel's own time for it is a day: campaigns,
 * confirmations and payments would stand still until tomorrow. So each command has its time in Overlap.
 */

/** @return array<string, Event> */
function scheduled(): array
{
    $events = [];
    foreach (app(Schedule::class)->events() as $event) {
        $events[trim(str_replace([Application::phpBinary(), Application::artisanBinary()], '', (string) $event->command))] = $event;
    }

    return $events;
}

it('gives each scheduled command a time after which a killed run no longer keeps the next away', function (): void {
    $without = [];
    foreach (scheduled() as $command => $event) {
        if (! $event->withoutOverlapping || ! $event->onOneServer || $event->expiresAt !== Overlap::minutes($command)) {
            $without[] = $command;
        }
        // for how many runs it stands still at most: five of an every-minute command, one or two of an hourly one, none of a daily one
        $cron = new CronExpression($event->expression);
        $next = $cron->getNextRunDate('2026-12-25 00:00:00')->getTimestamp();
        $between = ($cron->getNextRunDate(date('Y-m-d H:i:s', $next))->getTimestamp() - $next) / 60;
        expect($event->expiresAt)->toBeLessThanOrEqual(max(60, 2 * $between), $command)->toBeLessThan(1440, $command);
    }
    expect($without)->toBe([]);
});

it('knows no command that isn\'t scheduled, and none twice', function (): void {
    $known = Overlap::commands();
    expect(array_values(array_diff($known, array_keys(scheduled()))))->toBe([])
        ->and($known)->toBe(array_values(array_unique($known)))
        ->and(fn () => Overlap::minutes('new:tick'))->toThrow(LogicException::class);
});
