<?php

declare(strict_types=1);

use App\Support\Privacy\PhoneInText;
use Illuminate\Support\Facades\DB;

/*
 * The erasure's phone matcher (follow-up 2026-12-22): a customer's number in free text however it was written, on token
 * boundaries, never inside run-together digits. The same pattern in PHP and in PostgreSQL (`payload::text ~ ?`).
 */

dataset('egyptian', [
    ['{"phone":"+201012345678"}', true],
    ['+20 101 234 5678', true],
    ['0020-1012345678', true],
    ['01012345678', true],
    ['(010) 1234-5678', true],
    ['phone: 010 1234 5678.', true],
    ['"1012345678"', true],
    ["010\t1234\t5678", true],
    ['{"note": "call 010\\t1234 5678"}', true], // a tab as jsonb text writes it
    ['99201012345678', false], // run-together digits: what the old digits-only match erased
    ['2010123456789', false],
    ['order 1201012345678', false],
    ['{"id":1012345678123}', false],
    ['01012345679', false],
    ['+201012345670', false],
    ['{"total": 100, "items": [12345678]}', false],
]);

it('finds the number in PHP', function (string $text, bool $found): void {
    expect(PhoneInText::matches($text, '201012345678'))->toBe($found);
})->with('egyptian');

it('finds the number in PostgreSQL with the same pattern', function (string $text, bool $found): void {
    expect((bool) DB::scalar('select ?::text ~ ?::text', [$text, PhoneInText::pattern('201012345678')]))->toBe($found);
})->with('egyptian');

it('works for other countries\' numbers and refuses numbers too short to look for', function (): void {
    expect(PhoneInText::matches('0512345678', '966512345678'))->toBeTrue()
        ->and(PhoneInText::matches('+966 51 234 5678', '966512345678'))->toBeTrue()
        ->and(PhoneInText::matches('9665123456789', '966512345678'))->toBeFalse()
        ->and(PhoneInText::pattern('12345678'))->toBeNull()
        ->and(PhoneInText::matches('12345678', '12345678'))->toBeFalse();
});
