<?php

declare(strict_types=1);

use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentRules;
use Modules\Contacts\Domain\ConsentStatus;
use Modules\Contacts\Domain\StopWords;

it('matches every stop word however it is typed', function (string $text): void {
    expect(StopWords::matches($text))->toBeTrue();
})->with([
    'stop', 'STOP', ' Stop! ', 'stop.', "stop\n", 'unsubscribe', 'UnSubscribe',
    'إلغاء الاشتراك', 'الغاء الاشتراك', 'إلغاء الإشتراك', 'الغاء  الاشتراك', 'إِلْغَاء الاشْتِرَاك', 'إلغـــاء الاشتراك',
    'ايقاف', 'إيقاف', 'أيقاف', 'ايقاف!!', 'توقف', 'توقّف', 'تَوَقَّفْ', '«توقف»', "\u{200F}توقف\u{200F}", 'ﺗﻮﻗﻒ',
]);

it('does not match longer messages, other words or nothing', function (?string $text): void {
    expect(StopWords::matches($text))->toBeFalse();
})->with([
    null, '', ' ', 'stop it', 'please stop', 'stopp', 'non-stop', 'unsubscribed', 'توقفت', 'ايقاف الطلب', 'الغاء', 'الاشتراك',
    'إلغاء الاشتراك من فضلك', str_repeat('stop ', 100),
]);

it('normalises Arabic letters, marks and spacing', function (): void {
    expect(StopWords::normalise(' إِلْغَـاءُ   الإشتراكِ ؟'))->toBe('الغاء الاشتراك')
        ->and(StopWords::normalise('مدرسة'))->toBe('مدرسه')
        ->and(StopWords::normalise('على'))->toBe('علي')
        ->and(StopWords::normalise('آخر ٱسم'))->toBe('اخر اسم');
});

it('lets marketing go to opted-in contacts only and utility to everyone but opt-outs', function (ConsentStatus $marketing, ConsentStatus $utility, bool $toMarketing, bool $toUtility): void {
    expect(ConsentRules::mayReceive(ConsentPurpose::Marketing, $marketing, $utility))->toBe($toMarketing)
        ->and(ConsentRules::mayReceive(ConsentPurpose::Utility, $marketing, $utility))->toBe($toUtility);
})->with([
    'nothing recorded' => [ConsentStatus::None, ConsentStatus::None, false, true],
    'opted in' => [ConsentStatus::Granted, ConsentStatus::None, true, true],
    'said stop' => [ConsentStatus::Revoked, ConsentStatus::None, false, false],
    'said stop, utility kept' => [ConsentStatus::Revoked, ConsentStatus::Granted, false, true],
    'utility revoked' => [ConsentStatus::Granted, ConsentStatus::Revoked, true, false],
]);
