<?php

declare(strict_types=1);

use Modules\Team\Domain\BusinessCalendar;
use Modules\Team\Domain\Closures;
use Modules\Team\Domain\CustomerLanguage;
use Modules\Team\Domain\WeeklyHours;

/** Cairo, Sunday to Thursday 09:00–17:00 with a lunch break, Saturday 10:00–14:00; Friday closed. */
function cairoHours(array $closures = []): BusinessCalendar
{
    $day = [['from' => '09:00', 'to' => '13:00'], ['from' => '14:00', 'to' => '17:00']];

    return new BusinessCalendar(
        WeeklyHours::fromArray(['sun' => $day, 'mon' => $day, 'tue' => $day, 'wed' => $day, 'thu' => $day, 'sat' => [['from' => '10:00', 'to' => '14:00']]]),
        Closures::fromArray($closures),
        new DateTimeZone('Africa/Cairo'),
    );
}

function calendarCairo(string $local): DateTimeImmutable
{
    return new DateTimeImmutable($local, new DateTimeZone('Africa/Cairo'));
}

it('reads, sorts and writes back opening hours, every day listed', function (): void {
    $hours = WeeklyHours::fromArray(['mon' => [['from' => '14:00', 'to' => '24:00'], ['from' => '08:30', 'to' => '12:00']]]);

    expect($hours->toArray()['mon'])->toBe([['from' => '08:30', 'to' => '12:00'], ['from' => '14:00', 'to' => '24:00']])
        ->and($hours->toArray()['fri'])->toBe([])
        ->and(array_keys($hours->toArray()))->toBe(WeeklyHours::DAYS)
        ->and($hours->openAt(1, 23 * 60 + 59))->toBeTrue()
        ->and($hours->openAt(1, 12 * 60))->toBeFalse(); // the end is excluded
});

it('refuses hours that make no sense', function (array $days): void {
    expect(fn () => WeeklyHours::fromArray($days))->toThrow(InvalidArgumentException::class);
})->with([
    'unknown day' => [['monday' => []]],
    'end before start' => [['mon' => [['from' => '17:00', 'to' => '09:00']]]],
    'overlap' => [['mon' => [['from' => '09:00', 'to' => '13:00'], ['from' => '12:00', 'to' => '15:00']]]],
    'bad clock' => [['mon' => [['from' => '9am', 'to' => '17:00']]]],
    'past midnight' => [['mon' => [['from' => '22:00', 'to' => '24:30']]]],
    'starts at 24:00' => [['mon' => [['from' => '24:00', 'to' => '24:00']]]],
    'too many ranges' => [['mon' => array_fill(0, 5, ['from' => '09:00', 'to' => '10:00'])]],
    'not a list' => [['mon' => ['from' => '09:00', 'to' => '10:00']]],
]);

it('refuses closures that make no sense', function (array $list): void {
    expect(fn () => Closures::fromArray($list))->toThrow(InvalidArgumentException::class);
})->with([
    'no date' => [[['name' => 'Eid']]],
    'not a date' => [[['from' => '2026-02-30']]],
    'backwards' => [[['from' => '2026-12-26', 'to' => '2026-12-25']]],
    'long name' => [[['from' => '2026-12-25', 'name' => str_repeat('x', 81)]]],
]);

it('knows when the workspace is open, in its own time zone, with breaks, weekends and closures', function (): void {
    $calendar = cairoHours([['from' => '2026-12-24', 'to' => '2026-12-25', 'name' => 'Holiday']]);

    expect($calendar->isOpen(calendarCairo('2026-12-14 09:00')))->toBeTrue() // Monday
        ->and($calendar->isOpen(calendarCairo('2026-12-14 08:59')))->toBeFalse()
        ->and($calendar->isOpen(calendarCairo('2026-12-14 13:30')))->toBeFalse() // lunch
        ->and($calendar->isOpen(calendarCairo('2026-12-14 16:59')))->toBeTrue()
        ->and($calendar->isOpen(calendarCairo('2026-12-18 12:00')))->toBeFalse() // Friday
        ->and($calendar->isOpen(calendarCairo('2026-12-19 11:00')))->toBeTrue() // Saturday
        ->and($calendar->isOpen(calendarCairo('2026-12-24 10:00')))->toBeFalse() // closed
        // 07:30 UTC is 09:30 in Cairo
        ->and($calendar->isOpen(new DateTimeImmutable('2026-12-14 07:30', new DateTimeZone('UTC'))))->toBeTrue()
        ->and(BusinessCalendar::alwaysOpen(new DateTimeZone('UTC'))->isOpen(calendarCairo('2026-12-18 03:00')))->toBeTrue();
});

it('counts response targets in opening time only', function (): void {
    $calendar = cairoHours([['from' => '2026-12-20', 'name' => 'Closed']]);
    $due = fn (string $from, int $minutes): string => $calendar->addOpenMinutes(calendarCairo($from), $minutes)?->setTimezone(new DateTimeZone('Africa/Cairo'))->format('D Y-m-d H:i') ?? 'never';

    expect($due('2026-12-14 10:00', 30))->toBe('Mon 2026-12-14 10:30')
        ->and($due('2026-12-14 12:45', 30))->toBe('Mon 2026-12-14 14:15') // over lunch
        ->and($due('2026-12-14 07:00', 30))->toBe('Mon 2026-12-14 09:30') // before opening
        ->and($due('2026-12-14 16:50', 30))->toBe('Tue 2026-12-15 09:20') // overnight
        ->and($due('2026-12-17 16:30', 60))->toBe('Sat 2026-12-19 10:30') // Thursday evening → over Friday
        ->and($due('2026-12-19 13:30', 60))->toBe('Mon 2026-12-21 09:30') // Sunday is closed
        ->and(BusinessCalendar::alwaysOpen(new DateTimeZone('UTC'))->addOpenMinutes(calendarCairo('2026-12-18 23:00'), 90)?->format(DATE_ATOM))
        ->toBe(calendarCairo('2026-12-19 00:30')->format(DATE_ATOM));

    $never = new BusinessCalendar(WeeklyHours::fromArray([]), Closures::fromArray([]), new DateTimeZone('UTC'));
    expect($never->addOpenMinutes(calendarCairo('2026-12-14 10:00'), 5))->toBeNull();
});

it('answers customers in the language they wrote in', function (): void {
    $texts = ['ar' => 'أهلاً', 'en' => 'Hello'];

    expect(CustomerLanguage::guess('عايز أسأل عن الأوردر'))->toBe('ar')
        ->and(CustomerLanguage::guess('Hi, where is my order?'))->toBe('en')
        ->and(CustomerLanguage::guess('Hi يا جماعة'))->toBe('ar')
        ->and(CustomerLanguage::guess('👍'))->toBe('ar')
        ->and(CustomerLanguage::guess(null, 'en'))->toBe('en')
        ->and(CustomerLanguage::pick($texts, 'en'))->toBe('Hello')
        ->and(CustomerLanguage::pick(['ar' => 'أهلاً', 'en' => null], 'en'))->toBe('أهلاً')
        ->and(CustomerLanguage::pick(['ar' => ' ', 'en' => null], 'ar'))->toBeNull();
});

it('follows daylight saving time: opening hours are local, targets count real minutes', function (): void {
    $zone = new DateTimeZone('America/New_York'); // 2026-03-08 02:00 → 03:00, 2026-11-01 02:00 → 01:00
    $calendar = new BusinessCalendar(WeeklyHours::fromArray([
        'sun' => [['from' => '00:00', 'to' => '24:00']],
        'mon' => [['from' => '09:00', 'to' => '17:00']],
    ]), Closures::fromArray([]), $zone);
    $local = fn (string $at): DateTimeImmutable => new DateTimeImmutable($at, $zone);
    $due = fn (string $from, int $minutes): string => $calendar->addOpenMinutes($local($from), $minutes)?->setTimezone($zone)->format('D Y-m-d H:i T') ?? 'never';

    // Monday after the spring change: 09:00 EDT is 13:00 UTC (12:59 UTC is still closed)
    expect($calendar->isOpen(new DateTimeImmutable('2026-03-09 13:00', new DateTimeZone('UTC'))))->toBeTrue()
        ->and($calendar->isOpen(new DateTimeImmutable('2026-03-09 12:59', new DateTimeZone('UTC'))))->toBeFalse()
        // …and after the autumn change 09:00 EST is 14:00 UTC
        ->and($calendar->isOpen(new DateTimeImmutable('2026-11-02 13:30', new DateTimeZone('UTC'))))->toBeFalse()
        ->and($calendar->isOpen(new DateTimeImmutable('2026-11-02 14:00', new DateTimeZone('UTC'))))->toBeTrue()
        // two real hours from Sunday's midnight on the spring day end at 03:00 EDT, not 02:00
        ->and($due('2026-03-07 23:00', 120))->toBe('Sun 2026-03-08 03:00 EDT')
        // that Sunday is 23 hours long, the autumn one 25
        ->and($due('2026-03-08 00:00', 23 * 60))->toBe('Mon 2026-03-09 00:00 EDT')
        ->and($due('2026-03-08 00:00', 23 * 60 + 1))->toBe('Mon 2026-03-09 09:01 EDT')
        ->and($due('2026-11-01 00:00', 25 * 60))->toBe('Mon 2026-11-02 00:00 EST')
        ->and($due('2026-11-01 00:00', 25 * 60 + 1))->toBe('Mon 2026-11-02 09:01 EST');
});
