<?php

declare(strict_types=1);

namespace App\Support\Scheduling;

use LogicException;

/**
 * How long a scheduled command keeps the next run of itself away (`withoutOverlapping`), in minutes: longer than it takes on
 * its worst day, and not much more. When the scheduler is killed in the middle of a run (SIGKILL, out of memory, the server's
 * restart, or a deploy that couldn't wait: docs/runbooks/deploy.md), nobody takes the mark away, and the command stands still
 * until its time is over. Laravel's default is a day.
 *
 * A run that takes longer than this gets a second one beside it. Every command here can stand that: it reads what is due
 * and queues unique jobs, or locks each row it works on.
 */
final class Overlap
{
    private const array MINUTES = [
        5 => [ // every minute; seconds long
            'automations:tick', 'campaigns:tick', 'commerce:sheets-sync', 'commerce:sweep', 'confirmation:tick', 'contacts:tick', 'developer:sweep', 'inbox:wake-snoozed',
            'payments:tick', 'platform:features-tick', 'platform:watch', 'queue:resume-stored', 'team:tick', 'whatsapp:sweep',
        ],
        10 => ['trik:outbox:relay'], // every minute, and up to a minute long
        15 => ['couriers:tick', 'selling:stock-alerts'], // every five minutes
        30 => ['analytics:tick'], // every quarter of an hour
        60 => ['platform:run-deletions'], // every five minutes, but a big workspace takes its time
        120 => ['billing:cycle', 'contacts:expire-exports', 'orders:expire-exports', 'whatsapp:health'], // hourly
        300 => ['profit:tick'], // every six hours
        720 => [ // daily
            'automations:tick --prune', 'channels:prune-meta-events', 'compliance:prune', 'compliance:retention', 'contacts:scan-duplicates', 'developer:sweep --prune',
            'inbox:recount-badges', 'media:prune', 'notifications:prune', 'platform:maintain', 'queue:prune-failed --hours=336', 'sanctum:prune-expired --hours=24',
            'team:tick --prune', 'trik:outbox:prune', 'whatsapp:maintain',
        ],
    ];

    /** @param string $command as it is scheduled, options included */
    public static function minutes(string $command): int
    {
        foreach (self::MINUTES as $minutes => $commands) {
            if (in_array($command, $commands, true)) {
                return $minutes;
            }
        }

        throw new LogicException("How long may one run of {$command} keep the next away? Say it in ".self::class.'.');
    }

    /** @return list<string> */
    public static function commands(): array
    {
        return array_merge(...array_values(self::MINUTES));
    }
}
