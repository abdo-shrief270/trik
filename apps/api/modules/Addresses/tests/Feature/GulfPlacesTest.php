<?php

declare(strict_types=1);

beforeEach(function (): void {
    $this->owner = ownerWithWorkspace('Sara Store');
});

it('lists the countries with their phone, currency and time zone (#296)', function (): void {
    $countries = collect(inboxAs($this->owner['headers'])->getJson('/v1/addresses/countries')->assertOk()->json('data'))->keyBy('code');
    expect($countries->keys()->all())->toBe(['EG', 'SA', 'AE'])
        ->and($countries['SA'])->toMatchArray(['calling_code' => '966', 'currency' => 'SAR', 'currency_minor_digits' => 2, 'timezone' => 'Asia/Riyadh'])
        ->and($countries['AE'])->toMatchArray(['calling_code' => '971', 'currency' => 'AED', 'timezone' => 'Asia/Dubai'])
        ->and($countries['SA']['example'])->toBe(['local' => '0512345678', 'international' => '+966512345678']);
});

it('lists regions and searches places in the Gulf', function (): void {
    $h = $this->owner['headers'];
    inboxAs($h)->getJson('/v1/addresses/regions?country=SA')->assertOk()->assertJsonCount(13, 'data')->assertJsonPath('data.0.code', 'SA-01');
    inboxAs($h)->getJson('/v1/addresses/regions?country=AE')->assertOk()->assertJsonCount(7, 'data');
    inboxAs($h)->getJson('/v1/addresses/regions?country=EG')->assertOk()->assertJsonPath('data.0.country', 'EG');
    inboxAs($h)->getJson('/v1/addresses/regions?country=KW')->assertUnprocessable();

    $riyadh = collect(inboxAs($h)->getJson('/v1/addresses/districts?country=SA&region=SA-01')->assertOk()->json('data'))->pluck('code');
    expect($riyadh)->toContain('SA-01.olaya', 'SA-01.riyadh');
    expect(collect(inboxAs($h)->getJson('/v1/addresses/districts?country=SA&q='.urlencode('العليا'))->assertOk()->json('data'))->pluck('code')->first())->toBe('SA-01.olaya');
    expect(collect(inboxAs($h)->getJson('/v1/addresses/districts?country=AE&q=marina')->assertOk()->json('data'))->pluck('region')->unique()->all())->toBe(['AE-DU']);
    inboxAs($h)->getJson('/v1/addresses/districts?country=SA&region=GZ')->assertUnprocessable();
    inboxAs($h)->getJson('/v1/addresses/districts?country=SA')->assertUnprocessable();
    inboxAs([])->getJson('/v1/addresses/regions?country=SA')->assertUnauthorized();
});
