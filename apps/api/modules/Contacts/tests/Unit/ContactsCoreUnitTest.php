<?php

declare(strict_types=1);

use App\Support\Csv\SpreadsheetCell;
use Modules\Contacts\Application\ContactImportCsv;
use Modules\Contacts\Domain\AttributeType;
use Modules\Contacts\Domain\ContactLanguage;
use Modules\Contacts\Domain\ValueTier;
use Modules\Risk\Domain\CustomerRiskRule;

it('reads attribute values by type', function (AttributeType $type, mixed $in, mixed $out): void {
    expect($type->normalize($in, ['Small', 'Large']))->toBe($out);
})->with([
    'text' => [AttributeType::Text, '  hi ', 'hi'],
    'long text' => [AttributeType::Text, str_repeat('a', 501), null],
    'number' => [AttributeType::Number, '1,250', 1250],
    'decimal' => [AttributeType::Number, '٣٫٥', 3.5],
    'not a number' => [AttributeType::Number, '1e9', null],
    'date' => [AttributeType::Date, '2024-02-29', '2024-02-29'],
    'no such day' => [AttributeType::Date, '2023-02-29', null],
    'select, any case' => [AttributeType::Select, 'small', 'Small'],
    'not an option' => [AttributeType::Select, 'Medium', null],
    'array' => [AttributeType::Text, ['x'], null],
]);

it('ranks value tiers', function (): void {
    expect(ValueTier::of(0, 0, 2, 5, 500_000))->toBe(ValueTier::New)
        ->and(ValueTier::of(2, 1, 2, 5, 500_000))->toBe(ValueTier::Regular)
        ->and(ValueTier::of(5, 1, 2, 5, 500_000))->toBe(ValueTier::Vip)
        ->and(ValueTier::of(1, 500_000, 2, 5, 500_000))->toBe(ValueTier::Vip);
});

it('flags refusal history', function (): void {
    expect(CustomerRiskRule::refusals(0, 3, 2, 0.5, 2))->toBeNull()
        ->and(CustomerRiskRule::refusals(1, 5, 2, 0.5, 2))->toBeNull()
        ->and(CustomerRiskRule::refusals(1, 2, 2, 0.5, 2))->toBe(['refused' => 1, 'finished' => 2, 'rate' => 0.5])
        ->and(CustomerRiskRule::refusals(1, 1, 2, 0.5, 2))->toBeNull()
        ->and(CustomerRiskRule::refusals(2, 10, 2, 0.5, 2))->toBe(['refused' => 2, 'finished' => 10, 'rate' => 0.2]);
});

it('reads languages as sellers type them', function (): void {
    expect(ContactLanguage::parse('عربي'))->toBe('ar')->and(ContactLanguage::parse(' English '))->toBe('en')->and(ContactLanguage::parse('fr'))->toBeNull();
});

it('keeps formulas out of spreadsheets', function (string $in, string $out): void {
    expect(SpreadsheetCell::safe($in))->toBe($out);
})->with([
    ['=1+1', "'=1+1"], ['  +cmd', "'  +cmd"], ['-2', "'-2"], ['@SUM(A1)', "'@SUM(A1)"], ["\t=x", "'\t=x"], ["\u{00A0}=x", "'\u{00A0}=x"],
    ['Mona', 'Mona'], ['201012345678', '201012345678'], ['a=b', 'a=b'],
]);

it('reads a CSV without a header as phone then name, semicolons too', function (): void {
    $r = ContactImportCsv::read("01012345678;Mona\n01099999999;Ali\n", '20', [], 100);
    expect(array_column($r['contacts'], 'name', 'phone'))->toBe(['201012345678' => 'Mona', '201099999999' => 'Ali'])->and($r['columns']['phone'])->toBeNull();
});

it('reads Arabic files Excel saved as Windows-1256 or UTF-16', function (): void {
    $csv = "الاسم,موبايل\nمنى,01012345678\n";
    $cp1256 = (string) UConverter::transcode($csv, 'windows-1256', 'UTF-8');
    expect(mb_check_encoding($cp1256, 'UTF-8'))->toBeFalse();
    foreach ([$cp1256, "\xFF\xFE".mb_convert_encoding(str_replace(',', "\t", $csv), 'UTF-16LE', 'UTF-8'), "\xEF\xBB\xBF".$csv] as $file) {
        $r = ContactImportCsv::read($file, '20', [], 100);
        expect(array_column($r['contacts'], 'name', 'phone'))->toBe(['201012345678' => 'منى'])->and($r['columns']['name'])->toBe('الاسم');
    }
});

it('stops past the row limit', function (): void {
    ContactImportCsv::read("phone\n01011111111\n01011111112\n", '20', [], 1);
})->throws(InvalidArgumentException::class);
