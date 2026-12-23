<?php

declare(strict_types=1);

use App\Support\Cache\WindowCounter;
use App\Support\Http\KeyIdempotency;
use App\Support\Http\RequestFingerprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * Review follow-ups of the idempotency layer: a multipart body is fingerprinted by its fields and files (PHP keeps no
 * raw body for multipart, so getContent() is empty and every upload looked the same to KeyIdempotency), and the budget
 * counters can't be left without a TTL at a window's edge (WindowCounter: INCRBY + EXPIRE in one Lua script).
 */

function multipartRequest(array $fields, array $files): Request
{
    return Request::create('/v1/_upload', 'POST', $fields, [], $files, ['CONTENT_TYPE' => 'multipart/form-data; boundary='.Str::random(16)]);
}

it('fingerprints a multipart body by its fields and its files, not its (empty) raw body', function (): void {
    $a = fn (): UploadedFile => UploadedFile::fake()->createWithContent('invoice.pdf', 'first file');
    $base = RequestFingerprint::of(multipartRequest(['note' => 'hi'], ['file' => $a()]));

    expect(multipartRequest(['note' => 'hi'], ['file' => $a()])->getContent())->toBe('')
        // the same fields and file on a retry (a new boundary): the same fingerprint
        ->and(RequestFingerprint::of(multipartRequest(['note' => 'hi'], ['file' => $a()])))->toBe($base)
        // another field value, another file content, name or field: different
        ->and(RequestFingerprint::of(multipartRequest(['note' => 'bye'], ['file' => $a()])))->not->toBe($base)
        ->and(RequestFingerprint::of(multipartRequest(['note' => 'hi'], ['file' => UploadedFile::fake()->createWithContent('invoice.pdf', 'other file')])))->not->toBe($base)
        ->and(RequestFingerprint::of(multipartRequest(['note' => 'hi'], ['file' => UploadedFile::fake()->createWithContent('receipt.pdf', 'first file')])))->not->toBe($base)
        ->and(RequestFingerprint::of(multipartRequest(['note' => 'hi'], ['attachment' => $a()])))->not->toBe($base)
        ->and(RequestFingerprint::of(multipartRequest(['note' => 'hi'], [])))->not->toBe($base);

    // a JSON body is still its raw bytes
    $json = Request::create('/v1/_x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"a":1}');
    expect(RequestFingerprint::of($json))->toBe(hash('sha256', '{"a":1}'));
});

it('fingerprints fields and file names that are not UTF-8 (a client\'s mistake is never a 500)', function (): void {
    $file = fn (string $name): array => ['file' => UploadedFile::fake()->createWithContent($name, 'x')];
    $one = RequestFingerprint::of(multipartRequest(['note' => "caf\xE9"], $file("\xE9.pdf")));

    expect(RequestFingerprint::of(multipartRequest(['note' => "caf\xE9"], $file("\xE9.pdf"))))->toBe($one)
        ->and(RequestFingerprint::of(multipartRequest(['note' => "caf\xE8"], $file("\xE9.pdf"))))->not->toBe($one)
        ->and(RequestFingerprint::of(multipartRequest(['note' => "caf\xE9"], $file("\xE8.pdf"))))->not->toBe($one);
});

it('refuses a reused API-key Idempotency-Key with another multipart body', function (): void {
    config(['trik.idempotency.budget.workspace_bytes_per_window' => 0]);
    $calls = 0;
    // a plain closure, not an arrow function: arrow functions capture $calls by value
    Route::post('/v1/_key_upload', function (Request $request) use (&$calls) {
        return app(KeyIdempotency::class)->run($request, 'test:key-idem:', 'scope-1', 'test', function () use (&$calls) {
            $calls++;

            return response()->json(['call' => $calls], 201);
        });
    });
    $post = fn (string $content) => $this->withHeaders(['Idempotency-Key' => 'upload-1', 'Accept' => 'application/json'])
        ->post('/v1/_key_upload', ['note' => 'hi', 'file' => UploadedFile::fake()->createWithContent('a.csv', $content)]);

    $post('one')->assertCreated()->assertJsonPath('call', 1);
    $post('one')->assertCreated()->assertJsonPath('call', 1); // replayed
    $post('two')->assertUnprocessable()->assertJsonPath('code', 'idempotency-key-reused');
    expect($calls)->toBe(1);
});

it('counts in a window and always leaves the counter with a TTL (array store)', function (): void {
    $store = Cache::store('array');
    expect(WindowCounter::add($store, 'wc:a', 5, 60))->toBe(5)
        ->and(WindowCounter::add($store, 'wc:a', 7, 60))->toBe(12)
        ->and(WindowCounter::add($store, 'wc:a', -2, 60))->toBe(10);
});

describe('on Redis', function (): void {
    beforeEach(function (): void {
        config(['cache.durable' => 'redis-durable']);
        app('cache')->forgetDriver(['redis-durable']);
        $this->key = 'window-counter-test:'.Str::random(10);
        $this->redisKey = config('cache.prefix').$this->key;
    });

    afterEach(function (): void {
        Redis::connection('durable')->del($this->redisKey);
        app('cache')->forgetDriver(['redis-durable']);
    });

    it('sets the TTL with the first increment, atomically', function (): void {
        $store = Cache::store('redis-durable');
        expect(WindowCounter::add($store, $this->key, 512, 120))->toBe(512)
            ->and(WindowCounter::add($store, $this->key, 100, 120))->toBe(612)
            ->and((int) $store->get($this->key))->toBe(612);
        $ttl = (int) Redis::connection('durable')->ttl($this->redisKey);
        expect($ttl)->toBeGreaterThan(0)->toBeLessThanOrEqual(120);
    });

    it('gives a TTL back to a counter left without one (a key re-created at the window\'s edge)', function (): void {
        // what add() + increment() could leave: the key expired between the two and INCRBY created it again, TTL-less
        Redis::connection('durable')->set($this->redisKey, 40);
        expect((int) Redis::connection('durable')->ttl($this->redisKey))->toBe(-1);

        expect(WindowCounter::add(Cache::store('redis-durable'), $this->key, 2, 90))->toBe(42);
        $ttl = (int) Redis::connection('durable')->ttl($this->redisKey);
        expect($ttl)->toBeGreaterThan(0)->toBeLessThanOrEqual(90);

        // giving bytes back keeps the TTL it has (does not extend the window)
        WindowCounter::add(Cache::store('redis-durable'), $this->key, -2, 3600);
        expect((int) Redis::connection('durable')->ttl($this->redisKey))->toBeLessThanOrEqual(90);
    });
});
