<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Addresses\Application\AddressCountries;
use Modules\Addresses\Application\CustomerAddressReader;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Country;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Workspaces\Application\WorkspaceLocale;

/*
 * The store's country comes before the customer's phone (#590 follow-up): an Egyptian store's order from a Gulf number
 * with a free-text address stays Egyptian unless the address names a place in the phone's country.
 */
beforeEach(function (): void {
    config(['trik.features.gulf' => 'all']);
    $this->ws = ownerWithWorkspace('Cairo Shop')['workspace'];
});

it('keeps an Egyptian store\'s order from a Gulf phone in Egypt unless the address says otherwise', function (): void {
    inWs($this->ws, function (): void {
        $countries = app(AddressCountries::class);
        // a Saudi number, an address that names no Saudi place: Egypt (the store's country)
        expect($countries->countryFor(new Address(raw: '12 شارع التحرير الدقي'), '966512345678'))->toBe(Country::Egypt)
            ->and($countries->countryFor(new Address(raw: 'بجوار المسجد الكبير'), '966512345678'))->toBe(Country::Egypt)
            ->and($countries->countryFor(new Address, '96550012345'))->toBe(Country::Egypt);
        // the address names a Kuwaiti place: Kuwait
        expect($countries->countryFor(new Address(raw: 'السالمية شارع 10 منزل 12'), '96550012345'))->toBe(Country::Kuwait);
        // an address that names its country or region always wins
        expect($countries->countryFor(new Address(raw: 'x', country: 'SA'), '201012345678'))->toBe(Country::SaudiArabia);
    });

    // the order as recorded: no Gulf country put on it (before: Saudi, from the phone)
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, 'G1', '#G1', '966512345678', 'Visitor',
        new Address(raw: '12 شارع التحرير الدقي الجيزة'), [new OrderItemInput('x', 1, 50000)], now())));
    expect($order->address)->not->toHaveKey('country');

    // a chat reply from the same customer: Egyptian unless it names a Gulf place
    inWs($this->ws, function (): void {
        $reader = app(CustomerAddressReader::class);
        expect($reader->read('شارع التحرير الدقي', [], '966512345678')->address->countryCode())->toBe('EG')
            ->and($reader->read('السالمية شارع 10', [], '96550012345')->address->countryCode())->toBe('KW');
    });
});

it('reads a Gulf store\'s orders in its country, an Egyptian phone only when the address names Egypt', function (): void {
    app(WorkspaceLocale::class)->update($this->ws, ['country' => 'SA'], null);
    inWs($this->ws, function (): void {
        $countries = app(AddressCountries::class);
        expect($countries->countryFor(new Address(raw: 'العليا شارع التحلية'), '966512345678'))->toBe(Country::SaudiArabia)
            ->and($countries->countryFor(new Address(raw: 'بجوار المسجد'), '201012345678'))->toBe(Country::SaudiArabia)
            ->and($countries->countryFor(new Address(raw: '12 شارع التحرير الدقي الجيزة'), '201012345678'))->toBe(Country::Egypt)
            ->and($countries->localise(new Address(raw: 'العليا'), '201012345678')->country)->toBe('SA');
    });

    // without the gulf feature the store's Gulf country isn't used: Egypt, as before
    config(['trik.features.gulf' => 'none']);
    inWs($this->ws, fn () => expect(app(AddressCountries::class)->countryFor(new Address(raw: 'العليا'), '966512345678'))->toBe(Country::Egypt));
});

it('reads every address in Egypt without the gulf feature, as before, without reading the workspace\'s country', function (): void {
    config(['trik.features.gulf' => 'none']);
    inWs($this->ws, function (): void {
        $countries = app(AddressCountries::class);
        $countries->countryFor(new Address(raw: 'warm-up'), '201012345678'); // the feature state cached
        DB::enableQueryLog();
        expect($countries->countryFor(new Address(raw: 'السالمية شارع 10 منزل 12'), '96550012345'))->toBe(Country::Egypt)
            ->and($countries->countryFor(new Address(raw: '12 شارع التحرير الدقي'), '201012345678'))->toBe(Country::Egypt);
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $q): bool => str_contains($q, '"workspaces"'))->all();
        DB::disableQueryLog();
        expect($queries)->toBe([]);
    });
});
