<?php

declare(strict_types=1);

use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Application\Districts;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\AddressConfidence;
use Modules\Addresses\Domain\ArabicText;
use Modules\Addresses\Domain\Governorate;

function normaliser(): AddressNormaliser
{
    return new AddressNormaliser(new Districts);
}

it('cleans Arabic text: digits, diacritics, tatweel, letter forms', function (): void {
    expect(ArabicText::display('شـــارع  التَّحْرِير ١٢٣، ۴'))->toBe('شارع التحرير 123, 4')
        ->and(ArabicText::key('الإسكندرية'))->toBe('اسكندريه')
        ->and(ArabicText::key('المعادى'))->toBe('معادي')
        ->and(ArabicText::key('El-Maadi'))->toBe('maadi')
        ->and(ArabicText::phraseKey('el Sheikh Zayed'))->toBe('sheikhzayed')
        ->and(ArabicText::tokens('ش9 ع5 - الدور3'))->toBe(['ش', '9', 'ع', '5', ',', 'الدور', '3']);
});

it('reads the parts of an address', function (string $text, array $expected, ?string $district): void {
    $read = normaliser()->parse($text);

    expect(array_intersect_key($read->address->toArray(), $expected))->toBe($expected)
        ->and($read->district?->code)->toBe($district);
})->with([
    'street, building, district' => ['12 شارع التحرير، الدقي', ['governorate' => 'GZ', 'area' => 'الدقي', 'street' => 'شارع التحرير', 'building' => '12'], 'GZ.dokki'],
    'abbreviations, Arabic-Indic digits' => ['ش ٩ المقطم ع ٥ الدور الثالث شقة ١٢', ['governorate' => 'C', 'street' => 'شارع 9', 'building' => '5', 'floor' => '3', 'apartment' => '12'], 'C.mokattam'],
    'م = مدينة, ش after a floor = flat, a landmark' => ['م نصر - ش مصطفى النحاس ع 15 الدور 4 ش 8 بجوار مسجد الرحمن', ['street' => 'شارع مصطفى النحاس', 'building' => '15', 'floor' => '4', 'apartment' => '8', 'landmark' => 'بجوار مسجد الرحمن'], 'C.nasr-city'],
    'English' => ['15 Mostafa El Nahas St, Nasr City, Cairo', ['governorate' => 'C', 'street' => 'Mostafa El Nahas St', 'building' => '15'], 'C.nasr-city'],
    'Franco' => ['share3 el tahrir 3omara 5 dor 3 el dokki giza', ['governorate' => 'GZ', 'street' => 'el tahrir St', 'building' => '5', 'floor' => '3'], 'GZ.dokki'],
    'an alias (a compound)' => ['التجمع الخامس النرجس فيلا 23', ['governorate' => 'C', 'area' => 'القاهرة الجديدة', 'building' => '23'], 'C.new-cairo'],
    'a tower by name' => ['الاسكندريه سيدي بشر شارع خالد بن الوليد برج النور الدور الخامس', ['governorate' => 'ALX', 'building' => 'برج النور', 'floor' => '5'], 'ALX.sidi-bishr'],
    'a city that starts like a marker' => ['برج العرب الجديدة الحي الاول', ['governorate' => 'ALX'], 'ALX.borg-el-arab'],
    'a governorate as a street name' => ['السيدة زينب ش بورسعيد بجوار المسجد', ['governorate' => 'C', 'street' => 'شارع بورسعيد'], 'C.sayeda-zeinab'],
    'misspelt' => ['zamalik, 26 july street', ['governorate' => 'C'], 'C.zamalek'],
    'a phone number in the address is not a building' => ['01012345678 المنصورة ش الجمهورية', ['governorate' => 'DK', 'building' => null], 'DK.mansoura'],
]);

it('scores how sure it is, with the reasons', function (): void {
    $good = normaliser()->parse('12 شارع التحرير، الدقي', hasPhone: true);
    $vague = normaliser()->parse('جنب الجامع', hasPhone: true);
    $conflict = normaliser()->parse('مدينة نصر، الجيزة');

    expect($good->confidence->score)->toBe(80)
        ->and(array_column($good->confidence->reasons, 'code'))->toBe(['governorate_from_district', 'district_matched', 'street_present', 'building_number', 'phone_present'])
        ->and($good->isGood())->toBeTrue()
        ->and($vague->confidence->score)->toBe(15)->and($vague->isGood())->toBeFalse()
        ->and($conflict->address->governorate)->toBe(Governorate::Giza)
        ->and(array_column($conflict->confidence->reasons, 'code'))->toContain('governorate_conflict')
        ->and($conflict->confidence->isLow())->toBeTrue()
        ->and(AddressConfidence::of(array_keys(AddressConfidence::POINTS))->score)->toBe(100);
});

it('lets the structured fields a store or agent gave win over what it reads', function (): void {
    $read = normaliser()->normalise(new Address(raw: 'Nasr City, 5 Abbas El Akkad', governorate: Governorate::Cairo, street: 'عباس العقاد'), true);

    expect($read->governorateSource)->toBe('structured')
        ->and($read->address->street)->toBe('عباس العقاد')
        ->and($read->district?->code)->toBe('C.nasr-city')
        ->and($read->address->raw)->toBe('Nasr City, 5 Abbas El Akkad');
});

it('finds the governorate in at least 95% of a set of real-world Egyptian addresses', function (): void {
    $total = $right = 0;
    $missed = [];
    foreach (file(dirname(__DIR__).'/Fixtures/eg-addresses.txt', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        [$code, $text] = explode('|', $line, 2);
        $total++;
        $got = normaliser()->parse($text)->address->governorate?->value;
        $got === $code ? $right++ : $missed[] = "{$code} ≠ {$got}: {$text}";
    }

    expect($total)->toBeGreaterThan(250)
        ->and($right / $total)->toBeGreaterThanOrEqual(0.95, implode("\n", $missed));
});

it('never fails on odd input', function (string $text): void {
    $read = normaliser()->parse($text);

    expect($read->confidence->score)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100);
})->with(['', '   ', '،،،', '- - -', '12', str_repeat('ش ', 300), '🏠📍', "سطر\nسطر تاني\r\nع 5", 'ش.', '(((', 'el el el', 'ال ال']);

it('keeps every district code unique and every governorate covered', function (): void {
    $districts = (new Districts)->all();
    $codes = array_map(fn ($d) => $d->code, $districts);

    expect(count($codes))->toBe(count(array_unique($codes)))
        ->and(count($districts))->toBeGreaterThan(300);
    foreach (Governorate::cases() as $g) {
        expect((new Districts)->forGovernorate($g))->not->toBeEmpty();
    }
});
