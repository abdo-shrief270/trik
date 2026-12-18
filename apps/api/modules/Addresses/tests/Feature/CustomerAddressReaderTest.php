<?php

declare(strict_types=1);

use Modules\Addresses\Application\AddressCountries;
use Modules\Addresses\Application\CustomerAddressReader;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Country;

/* A customer's address reply in chat is read in their country (#296): the order's, else the phone's, behind `gulf`. */
beforeEach(function (): void {
    $this->ws = ownerWithWorkspace('Reply Store')['workspace'];
});

it('reads a reply with the Gulf country of the customer\'s phone, the store\'s region as the fallback', function (): void {
    inWs($this->ws, function (): void {
        $reader = app(CustomerAddressReader::class);

        $kw = $reader->read('السالمية شارع 10 منزل 12', [], '96550012345');
        expect($kw->address->countryCode())->toBe('KW')->and($kw->address->region)->toBe('KW-HA')->and($kw->place?->code)->toBe('KW-HA.salmiya');

        // the customer names no region: the store's one (of the same country) is used
        $fallback = $reader->read('شارع 10 منزل 12', ['governorate' => 'KW-AH', 'country' => 'KW'], '96550012345');
        expect($fallback->address->region)->toBe('KW-AH');

        // the order's own country wins over the phone's
        $sa = $reader->read('العليا شارع التحلية', ['country' => 'SA'], '96550012345');
        expect($sa->address->countryCode())->toBe('SA')->and($sa->place?->code)->toBe('SA-01.olaya');

        // an Egyptian customer: exactly as before
        $eg = $reader->read('12 شارع التحرير الدقي', ['governorate' => 'GZ'], '201012345678');
        expect($eg->address->governorate?->value)->toBe('GZ')->and($eg->district?->code)->toBe('GZ.dokki')->and($eg->address->toArray())->not->toHaveKey('country');
    });
});

it('stays Egyptian without the gulf feature', function (): void {
    config(['trik.features.gulf' => 'none']);
    inWs($this->ws, function (): void {
        expect(app(AddressCountries::class)->countryFor(new Address(raw: 'x'), '96550012345'))->toBe(Country::Egypt)
            ->and(app(CustomerAddressReader::class)->read('السالمية', [], '96550012345')->address->countryCode())->toBe('EG');
    });
});
