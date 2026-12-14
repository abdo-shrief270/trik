<?php

declare(strict_types=1);

use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Domain\QuietHours;

function cairo(string $at): DateTimeImmutable
{
    return new DateTimeImmutable($at, new DateTimeZone('Africa/Cairo'));
}

it('knows the quiet hours across midnight', function (): void {
    $q = QuietHours::parse('22:00-09:00', 'Africa/Cairo');

    expect($q->isQuiet(cairo('2026-12-15 21:59')))->toBeFalse()
        ->and($q->isQuiet(cairo('2026-12-15 22:00')))->toBeTrue()
        ->and($q->isQuiet(cairo('2026-12-16 03:00')))->toBeTrue()
        ->and($q->isQuiet(cairo('2026-12-16 08:59')))->toBeTrue()
        ->and($q->isQuiet(cairo('2026-12-16 09:00')))->toBeFalse()
        // in another zone, the same instant
        ->and($q->isQuiet(new DateTimeImmutable('2026-12-15 20:30', new DateTimeZone('UTC'))))->toBeTrue()
        ->and($q->openMinutes())->toBe(13 * 60);
});

it('moves a start out of quiet hours, and one that would run into them', function (): void {
    $q = QuietHours::parse('22:00-09:00', 'Africa/Cairo');
    $fmt = fn (DateTimeImmutable $d): string => $d->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i');

    expect($fmt($q->nextAllowed(cairo('2026-12-15 12:00'))))->toBe('2026-12-15 12:00')
        ->and($fmt($q->nextAllowed(cairo('2026-12-15 23:30'))))->toBe('2026-12-16 09:00')
        ->and($fmt($q->nextAllowed(cairo('2026-12-16 02:00'))))->toBe('2026-12-16 09:00')
        ->and($fmt($q->nextAllowed(cairo('2026-12-15 21:50'), 300)))->toBe('2026-12-15 21:50')
        ->and($fmt($q->nextAllowed(cairo('2026-12-15 21:50'), 900)))->toBe('2026-12-16 09:00')
        // longer than the whole open part of the day: as soon as allowed
        ->and($fmt($q->nextAllowed(cairo('2026-12-15 23:00'), 14 * 3600)))->toBe('2026-12-16 09:00');
});

it('works within one day, and can be turned off', function (): void {
    $day = QuietHours::parse('13:00-14:00', 'UTC');
    expect($day->isQuiet(new DateTimeImmutable('2026-12-15 13:30', new DateTimeZone('UTC'))))->toBeTrue()
        ->and($day->nextAllowed(new DateTimeImmutable('2026-12-15 13:30', new DateTimeZone('UTC')))->format('H:i'))->toBe('14:00');

    $off = QuietHours::parse('off', 'Africa/Cairo');
    expect($off->enabled())->toBeFalse()->and($off->isQuiet(cairo('2026-12-15 23:00')))->toBeFalse()
        ->and($off->nextAllowed(cairo('2026-12-15 23:00'), 99999)->format('H:i'))->toBe('23:00');

    expect(fn () => QuietHours::parse('late', 'UTC'))->toThrow(InvalidArgumentException::class);
});

it('allows only the documented state moves', function (): void {
    $allowed = [];
    foreach (CampaignStatus::cases() as $from) {
        foreach (CampaignStatus::cases() as $to) {
            if ($from->canMoveTo($to)) {
                $allowed[] = "{$from->value}>{$to->value}";
            }
        }
    }

    expect($allowed)->toBe([
        'draft>scheduled', 'draft>cancelled',
        'scheduled>scheduled', 'scheduled>sending', 'scheduled>cancelled', 'scheduled>failed',
        'sending>completed', 'sending>cancelled',
    ]);
});
