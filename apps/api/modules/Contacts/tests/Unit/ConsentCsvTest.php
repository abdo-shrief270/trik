<?php

declare(strict_types=1);

use Modules\Contacts\Application\ConsentCsv;

it('reads one number per line', function (): void {
    expect(ConsentCsv::read("01012345678\r\n01112345678\r\n\r\n", '20'))->toBe([
        'phones' => ['201012345678', '201112345678'], 'rows' => 2, 'duplicates' => 0, 'rejected' => 0, 'errors' => [],
    ]);
});

it('finds the phone column a header names, with any separator, a BOM and quotes', function (): void {
    $read = ConsentCsv::read("\xEF\xBB\xBF\"الاسم\"\t\"رقم الموبايل\"\n\"منى\"\t\"0101 234 5678\"\n\"علي\"\t\"+966 50 123 4567\"\n", '20');

    expect($read['phones'])->toBe(['201012345678', '966501234567'])->and($read['rows'])->toBe(2);
});

it('counts duplicates once and reports refused rows by line, at most 100', function (): void {
    $lines = ['phone', '01012345678', '+201012345678', '٠١٠١٢٣٤٥٦٧٨', ...array_fill(0, 120, 'abc')];
    $read = ConsentCsv::read(implode("\n", $lines), '20');

    expect($read['phones'])->toBe(['201012345678'])
        ->and($read['duplicates'])->toBe(2)
        ->and($read['rejected'])->toBe(120)
        ->and($read['errors'])->toHaveCount(100)
        ->and($read['errors'][0])->toBe(['line' => 5, 'value' => 'abc', 'reason' => 'invalid-phone']);
});

it('treats a first row of digits as data, not a header', function (): void {
    expect(ConsentCsv::read("201012345678,Mona\n", '20')['phones'])->toBe(['201012345678']);
});

it('refuses more than 50,000 rows', function (): void {
    ConsentCsv::read(str_repeat("1\n", ConsentCsv::MAX_ROWS + 1), '20');
})->throws(InvalidArgumentException::class);

it('survives bytes that are not UTF-8', function (): void {
    $read = ConsentCsv::read("\xff\xfe01012345678\n\xC0\xC1\n", '20');

    expect($read['phones'])->toBe(['201012345678'])->and($read['rejected'])->toBe(1);
});

it('keeps a quoted address with line breaks in its row (#547)', function (): void {
    $read = ConsentCsv::read("name,address,phone\r\nMona,\"12 Tahrir St\r\nCairo\",01012345678\r\nAli,\"a\nb\",bad\r\n", '20');

    expect($read['phones'])->toBe(['201012345678'])->and($read['rows'])->toBe(2)
        ->and($read['errors'])->toBe([['line' => 4, 'value' => 'bad', 'reason' => 'invalid-phone']]);
});
