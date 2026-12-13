<?php

declare(strict_types=1);

use App\Support\Cache\Durable;
use App\Support\Http\Idempotency;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;

// The two Redis roles (#361): the queue instance (queues, sessions, locks, rate limits, idempotency) and the
// evictable cache instance (the plain cache store only).

/** A unique job, for the unique-lock check. */
final class SplitUniqueJob implements ShouldBeUnique
{
    public function __construct(public string $id) {}

    public function uniqueId(): string
    {
        return $this->id;
    }
}

/**
 * Evaluates a config file under the given environment (only these REDIS_* / CACHE_* variables set).
 *
 * @param  array<string, string>  $env
 * @return array<string, mixed>
 */
function configUnder(string $file, array $env): array
{
    $names = ['REDIS_URL', 'REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD', 'REDIS_USERNAME', 'REDIS_DB', 'REDIS_DURABLE_DB',
        'REDIS_CACHE_URL', 'REDIS_CACHE_HOST', 'REDIS_CACHE_PORT', 'REDIS_CACHE_PASSWORD', 'REDIS_CACHE_USERNAME', 'REDIS_CACHE_DB',
        'REDIS_CACHE_CONNECTION', 'REDIS_CACHE_LOCK_CONNECTION', 'REDIS_DURABLE_CONNECTION',
        'CACHE_STORE', 'CACHE_DURABLE_STORE', 'CACHE_LIMITER_STORE'];
    $saved = [];
    foreach ($names as $name) {
        $saved[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
        if (isset($env[$name])) {
            $_ENV[$name] = $_SERVER[$name] = $env[$name];
            putenv("{$name}={$env[$name]}");
        }
    }
    try {
        return (static fn (): array => require config_path($file))();
    } finally {
        foreach ($saved as $name => [$e, $s, $p]) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
            if ($e !== null) {
                $_ENV[$name] = $e;
            }
            if ($s !== null) {
                $_SERVER[$name] = $s;
            }
            if ($p !== false) {
                putenv("{$name}={$p}");
            }
        }
    }
}

/**
 * Deletes the keys matching a pattern (without the connection's prefix) with SCAN: the app's Redis user may run neither
 * KEYS nor FLUSHDB on the queue instance (the production ACL, CI's pair).
 */
function deleteRedisKeys(string $connection, string $pattern): void
{
    $redis = Redis::connection($connection);
    $prefix = (string) config('database.redis.options.prefix');
    $cursor = null;
    do {
        $page = $redis->scan($cursor, ['match' => $prefix.$pattern, 'count' => 1000]);
        if ($page === false) {
            break;
        }
        [$cursor, $keys] = $page;
        foreach ((array) $keys as $key) {
            $redis->del(Str::after((string) $key, $prefix));
        }
    } while ((int) $cursor !== 0);
}

/** Empties the cache store the way an eviction or a flush would: deletes every key of the cache store, not with FLUSHDB. */
function evictTheCache(): void
{
    deleteRedisKeys('cache', config('cache.prefix').'*');
}

describe('configuration', function (): void {
    it('keeps today\'s layout with only REDIS_* set: one server, queue db 0, cache db 1, durable db 2', function (): void {
        $redis = configUnder('database.php', ['REDIS_HOST' => 'redis', 'REDIS_PORT' => '6379', 'REDIS_PASSWORD' => 's3cret'])['redis'];

        foreach (['default' => '0', 'cache' => '1', 'durable' => '2'] as $connection => $db) {
            expect($redis[$connection])->toMatchArray(['host' => 'redis', 'port' => '6379', 'password' => 's3cret', 'database' => $db, 'url' => null]);
        }
    });

    it('moves only the cache with REDIS_CACHE_*', function (): void {
        $redis = configUnder('database.php', [
            'REDIS_HOST' => 'redis-queue', 'REDIS_PORT' => '6379', 'REDIS_PASSWORD' => 'q',
            'REDIS_CACHE_HOST' => 'redis-cache', 'REDIS_CACHE_PORT' => '6380', 'REDIS_CACHE_PASSWORD' => 'c', 'REDIS_CACHE_DB' => '0',
        ])['redis'];

        expect($redis['default'])->toMatchArray(['host' => 'redis-queue', 'port' => '6379', 'password' => 'q', 'database' => '0'])
            ->and($redis['durable'])->toMatchArray(['host' => 'redis-queue', 'port' => '6379', 'password' => 'q', 'database' => '2'])
            ->and($redis['cache'])->toMatchArray(['host' => 'redis-cache', 'port' => '6380', 'password' => 'c', 'database' => '0']);
    });

    it('follows REDIS_URL for the cache only while the cache has no host of its own', function (): void {
        expect(configUnder('database.php', ['REDIS_URL' => 'redis://:p@one:6379'])['redis']['cache']['url'])->toBe('redis://:p@one:6379')
            ->and(configUnder('database.php', ['REDIS_URL' => 'redis://:p@one:6379', 'REDIS_CACHE_HOST' => 'two'])['redis']['cache'])
            ->toMatchArray(['url' => null, 'host' => 'two'])
            ->and(configUnder('database.php', ['REDIS_URL' => 'redis://one', 'REDIS_CACHE_URL' => 'redis://two'])['redis']['cache']['url'])->toBe('redis://two');
    });

    it('puts the cache on the cache instance and its locks, the rate limiter and the durable store on the queue instance', function (): void {
        $cache = configUnder('cache.php', ['CACHE_STORE' => 'redis']);

        expect($cache['stores']['redis'])->toMatchArray(['connection' => 'cache', 'lock_connection' => 'default'])
            ->and($cache['stores']['redis-durable'])->toMatchArray(['connection' => 'durable', 'lock_connection' => 'default'])
            ->and($cache['durable'])->toBe('redis-durable')
            ->and($cache['limiter'])->toBe('redis-durable');

        // without Redis (tests, a database cache) everything stays on the default store
        expect(configUnder('cache.php', ['CACHE_STORE' => 'array']))->toMatchArray(['durable' => null, 'limiter' => null]);
    });
});

describe('with two instances', function (): void {
    beforeEach(function (): void {
        // The cache instance: the one REDIS_CACHE_* name when it is another server, a second redis-server on
        // TEST_REDIS_CACHE_PORT, or else another database number on the queue's server standing in for it.
        $queue = (array) config('database.redis.default');
        $cache = (array) config('database.redis.cache');
        $second = env('TEST_REDIS_CACHE_PORT');
        if ($second !== null) {
            $cache = [...$queue, 'port' => $second, 'database' => '1'];
        } elseif ("{$cache['host']}:{$cache['port']}" === "{$queue['host']}:{$queue['port']}") {
            $cache = [...$queue, 'database' => '9'];
        } // else REDIS_CACHE_* already name a second server (CI's ACL'd pair): use it
        config([
            'database.redis.cache' => $cache,
            'cache.default' => 'redis', 'cache.durable' => 'redis-durable', 'cache.limiter' => 'redis-durable',
            'queue.connections.redis.connection' => 'default',
        ]);
        Redis::purge('cache');
        app('cache')->forgetDriver(['redis', 'redis-durable']);
        // a fresh rate limiter on `cache.limiter`, with the named limiters (`api`…) the providers registered
        $this->limiter = app(CacheRateLimiter::class);
        app()->forgetInstance(CacheRateLimiter::class);
        RateLimiter::clearResolvedInstance(CacheRateLimiter::class);
        $old = $this->limiter;
        (fn () => $this->limiters = (fn (): array => $this->limiters)->call($old))->call(app(CacheRateLimiter::class));
        $this->tag = 'split-'.Str::random(8);
        $this->cachePrefix = (string) config('cache.prefix');
        $this->where = function (string $key): array {
            return array_keys(array_filter([
                'queue' => (bool) Redis::connection('default')->exists($key),
                'durable' => (bool) Redis::connection('durable')->exists($key),
                'cache' => (bool) Redis::connection('cache')->exists($key),
            ]));
        };
    });

    afterEach(function (): void {
        foreach (['default', 'durable', 'cache'] as $c) {
            deleteRedisKeys($c, "*{$this->tag}*");
        }
        app('cache')->forgetDriver(['redis', 'redis-durable']);
        app()->instance(CacheRateLimiter::class, $this->limiter);
        RateLimiter::clearResolvedInstance(CacheRateLimiter::class);
    });

    it('puts the plain cache on the cache instance and nothing else there', function (): void {
        Cache::put("{$this->tag}:plain", 'v', 60);
        expect(($this->where)("{$this->cachePrefix}{$this->tag}:plain"))->toBe(['cache']);

        Durable::store()->put("{$this->tag}:state", 'v', 60);
        expect(($this->where)("{$this->cachePrefix}{$this->tag}:state"))->toBe(['durable']);
    });

    it('takes locks (Cache::lock, unique jobs, onOneServer) on the queue instance', function (): void {
        $lock = Cache::lock("{$this->tag}:lock", 30);
        expect($lock->get())->toBeTrue()
            ->and(($this->where)("{$this->cachePrefix}{$this->tag}:lock"))->toBe(['queue']);

        // a cache flush (or eviction) never frees a lock someone holds
        evictTheCache();
        expect(Cache::lock("{$this->tag}:lock", 30)->get())->toBeFalse();
        $lock->release();
    });

    it('keeps unique-job locks and scheduler mutexes (onOneServer, withoutOverlapping) on the queue instance', function (): void {
        $job = new SplitUniqueJob($this->tag);
        expect((new UniqueLock(app(CacheRepository::class)))->acquire($job))->toBeTrue()
            ->and(($this->where)($this->cachePrefix.UniqueLock::getKey($job)))->toBe(['queue']);

        $event = app(Schedule::class)->command("inspire {$this->tag}")->onOneServer()->withoutOverlapping();
        $at = now();
        expect(app(CacheSchedulingMutex::class)->create($event, $at))->toBeTrue()
            ->and(app(CacheEventMutex::class)->create($event))->toBeTrue()
            ->and(($this->where)($this->cachePrefix.$event->mutexName().$at->format('Hi')))->toBe(['queue'])
            ->and(($this->where)($this->cachePrefix.$event->mutexName()))->toBe(['queue']);
        Redis::connection('default')->del($this->cachePrefix.$event->mutexName().$at->format('Hi'), $this->cachePrefix.$event->mutexName());
    });

    it('pushes jobs to the queue instance', function (): void {
        Queue::connection('redis')->pushRaw('{"uuid":"x","job":"x","data":{}}', $this->tag);
        expect(($this->where)("queues:{$this->tag}"))->toBe(['queue']);
    });

    it('keeps sessions on the queue instance', function (): void {
        config(['session.driver' => 'redis']);
        $session = (new SessionManager(app()))->driver('redis');
        $session->setId(str_pad($this->tag, 40, 'x'));
        $session->put('a', 'b');
        $session->save();

        expect(($this->where)($this->cachePrefix.$session->getId()))->toBe(['queue']);
    });

    it('counts rate limits on the queue instance and they survive a cache flush', function (): void {
        RateLimiter::hit("{$this->tag}:rl", 60);
        evictTheCache();

        expect((int) RateLimiter::attempts("{$this->tag}:rl"))->toBe(1)
            ->and(($this->where)("{$this->cachePrefix}{$this->tag}:rl"))->toBe(['durable']);
    });

    it('stores idempotency responses on the queue instance: a cache flush never lets a retry write twice', function (): void {
        $calls = 0;
        Route::middleware('api')->post('/v1/_split_probe', function () use (&$calls) {
            $calls++;

            return response()->json(['call' => $calls], 201);
        });
        $user = User::factory()->create();
        $token = $user->createToken('t')->plainTextToken;

        $this->withToken($token)->withHeader(Idempotency::HEADER, $this->tag)->postJson('/v1/_split_probe')->assertCreated();
        evictTheCache();
        $this->withToken($token)->withHeader(Idempotency::HEADER, $this->tag)->postJson('/v1/_split_probe')
            ->assertCreated()->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

        expect($calls)->toBe(1);
        $slot = 'idempotency:'.hash('sha256', implode('|', ["user:{$user->id}", '-', 'POST', 'v1/_split_probe', $this->tag]));
        expect(($this->where)($this->cachePrefix.$slot))->toBe(['durable']);
        Redis::connection('durable')->del($this->cachePrefix.$slot);
    });
});
