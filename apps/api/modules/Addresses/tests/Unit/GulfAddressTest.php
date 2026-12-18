<?php

declare(strict_types=1);

use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Application\Districts;
use Modules\Addresses\Application\GulfPlaces;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Country;

/* Gulf countries in the address data and the normaliser (#296). */

it('ships every first-level region of the six Gulf countries, with Arabic and English names', function (Country $country, int $regions): void {
    $gulf = new GulfPlaces;
    $list = $gulf->regions($country);

    expect($list)->toHaveCount($regions);
    foreach ($list as $r) {
        expect($r->country)->toBe($country->value)
            ->and($r->code)->toStartWith($country->value.'-')
            ->and(Country::ofRegion($r->code))->toBe($country)
            ->and($r->nameAr)->not->toBe('')->and($r->nameEn)->not->toBe('')
            ->and(preg_match('/\p{Arabic}/u', $r->nameAr))->toBe(1);
    }
    // every place belongs to a region of its country, with a unique code
    $codes = array_map(fn ($r) => $r->code, $list);
    foreach ($gulf->places($country) as $p) {
        expect($codes)->toContain($p->region)->and($p->code)->toStartWith($p->region.'.');
    }
    // every region has at least one place
    foreach ($codes as $code) {
        expect($gulf->places($country, $code))->not->toBeEmpty();
    }
})->with([
    'Saudi Arabia' => [Country::SaudiArabia, 13],
    'UAE' => [Country::Uae, 7],
    'Kuwait' => [Country::Kuwait, 6],
    'Qatar' => [Country::Qatar, 8],
    'Bahrain' => [Country::Bahrain, 4],
    'Oman' => [Country::Oman, 11],
]);

it('knows each Gulf mobile plan and the country of a phone', function (): void {
    expect(Country::ofPhone('96550012345'))->toBe(Country::Kuwait)
        ->and(Country::ofPhone('+974 3312 3456'))->toBe(Country::Qatar)
        ->and(Country::ofPhone('0097336001234'))->toBe(Country::Bahrain)
        ->and(Country::ofPhone('96892123456'))->toBe(Country::Oman)
        ->and(Country::ofPhone('201012345678'))->toBe(Country::Egypt)
        ->and(Country::ofPhone('962791234567'))->toBeNull()
        ->and(Country::ofPhone(null))->toBeNull()
        ->and(Country::Kuwait->isMobile('96550012345'))->toBeTrue()
        ->and(Country::Kuwait->isMobile('96520012345'))->toBeFalse() // a landline
        ->and(Country::Bahrain->isMobile('97366012345'))->toBeTrue()
        ->and(Country::Bahrain->isMobile('97317001234'))->toBeFalse()
        ->and(Country::Oman->isMobile('96824123456'))->toBeFalse()
        ->and(Country::ofRegion('BH'))->toBe(Country::Egypt) // Beheira
        ->and(Country::ofRegion('BH-13'))->toBe(Country::Bahrain)
        ->and(Country::ofRegion('EG-C'))->toBeNull()
        ->and(Country::ofRegion('XX-01'))->toBeNull();
});

it('reads a Gulf address with that country\'s regions and places', function (Country $country, string $text, ?string $region, ?string $place): void {
    $read = (new AddressNormaliser(new Districts))->parse($text, null, false, $country);

    expect($read->address->countryCode())->toBe($country->value)
        ->and($read->address->governorate)->toBeNull()
        ->and($read->address->region)->toBe($region)
        ->and($read->place?->code)->toBe($place)
        ->and($read->district)->toBeNull()
        ->and($read->toCheck()['district']['code'] ?? null)->toBe($place);
})->with([
    'Riyadh, a district' => [Country::SaudiArabia, 'حي العليا الرياض شارع التحلية عمارة 12', 'SA-01', 'SA-01.olaya'],
    'Jeddah from the city' => [Country::SaudiArabia, 'جده حي الروضه شارع فلسطين', 'SA-02', 'SA-02.jeddah'],
    'Dubai, English' => [Country::Uae, 'Dubai Marina, Marina Walk, building 5', 'AE-DU', 'AE-DU.marina'],
    'Kuwait, area and block' => [Country::Kuwait, 'السالميه قطعة 5 شارع 10 منزل 12', 'KW-HA', 'KW-HA.salmiya'],
    'Kuwait, the capital' => [Country::Kuwait, 'kuwait city sharq', 'KW-KU', 'KW-KU.kuwait-city'],
    'Qatar, West Bay' => [Country::Qatar, 'الدوحة الخليج الغربي شارع 820 مبنى 15', 'QA-DA', 'QA-DA.west-bay'],
    'Bahrain, Seef' => [Country::Bahrain, 'Seef, road 2803, building 12', 'BH-13', 'BH-13.seef'],
    'Oman, Salalah misspelt' => [Country::Oman, 'صلالا شارع السلطان قابوس', 'OM-ZU', 'OM-ZU.salalah'],
    'Oman, a region only' => [Country::Oman, 'محافظة مسقط', 'OM-MA', null],
]);

it('keeps the region the store gave and leaves Egypt untouched', function (): void {
    $n = new AddressNormaliser(new Districts);
    $given = $n->parse('شارع 10 منزل 12', null, false, Country::Kuwait, 'KW-AH');
    expect($given->address->region)->toBe('KW-AH')->and($given->governorateSource)->toBe('structured');
    // a region of another country is not taken
    expect($n->parse('شارع 10', null, false, Country::Kuwait, 'SA-01')->address->region)->toBeNull();

    $eg = $n->parse('12 شارع التحرير، الدقي');
    expect($eg->address->toArray())->not->toHaveKey('country')->and($eg->address->governorate?->value)->toBe('GZ')->and($eg->place)->toBeNull();
    // the Saudi data never answers for an Egyptian address, nor Egypt's for a Saudi one
    expect($n->parse('العليا')->place)->toBeNull()
        ->and($n->parse('الدقي', null, false, Country::SaudiArabia)->district)->toBeNull();
    expect(Address::fromArray(['country' => 'KW'])->countryCode())->toBe('KW');
});
