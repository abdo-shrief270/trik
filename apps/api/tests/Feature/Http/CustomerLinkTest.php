<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * The limits of the links a shop's customers open (the payment and tracking pages, chat and campaign links). A mobile network puts thousands of
 * phones behind one address, so an address may open many right links, and few wrong ones.
 */
beforeEach(function (): void {
    $this->lookups = 0;
    Route::get('probe/{token}', function (string $token) {
        $this->lookups++;

        return str_starts_with($token, 'right') ? response()->json(['ok' => true]) : abort(404);
    })->middleware(['throttle:customer-pages', 'customer-link:probe,20,60']);
});

function openLink(string $token, string $address = '192.0.2.1'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $address])->getJson("/probe/{$token}");
}

it('lets a hundred customers of one mobile network read their pages every 15 seconds', function (): void {
    foreach (range(1, 4) as $_) {
        foreach (range(1, 100) as $customer) {
            openLink("right-{$customer}")->assertOk();
        }
    }
});

it('answers 20 wrong links a minute, then refuses without a look-up what the address has not opened, right or wrong', function (): void {
    openLink('right-open')->assertOk();
    foreach (range(1, 20) as $i) {
        openLink("wrong-{$i}")->assertNotFound();
    }
    $this->lookups = 0;
    openLink('wrong-21')->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('code', 'rate-limited');
    openLink('right-new')->assertStatus(429);
    expect($this->lookups)->toBe(0);
    openLink('right-open')->assertOk();                   // the page that was open there goes on
    openLink('right-new', '192.0.2.2')->assertOk();       // and every other address
    openLink('right-open', '192.0.2.3')->assertOk();

    $this->travel(61)->seconds();
    openLink('right-new')->assertOk();
    openLink('wrong-22')->assertNotFound();
});

it('counts one link for itself, whoever reads it', function (): void {
    foreach (range(1, 60) as $i) {
        openLink('right-one', '192.0.2.'.($i % 5))->assertOk();
    }
    openLink('right-one', '192.0.2.9')->assertStatus(429);
    openLink('right-two')->assertOk();
});

it('counts one link once, however its address is spelt', function (): void {
    foreach (range(1, 60) as $i) {
        openLink($i % 2 === 0 ? 'right-one' : '%72ight-one')->assertOk();
    }
    openLink('righ%74-one')->assertStatus(429);
});

it('forgets a link that is gone, so it counts as wrong again', function (): void {
    openLink('right-x')->assertOk();
    Route::get('probe/{token}', fn () => abort(404))->middleware(['customer-link:probe,20,60']);
    openLink('right-x')->assertNotFound();
    foreach (range(1, 20) as $_) {
        openLink('right-x')->assertNotFound();
    }
    openLink('right-x')->assertStatus(429);
});

it('has a much higher limit for the address itself', function (): void {
    config(['trik.api.customer_pages_per_minute' => 5]);
    foreach (range(1, 5) as $i) {
        openLink("right-{$i}")->assertOk();
    }
    openLink('right-1')->assertStatus(429);
    openLink('right-1', '192.0.2.2')->assertOk();
});

it('is on every page a customer opens, in place of the limits by address alone', function (): void {
    foreach (['payments.page' => 'customer-link:pay,300,60', 'orders.track' => 'customer-link:track,300,60', 'channels.public.chat' => 'customer-link:chat-links,60',
        'channels.public.tracked' => 'customer-link:chat-links,60', 'channels.public.script' => 'customer-link:button-scripts,60'] as $name => $limit) {
        $route = Route::getRoutes()->getByName($name);
        $used = array_diff($route->gatherMiddleware(), $route->excludedMiddleware());
        expect($used)->toContain($limit);
        $throttles = array_values(array_filter($used, fn (string $m): bool => str_starts_with($m, 'throttle:')));
        foreach ($throttles as $throttle) {
            $limiter = RateLimiter::limiter(Str::after($throttle, 'throttle:'));
            $rate = $limiter === null ? null : $limiter(request());
            expect($rate)->toBeInstanceOf(Limit::class)->and($rate->maxAttempts)->toBeGreaterThanOrEqual(1200);
        }
        expect($throttles)->not->toBe([]);
    }
});
