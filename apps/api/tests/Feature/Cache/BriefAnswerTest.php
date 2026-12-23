<?php

declare(strict_types=1);

use App\Support\Cache\BriefAnswer;
use Illuminate\Support\Facades\Cache;

it('computes once and keeps the answer, zero included', function (): void {
    $runs = 0;
    $ask = function () use (&$runs): int {
        return BriefAnswer::remember('brief:zero', 5, function () use (&$runs): int {
            $runs++;

            return 0;
        });
    };
    expect([$ask(), $ask(), $ask()])->toBe([0, 0, 0])->and($runs)->toBe(1);
    $this->travel(6)->seconds();
    $ask();
    expect($runs)->toBe(2);
});

it('lets one request compute while the others wait for its answer', function (): void {
    $answer = BriefAnswer::remember('brief:one', 5, function (): string {
        // another request arriving now can't start its own
        expect(Cache::lock('brief:one:computing', 10)->get())->toBeFalse();

        return 'first';
    });
    expect($answer)->toBe('first')->and(Cache::lock('brief:one:computing', 10)->get())->toBeTrue();
});

it('answers anyway when the one computing takes too long', function (): void {
    Cache::lock('brief:slow:computing', 60)->get();
    expect(BriefAnswer::remember('brief:slow', 5, fn (): string => 'mine'))->toBe('mine');
});
