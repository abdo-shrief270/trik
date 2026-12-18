<?php

declare(strict_types=1);
use Modules\Addresses\Domain\Country;

beforeEach(function (): void {
    $this->owner = ownerWithWorkspace('Sara Store');
});

it('lists the countries with their phone, currency and time zone (#296)', function (): void {
    $countries = collect(inboxAs($this->owner['headers'])->getJson('/v1/addresses/countries')->assertOk()->json('data'))->keyBy('code');
    expect($countries->keys()->all())->toBe(['EG', 'SA', 'AE', 'KW', 'QA', 'BH', 'OM'])
        ->and($countries['SA'])->toMatchArray(['calling_code' => '966', 'currency' => 'SAR', 'currency_minor_digits' => 2, 'timezone' => 'Asia/Riyadh'])
        ->and($countries['AE'])->toMatchArray(['calling_code' => '971', 'currency' => 'AED', 'timezone' => 'Asia/Dubai'])
        ->and($countries['SA']['example'])->toBe(['local' => '0512345678', 'international' => '+966512345678'])
        ->and($countries['KW'])->toMatchArray(['calling_code' => '965', 'currency' => 'KWD', 'currency_minor_digits' => 3, 'timezone' => 'Asia/Kuwait'])
        ->and($countries['QA'])->toMatchArray(['calling_code' => '974', 'currency' => 'QAR', 'currency_minor_digits' => 2, 'timezone' => 'Asia/Qatar'])
        ->and($countries['BH'])->toMatchArray(['calling_code' => '973', 'currency' => 'BHD', 'currency_minor_digits' => 3, 'timezone' => 'Asia/Bahrain'])
        ->and($countries['OM'])->toMatchArray(['calling_code' => '968', 'currency' => 'OMR', 'currency_minor_digits' => 3, 'timezone' => 'Asia/Muscat'])
        ->and($countries['KW']['example'])->toBe(['local' => '50012345', 'international' => '+96550012345']);

    // every example is a mobile number of its own country, by its own pattern
    foreach ($countries as $code => $c) {
        expect(Country::from($code)->isMobile(ltrim($c['example']['international'], '+')))->toBeTrue();
    }
});

it('lists regions and searches places in the Gulf', function (): void {
    $h = $this->owner['headers'];
    inboxAs($h)->getJson('/v1/addresses/regions?country=SA')->assertOk()->assertJsonCount(13, 'data')->assertJsonPath('data.0.code', 'SA-01');
    inboxAs($h)->getJson('/v1/addresses/regions?country=AE')->assertOk()->assertJsonCount(7, 'data');
    inboxAs($h)->getJson('/v1/addresses/regions?country=EG')->assertOk()->assertJsonPath('data.0.country', 'EG');
    inboxAs($h)->getJson('/v1/addresses/regions?country=KW')->assertOk()->assertJsonCount(6, 'data')->assertJsonPath('data.0.country', 'KW');
    inboxAs($h)->getJson('/v1/addresses/regions?country=QA')->assertOk()->assertJsonCount(8, 'data');
    inboxAs($h)->getJson('/v1/addresses/regions?country=BH')->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('data.0.code', 'BH-13');
    inboxAs($h)->getJson('/v1/addresses/regions?country=OM')->assertOk()->assertJsonCount(11, 'data');
    inboxAs($h)->getJson('/v1/addresses/regions?country=JO')->assertUnprocessable();

    $riyadh = collect(inboxAs($h)->getJson('/v1/addresses/districts?country=SA&region=SA-01')->assertOk()->json('data'))->pluck('code');
    expect($riyadh)->toContain('SA-01.olaya', 'SA-01.riyadh');
    expect(collect(inboxAs($h)->getJson('/v1/addresses/districts?country=SA&q='.urlencode('العليا'))->assertOk()->json('data'))->pluck('code')->first())->toBe('SA-01.olaya');
    expect(collect(inboxAs($h)->getJson('/v1/addresses/districts?country=AE&q=marina')->assertOk()->json('data'))->pluck('region')->unique()->all())->toBe(['AE-DU']);
    expect(collect(inboxAs($h)->getJson('/v1/addresses/districts?country=KW&q=salmiya')->assertOk()->json('data'))->pluck('code')->first())->toBe('KW-HA.salmiya');
    expect(collect(inboxAs($h)->getJson('/v1/addresses/districts?country=OM&region=OM-ZU')->assertOk()->json('data'))->pluck('code'))->toContain('OM-ZU.salalah');
    inboxAs($h)->getJson('/v1/addresses/districts?country=KW&region=SA-01')->assertUnprocessable();
    inboxAs($h)->getJson('/v1/addresses/districts?country=SA&region=GZ')->assertUnprocessable();
    inboxAs($h)->getJson('/v1/addresses/districts?country=SA')->assertUnprocessable();
    inboxAs([])->getJson('/v1/addresses/regions?country=SA')->assertUnauthorized();
});
