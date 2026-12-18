<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Application\Districts;
use Modules\Addresses\Application\GulfPlaces;

beforeEach(function (): void {
    $this->owner = ownerWithWorkspace('Mona Store');
});

it('lists a governorate\'s districts for the picker, from the shipped data', function (): void {
    $res = inboxAs($this->owner['headers'])->getJson('/v1/addresses/districts?governorate=C')->assertOk();

    expect($res->json('meta'))->toBe(['country' => 'EG', 'version' => app(Districts::class)->version()])
        ->and(collect($res->json('data'))->pluck('code'))->toContain('C.nasr-city', 'C.maadi', 'C.new-cairo')
        ->and(collect($res->json('data'))->pluck('governorate')->unique()->all())->toBe(['C'])
        ->and(collect($res->json('data'))->firstWhere('code', 'C.maadi'))->toMatchArray(['name_ar' => 'المعادي', 'name_en' => 'Maadi', 'kind' => 'district']);
});

it('searches by any spelling, fuzzily (pg_trgm), best first', function (string $q, string $code): void {
    $data = inboxAs($this->owner['headers'])->getJson('/v1/addresses/districts?q='.urlencode($q))->assertOk()->json('data');

    expect($data[0]['code'] ?? null)->toBe($code);
})->with([
    ['المعادى', 'C.maadi'],
    ['التجمع', 'C.new-cairo'],
    ['sheikh zayed', 'GZ.sheikh-zayed'],
    ['smouha', 'ALX.smouha'],
    ['مدينه نصر', 'C.nasr-city'],
]);

it('narrows a search to a governorate, and validates the query', function (): void {
    $data = inboxAs($this->owner['headers'])->getJson('/v1/addresses/districts?governorate=DK&q='.urlencode('المطرية'))->assertOk()->json('data');
    expect(collect($data)->pluck('code')->all())->toBe(['DK.matareya']);

    inboxAs($this->owner['headers'])->getJson('/v1/addresses/districts')->assertUnprocessable();
    inboxAs($this->owner['headers'])->getJson('/v1/addresses/districts?governorate=XX')->assertUnprocessable();
    inboxAs($this->owner['headers'])->getJson('/v1/addresses/districts?governorate=C&country=SA')->assertUnprocessable();
    inboxAs($this->owner['headers'])->getJson('/v1/addresses/districts?q=%25%25')->assertOk(); // LIKE wildcards are literal
    inboxAs([])->getJson('/v1/addresses/districts?governorate=C')->assertUnauthorized();
});

it('keeps the table in step with the data file, read-only for the app', function (): void {
    $districts = app(Districts::class);
    expect(Catalog::table('addresses_districts')->where('country', 'EG')->count())->toBe(count($districts->all()))
        ->and(Catalog::table('addresses_districts')->where('country', 'EG')->distinct()->pluck('data_version')->all())->toBe([$districts->version()]);
    // the Gulf places (#296) sit beside them, each country at its own dataset version
    $gulf = app(GulfPlaces::class);
    foreach (GulfPlaces::COUNTRIES as $country) {
        expect(Catalog::table('addresses_districts')->where('country', $country->value)->count())->toBe(count($gulf->places($country)))
            ->and(Catalog::table('addresses_districts')->where('country', $country->value)->distinct()->pluck('data_version')->all())->toBe([$gulf->version($country)]);
    }

    // only migrations write reference data
    expect(fn () => DB::transaction(fn () => Catalog::table('addresses_districts')->where('code', 'C.maadi')->update(['name_ar' => 'x'])))
        ->toThrow(QueryException::class, 'permission denied');
});

it('parses a pasted address and scores it, without storing anything', function (): void {
    $res = inboxAs($this->owner['headers'])->postJson('/v1/addresses/parse', ['text' => '١٢ ش التحرير الدقي عمارة ٥ الدور ٣'])->assertOk();

    expect($res->json('data.suggestion'))->toMatchArray(['governorate' => 'GZ', 'area' => 'الدقي', 'street' => 'شارع التحرير', 'floor' => '3'])
        ->and($res->json('data.district.code'))->toBe('GZ.dokki')
        ->and($res->json('data.low'))->toBeFalse()
        ->and($res->json('data.low_below'))->toBe(AddressNormaliser::lowBelow())
        ->and($res->json('data.reasons.0'))->toHaveKeys(['code', 'points', 'ar', 'en']);

    inboxAs($this->owner['headers'])->postJson('/v1/addresses/parse', ['text' => 'المعادي', 'governorate' => 'GZ'])->assertOk()
        ->assertJsonPath('data.suggestion.governorate', 'GZ')->assertJsonPath('data.district', null);
    inboxAs($this->owner['headers'])->postJson('/v1/addresses/parse', ['text' => str_repeat('a', 501)])->assertUnprocessable();
    inboxAs($this->owner['headers'])->postJson('/v1/addresses/parse', [])->assertUnprocessable();
});

it('normalises thousands of addresses a second', function (): void {
    $lines = array_values(array_filter(file(dirname(__DIR__).'/Fixtures/eg-addresses.txt', FILE_IGNORE_NEW_LINES) ?: [], fn (string $l): bool => $l !== '' && ! str_starts_with($l, '#')));
    $texts = array_map(fn (string $l): string => explode('|', $l, 2)[1], $lines);
    $normaliser = app(AddressNormaliser::class);
    $normaliser->parse('warm up');

    $start = hrtime(true);
    $n = 0;
    for ($round = 0; $round < 5; $round++) {
        foreach ($texts as $t) {
            $normaliser->parse($t, hasPhone: true);
            $n++;
        }
    }
    $perSecond = $n / ((hrtime(true) - $start) / 1e9);
    fwrite(STDERR, sprintf("\n  address normaliser: %d addresses, %.0f per second\n", $n, $perSecond));

    expect($perSecond)->toBeGreaterThan(1000); // a loose floor for slow CI machines (about 10,000/s on one core)
});

it('counts the picker and the paste box on their own throttle keys, not the user\'s shared one', function (): void {
    $userId = (string) $this->owner['user']->id;
    for ($i = 0; $i < 11; $i++) {
        inboxAs($this->owner['headers'])->getJson('/v1/addresses/districts?q=maadi')->assertOk();
    }
    inboxAs($this->owner['headers'])->postJson('/v1/addresses/parse', ['text' => '12 ش التحرير الدقي'])->assertOk();

    // a plain throttle:N,M keys on the user alone: the 10-a-minute store install limit would be spent by now
    expect(RateLimiter::attempts(sha1($userId)))->toBe(0)
        ->and(RateLimiter::attempts('addresses-districts'.sha1($userId)))->toBe(11);
});
