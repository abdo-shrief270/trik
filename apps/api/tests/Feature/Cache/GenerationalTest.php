<?php

declare(strict_types=1);

use App\Support\Cache\Generational;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;

/*
 * The generation cache (#514) that cached security state goes through: WorkspaceStatus, Features, Maintenance and the
 * per-account limits. The races themselves are tested where the state lives (CachedStateTest, LimitsTest).
 */

it('caches under the current generation, and a bump makes every earlier entry unreachable', function (): void {
    $loads = 0;
    $load = function () use (&$loads): string {
        $loads++;

        return "v{$loads}";
    };

    expect(Generational::remember('t', 'a', 60, $load))->toBe('v1')
        ->and(Generational::remember('t', 'a', 60, $load))->toBe('v1')
        ->and($loads)->toBe(1);
    $gen = Generational::generation('t', 'a');
    expect(Cache::get(Generational::dataKey('t', 'a', $gen)))->toBe('v1');

    Generational::bump('t', 'a');
    expect(Generational::generation('t', 'a'))->toBe($gen + 1)
        ->and(Generational::remember('t', 'a', 60, $load))->toBe('v2')
        ->and(Cache::get(Generational::dataKey('t', 'a', $gen)))->toBe('v1'); // still there, but nobody reads it

    // ids and names don't share generations
    expect(Generational::remember('t', 'b', 60, $load))->toBe('v3')
        ->and(Generational::remember('u', 'a', 60, $load))->toBe('v4');
});

it('caches false as a value (only null means "not cached")', function (): void {
    $loads = 0;
    $load = function () use (&$loads): bool {
        $loads++;

        return false;
    };

    expect(Generational::remember('t', 'f', 60, $load))->toBeFalse()
        ->and(Generational::remember('t', 'f', 60, $load))->toBeFalse()
        ->and($loads)->toBe(1);
});

it('invalidate() outside a transaction bumps twice (now, and the after-commit bump at once)', function (): void {
    $gen = Generational::generation('t', 'a');
    Generational::invalidate('t', 'a');

    expect(Generational::generation('t', 'a'))->toBe($gen + 2);
});

it('invalidate() in a transaction bumps now and again once it commits', function (): void {
    $gen = Generational::generation('t', 'a');
    Catalog::transaction(function () use ($gen): void {
        Generational::invalidate('t', 'a');
        expect(Generational::generation('t', 'a'))->toBe($gen + 1);
    });

    expect(Generational::generation('t', 'a'))->toBe($gen + 2);
});

it('invalidate() bumps again when the transaction rolls back: a value read inside it is never served', function (): void {
    $gen = Generational::generation('t', 'a');
    try {
        Catalog::transaction(function (): void {
            Generational::invalidate('t', 'a');
            Generational::remember('t', 'a', 60, fn (): string => 'uncommitted'); // a read inside the transaction
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(Generational::generation('t', 'a'))->toBe($gen + 2)
        ->and(Generational::remember('t', 'a', 60, fn (): string => 'committed'))->toBe('committed');
});

it('restarts a lost generation at random, never where an earlier run of generations left entries', function (): void {
    $starts = [];
    foreach (range(1, 5) as $i) {
        Cache::forget(Generational::generationKey('t', 'a')); // expired or evicted
        $starts[] = Generational::generation('t', 'a');
    }

    expect(array_unique($starts))->toHaveCount(5)
        ->and(min($starts))->toBeGreaterThanOrEqual(1);
});

it('expires an entry after its TTL, and the generation after a day', function (): void {
    $loads = 0;
    $load = function () use (&$loads): int {
        return ++$loads;
    };

    Generational::remember('t', 'a', 60, $load);
    $gen = Generational::generation('t', 'a');
    $this->travel(59)->seconds();
    expect(Generational::remember('t', 'a', 60, $load))->toBe(1);
    $this->travel(2)->seconds();
    expect(Generational::remember('t', 'a', 60, $load))->toBe(2)
        ->and(Generational::generation('t', 'a'))->toBe($gen);

    $this->travel(Generational::GENERATION_TTL + 1)->seconds();
    expect(Cache::get(Generational::generationKey('t', 'a')))->toBeNull()
        ->and(Generational::generation('t', 'a'))->not->toBe($gen);
});

it('loads directly, caching nothing, when the generation can\'t be read', function (): void {
    Exceptions::fake();
    Cache::shouldReceive('get')->andThrow(new RedisException('Connection refused'));
    Cache::shouldReceive('put')->never();
    Cache::shouldReceive('add')->never();

    expect(Generational::remember('t', 'a', 60, fn (): string => 'from the database'))->toBe('from the database');
    Exceptions::assertReported(RedisException::class);
});

it('still answers when the cache can be read but not written', function (): void {
    Exceptions::fake();
    Cache::shouldReceive('get')->andReturn(null);
    Cache::shouldReceive('add')->andReturn(true);
    Cache::shouldReceive('put')->andThrow(new RedisException('READONLY'));

    expect(Generational::remember('t', 'a', 60, fn (): string => 'fresh'))->toBe('fresh');
    Exceptions::assertReported(RedisException::class);
});

it('refuses a change when the cache is down (the write\'s transaction rolls back)', function (): void {
    Cache::shouldReceive('add')->andThrow(new RedisException('Connection refused'));

    expect(fn () => Generational::invalidate('t', 'a'))->toThrow(RedisException::class);
});

it('reports, not throws, when only the after-commit bump fails: the change has happened', function (): void {
    Exceptions::fake();
    $calls = 0;
    Cache::shouldReceive('add')->andReturn(true);
    Cache::shouldReceive('increment')->andReturnUsing(function () use (&$calls): int {
        if (++$calls > 1) {
            throw new RedisException('Connection reset');
        }

        return 2;
    });

    Catalog::transaction(fn () => Generational::invalidate('t', 'a'));

    expect($calls)->toBe(2);
    Exceptions::assertReported(RedisException::class);
});

it('bumps after the catalog commits, not after a shard transaction nested in it', function (): void {
    $shard = useSecondShard();
    try {
        $before = Generational::generation('t', 'nest');
        Catalog::connection()->transaction(function () use ($shard, $before): void {
            $shard->transaction(function () use ($before): void {
                Generational::invalidate('t', 'nest');
                expect(Generational::generation('t', 'nest'))->toBe($before + 1); // the in-transaction bump
            });
            // the shard committed: the catalog hasn't, so no second bump yet
            expect(Generational::generation('t', 'nest'))->toBe($before + 1);
        });
        expect(Generational::generation('t', 'nest'))->toBe($before + 2); // after the catalog's commit
    } finally {
        leaveSecondShard();
    }
});

it('bumps after a rollback of the catalog transaction around a shard transaction', function (): void {
    $shard = useSecondShard();
    try {
        $before = Generational::generation('t', 'nest2');
        try {
            Catalog::connection()->transaction(function () use ($shard): void {
                $shard->transaction(fn () => Generational::invalidate('t', 'nest2'));
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
        }
        expect(Generational::generation('t', 'nest2'))->toBe($before + 2);
    } finally {
        leaveSecondShard();
    }
});

it('bumps at once when no catalog transaction is open', function (): void {
    $before = Generational::generation('t', 'plain');
    Generational::invalidate('t', 'plain');
    expect(Generational::generation('t', 'plain'))->toBe($before + 2);
});

it('re-sets a generation key that was evicted between add and increment, with its TTL', function (): void {
    $key = Generational::generationKey('t', 'evict');
    Cache::shouldReceive('add')->once()->andReturnTrue();
    Cache::shouldReceive('increment')->once()->with($key)->andReturn(1);
    Cache::shouldReceive('put')->once()->withArgs(fn ($k, $v, $ttl) => $k === $key && $v > 1 && $ttl === Generational::GENERATION_TTL);

    Generational::bump('t', 'evict');
});
