<?php

declare(strict_types=1);

use App\Support\Cache\Durable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;

/*
 * Single-use state (install states, consent links, pending installs) is taken with Durable::take(): only the request whose
 * delete removed the key gets the value, so two callbacks racing for the same state can't both use it (#566 review).
 */

it('gives the value once', function (): void {
    Durable::store()->put('t:once', ['shop' => 'laila.myshopify.com'], 60);

    expect(Durable::take('t:once'))->toBe(['shop' => 'laila.myshopify.com'])
        ->and(Durable::take('t:once'))->toBeNull()
        ->and(Durable::take('t:never'))->toBeNull();
});

it('gives nothing to the racer whose delete came second', function (): void {
    // another request takes the key between this one's read and its delete
    $racy = new class extends ArrayStore
    {
        public function get($key)
        {
            $value = parent::get($key);
            parent::forget($key);

            return $value;
        }
    };
    Cache::extend('racy', fn () => Cache::repository($racy));
    config(['cache.stores.racy' => ['driver' => 'racy'], 'cache.durable' => 'racy']);
    Durable::store()->put('t:race', 'state', 60);

    expect(Durable::take('t:race'))->toBeNull();
});
