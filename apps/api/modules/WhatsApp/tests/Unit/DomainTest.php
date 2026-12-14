<?php

declare(strict_types=1);

use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\MediaMessage;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Domain\PhoneNumber;

it('normalises phone numbers to WhatsApp ids', function (string $raw, string $digits): void {
    expect(PhoneNumber::fromString($raw)->digits)->toBe($digits);
})->with([
    'local Egyptian' => ['01012345678', '201012345678'],
    'with plus' => ['+20 101 234 5678', '201012345678'],
    'with 00' => ['00201012345678', '201012345678'],
    'already international' => ['201012345678', '201012345678'],
    'Saudi with plus' => ['+966 50 123 4567', '966501234567'],
]);

it('rejects things that are not phone numbers', function (string $raw): void {
    PhoneNumber::fromString($raw);
})->with(['', 'abc', '123', '+0123456789', '٠١٢', "\xff\xfe"])->throws(InvalidArgumentException::class);

it('reads Arabic-Indic and Persian digits as Western ones (#91)', function (string $raw, string $digits, string $country = '20'): void {
    expect(PhoneNumber::fromString($raw, $country)->digits)->toBe($digits);
})->with([
    'Arabic-Indic local' => ['٠١٠١٢٣٤٥٦٧٨', '201012345678'],
    'Persian local' => ['۰۱۰۱۲۳۴۵۶۷۸', '201012345678'],
    'mixed scripts' => ['٠1٠١2٣4٥6٧8', '201012345678'],
    'Arabic-Indic with plus' => ['+٢٠ ١٠١ ٢٣٤ ٥٦٧٨', '201012345678'],
    'Arabic-Indic with 00' => ['٠٠٢٠١٠١٢٣٤٥٦٧٨', '201012345678'],
    'full-width plus' => ['＋٢٠١٠١٢٣٤٥٦٧٨', '201012345678'],
    'direction marks and dashes' => ["\u{200F}٠١٠-١٢٣٤-٥٦٧٨\u{200F}", '201012345678'],
    'bracketed 00' => ['(00) 20 10 1234 5678', '201012345678'],
    '0020 spaced' => ['0 020 101 234 5678', '201012345678'],
    'another default country' => ['0501234567', '966501234567', '966'],
]);

it('normalises what a person types into a phone search (#91)', function (string $raw, ?string $prefix): void {
    expect(PhoneNumber::searchPrefix($raw))->toBe($prefix);
})->with([
    'local start' => ['0101', '20101'],
    'Arabic-Indic local start' => ['٠١٠١٢', '201012'],
    'with plus' => ['+20 10', '2010'],
    'with 00' => ['0020 10', '2010'],
    'a whole number' => ['01012345678', '201012345678'],
    'a whole Arabic-Indic number' => ['٠١٠١٢٣٤٥٦٧٨', '201012345678'],
    'too short' => ['01', null],
    'no digits' => ['abc', null],
    'too long' => ['+1234567890123456', null],
]);

it('only moves message status forward', function (MessageStatus $from, MessageStatus $to, bool $allowed): void {
    expect($from->canMoveTo($to))->toBe($allowed);
})->with([
    [MessageStatus::Queued, MessageStatus::Sent, true],
    [MessageStatus::Sent, MessageStatus::Delivered, true],
    [MessageStatus::Sent, MessageStatus::Read, true],
    [MessageStatus::Read, MessageStatus::Delivered, false],
    [MessageStatus::Delivered, MessageStatus::Sent, false],
    [MessageStatus::Delivered, MessageStatus::Failed, true],
    [MessageStatus::Read, MessageStatus::Failed, false],
    [MessageStatus::Failed, MessageStatus::Delivered, false],
]);

it('limits reply buttons to three short titles', function (): void {
    new ButtonsMessage('?', ['a' => '1', 'b' => '2', 'c' => '3', 'd' => '4']);
})->throws(InvalidArgumentException::class);

it('needs exactly one media source', function (): void {
    new MediaMessage('image', link: 'https://x.test/a.jpg', mediaId: '123');
})->throws(InvalidArgumentException::class);
