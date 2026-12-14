<?php

declare(strict_types=1);

use Modules\Inbox\Domain\QuickReplyText;
use Modules\Inbox\Domain\SnoozeTime;

it('fills quick reply variables and reports the empty ones', function (): void {
    $out = QuickReplyText::render('Hi {{customer_name}}, order {{ order_number }} {{tracking_link}} {{other}}', ['customer_name' => 'Mona', 'order_number' => '#7', 'tracking_link' => null]);

    expect($out)->toBe(['text' => 'Hi Mona, order #7 {{other}}', 'missing' => ['tracking_link']])
        ->and(QuickReplyText::variablesIn('{{order_total}} {{x}} {{ order_total }}'))->toBe(['order_total']);
});

it('resolves snooze times in the workspace time zone', function (): void {
    $now = new DateTimeImmutable('2026-12-14T22:30:00+00:00');

    expect(SnoozeTime::resolve(null, 'tomorrow', 'Africa/Cairo', $now)->format(DATE_ATOM))->toBe('2026-12-16T09:00:00+02:00') // 00:30 on the 15th in Cairo: tomorrow is the 16th
        ->and(SnoozeTime::resolve(null, 'next_week', 'Africa/Cairo', $now)->format(DATE_ATOM))->toBe('2026-12-22T09:00:00+02:00')
        ->and(SnoozeTime::resolve('2026-12-15T08:00', null, 'Africa/Cairo', $now)->getTimestamp())->toBe((new DateTimeImmutable('2026-12-15T06:00:00Z'))->getTimestamp())
        ->and(SnoozeTime::resolve('2026-12-15T08:00:00Z', null, 'Africa/Cairo', $now)->getTimestamp())->toBe((new DateTimeImmutable('2026-12-15T08:00:00Z'))->getTimestamp());

    expect(fn () => SnoozeTime::resolve('2026-12-14T22:30:30Z', null, 'UTC', $now))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SnoozeTime::resolve(null, null, 'UTC', $now))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SnoozeTime::resolve('next tuesday', null, 'UTC', $now))->toThrow(InvalidArgumentException::class);
});
