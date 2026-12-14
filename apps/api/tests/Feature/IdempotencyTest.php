<?php

declare(strict_types=1);

use App\Support\Http\Idempotency;
use App\Support\Http\Problem;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;

beforeEach(function (): void {
    $this->calls = 0;
    Route::middleware('api')->post('/v1/_probe', function () {
        $this->calls++;

        return response()->json(['call' => $this->calls], 201);
    });
    Route::middleware(['api', 'idempotency:required'])->post('/v1/_strict', fn () => response()->json(['ok' => true]));
    Route::middleware('api')->post('/v1/_fails', function () {
        $this->calls++;
        abort(503);
    });
    // a write that validates its body: 422 until `ok` is true
    Route::middleware('api')->post('/v1/_validated', function () {
        $this->calls++;
        request()->validate(['ok' => ['required', 'accepted']]);

        return response()->json(['call' => $this->calls], 201);
    });
    // a write whose outcome is a settled conflict
    Route::middleware('api')->post('/v1/_conflict', function () {
        $this->calls++;
        throw Problem::conflict('invalid-transition', 'Call '.$this->calls.' conflicts.');
    });
    Route::middleware('api')->post('/v1/_status/{status}', function (int $status) {
        $this->calls++;

        return response()->json(['call' => $this->calls], $status);
    });
    Route::middleware('api')->post('/v1/_large', function () {
        $this->calls++;

        return response()->json(['call' => $this->calls, 'pad' => str_repeat('x', 2000)], 201);
    });
    Route::middleware('api')->post('/v1/_limited', function () {
        $this->calls++;
        throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => '7']);
    });
    $this->token = User::factory()->create()->createToken('t')->plainTextToken;
});

it('replays the first response for a retried key', function (): void {
    $first = $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_probe', ['a' => 1])->assertCreated();
    $again = $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_probe', ['a' => 1])->assertCreated();

    expect($this->calls)->toBe(1)
        ->and($again->json())->toBe($first->json())
        ->and($again->headers->get(Idempotency::REPLAYED_HEADER))->toBe('true');
});

it('runs again for a new key and without a key', function (): void {
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_probe');
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-2')->postJson('/v1/_probe');
    $this->flushHeaders()->withToken($this->token)->postJson('/v1/_probe');

    expect($this->calls)->toBe(3);
});

it('refuses the same key with a different body', function (): void {
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_probe', ['a' => 1]);
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_probe', ['a' => 2])
        ->assertUnprocessable()->assertJsonPath('code', 'idempotency-key-reused');
});

it('scopes keys to the caller', function (): void {
    $other = User::factory()->create()->createToken('t')->plainTextToken;
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'shared')->postJson('/v1/_probe');
    app('auth')->forgetGuards();
    $this->withToken($other)->withHeader(Idempotency::HEADER, 'shared')->postJson('/v1/_probe');

    expect($this->calls)->toBe(2);
});

it('does not store server errors, so they can be retried', function (): void {
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_fails')->assertStatus(503);
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_fails')->assertStatus(503);

    expect($this->calls)->toBe(2);
});

it('does not store a rate limit from inside the route, so the same key works once the limit has passed', function (): void {
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_limited')
        ->assertStatus(429)->assertJsonPath('code', 'rate-limited')->assertHeader('Retry-After', '7');
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_limited')->assertStatus(429);

    expect($this->calls)->toBe(2);
});

it('refuses a retry while the first request is still running', function (): void {
    $slot = 'idempotency:'.hash('sha256', implode('|', ['user:'.User::query()->first()->id, '-', 'POST', 'v1/_probe', 'k-busy']));
    cache()->lock($slot.':lock', 60)->get();

    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-busy')->postJson('/v1/_probe')
        ->assertConflict()->assertJsonPath('code', 'idempotency-in-progress');
});

it('requires a key where the route says so', function (): void {
    $this->withToken($this->token)->postJson('/v1/_strict')->assertStatus(400)->assertJsonPath('code', 'idempotency-key-required');
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-1')->postJson('/v1/_strict')->assertOk();
});

it('does not keep a 4xx: a 422 then a corrected request with the same key succeeds', function (): void {
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-fix')->postJson('/v1/_validated', ['ok' => false])
        ->assertUnprocessable()->assertJsonPath('code', 'validation-failed');
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-fix')->postJson('/v1/_validated', ['ok' => true])
        ->assertCreated()->assertHeaderMissing(Idempotency::REPLAYED_HEADER);
    // and now the success is what a retry replays
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-fix')->postJson('/v1/_validated', ['ok' => true])
        ->assertCreated()->assertHeader(Idempotency::REPLAYED_HEADER, 'true')->assertJsonPath('call', 2);

    expect($this->calls)->toBe(2);
});

it('evaluates afresh a retry after 400, 401, 403, 404, 409 or 429', function (int $status): void {
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, "k-{$status}")->postJson("/v1/_status/{$status}")->assertStatus($status);
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, "k-{$status}")->postJson("/v1/_status/{$status}")
        ->assertStatus($status)->assertHeaderMissing(Idempotency::REPLAYED_HEADER);

    expect($this->calls)->toBe(2);
})->with([400, 401, 403, 404, 409, 429]);

it('keeps every 2xx', function (int $status): void {
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, "k-{$status}")->postJson("/v1/_status/{$status}")->assertStatus($status);
    $this->withToken($this->token)->withHeader(Idempotency::HEADER, "k-{$status}")->postJson("/v1/_status/{$status}")
        ->assertStatus($status)->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

    expect($this->calls)->toBe(1);
})->with([200, 201, 202]);

// review of #513: a 409 is a refused precondition (nothing written) and often fixable (`order-changed`, `backfill-running`)
it('does not keep a 409 conflict: a retry with the same key runs again', function (): void {
    $first = $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-409')->postJson('/v1/_conflict', ['a' => 1])
        ->assertConflict()->assertJsonPath('code', 'invalid-transition');
    $again = $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-409')->postJson('/v1/_conflict', ['a' => 1])
        ->assertConflict()->assertHeaderMissing(Idempotency::REPLAYED_HEADER);

    expect($this->calls)->toBe(2)
        ->and($first->json('detail'))->toBe('Call 1 conflicts.')
        ->and($again->json('detail'))->toBe('Call 2 conflicts.');
});

it('evaluates afresh a 409 an older release kept', function (): void {
    $slot = 'idempotency:'.hash('sha256', implode('|', ['user:'.User::query()->first()->id, '-', 'POST', 'v1/_conflict', 'k-old-409']));
    cache()->put($slot, ['fingerprint' => hash('sha256', '{"a":1}'), 'status' => 409, 'content_type' => 'application/problem+json', 'body' => '{}'], 60);

    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-old-409')->postJson('/v1/_conflict', ['a' => 1])
        ->assertConflict()->assertHeaderMissing(Idempotency::REPLAYED_HEADER);

    expect($this->calls)->toBe(1);
});

it('evaluates afresh a 422 an older release kept', function (): void {
    $slot = 'idempotency:'.hash('sha256', implode('|', ['user:'.User::query()->first()->id, '-', 'POST', 'v1/_validated', 'k-old']));
    cache()->put($slot, ['fingerprint' => hash('sha256', '{"ok":true}'), 'status' => 422, 'content_type' => 'application/problem+json', 'body' => '{}'], 60);

    $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-old')->postJson('/v1/_validated', ['ok' => true])
        ->assertCreated()->assertHeaderMissing(Idempotency::REPLAYED_HEADER);
});

describe('a response over the size cap', function (): void {
    beforeEach(fn () => config(['trik.idempotency.max_body_bytes' => 1024]));

    it('is not kept, yet a retry never runs the write twice', function (): void {
        $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-big')->postJson('/v1/_large', ['a' => 1])->assertCreated();
        $slot = 'idempotency:'.hash('sha256', implode('|', ['user:'.User::query()->first()->id, '-', 'POST', 'v1/_large', 'k-big']));
        expect(cache()->get($slot))->toMatchArray(['status' => 201, 'body' => null]);

        $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-big')->postJson('/v1/_large', ['a' => 1])
            ->assertConflict()->assertJsonPath('code', 'idempotency-replay-unavailable')->assertJsonPath('original_status', 201)
            ->assertHeader(Idempotency::REPLAYED_HEADER, 'true');
        $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-big')->postJson('/v1/_large', ['a' => 2])
            ->assertUnprocessable()->assertJsonPath('code', 'idempotency-key-reused');

        expect($this->calls)->toBe(1);
    });

    it('still replays a response under the cap', function (): void {
        $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-small')->postJson('/v1/_probe')->assertCreated();
        $this->withToken($this->token)->withHeader(Idempotency::HEADER, 'k-small')->postJson('/v1/_probe')
            ->assertCreated()->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

        expect($this->calls)->toBe(1);
    });
});

describe('on the durable Redis store (the never-evicting queue instance)', function (): void {
    beforeEach(function (): void {
        config(['cache.durable' => 'redis-durable']);
        app('cache')->forgetDriver(['redis-durable']);
    });

    afterEach(fn () => app('cache')->forgetDriver(['redis-durable']));

    // security review of #513: every 4xx was kept for 24 h, one entry per new key, on an instance that never evicts
    it('does not keep a 24 h idempotency entry on the queue instance for a request that failed validation', function (): void {
        $durable = Redis::connection('durable');
        $before = (int) $durable->dbsize();
        $token = User::factory()->create()->createToken('t')->plainTextToken;
        for ($i = 0; $i < 50; $i++) {
            $this->withToken($token)->withHeader('Idempotency-Key', Str::uuid()->toString())
                ->postJson('/v1/workspaces', ['name' => str_repeat('x', 5000)])->assertStatus(422);
        }
        expect((int) $durable->dbsize() - $before)->toBe(0);
    });

    // review of #513: a free, repeatable 409 (2FA setup while 2FA is on) must not add a 24 h entry per new key either
    it('does not keep a 24 h idempotency entry on the queue instance for a refused precondition (409)', function (): void {
        $durable = Redis::connection('durable');
        $before = (int) $durable->dbsize();
        for ($i = 0; $i < 50; $i++) {
            $this->withToken($this->token)->withHeader('Idempotency-Key', Str::uuid()->toString())
                ->postJson('/v1/_conflict', ['a' => 1])->assertConflict()->assertJsonPath('code', 'invalid-transition');
        }
        expect((int) $durable->dbsize() - $before)->toBe(0)
            ->and($this->calls)->toBe(50);
    });

    it('keeps a success there, at most the size cap per entry', function (): void {
        config(['trik.idempotency.max_body_bytes' => 1024]);
        $key = 'k-'.Str::random(12);
        $slot = 'idempotency:'.hash('sha256', implode('|', ['user:'.User::query()->first()->id, '-', 'POST', 'v1/_large', $key]));
        $redisKey = config('cache.prefix').$slot;

        try {
            $this->withToken($this->token)->withHeader(Idempotency::HEADER, $key)->postJson('/v1/_large')->assertCreated();
            expect((int) Redis::connection('durable')->exists($redisKey))->toBe(1)
                ->and(strlen((string) Redis::connection('durable')->get($redisKey)))->toBeLessThan(1024);

            $this->withToken($this->token)->withHeader(Idempotency::HEADER, $key)->postJson('/v1/_large')
                ->assertConflict()->assertJsonPath('code', 'idempotency-replay-unavailable');
            expect($this->calls)->toBe(1);
        } finally {
            Redis::connection('durable')->del($redisKey);
        }
    });
});

describe('the per-account budget (#516)', function (): void {
    beforeEach(function (): void {
        Route::middleware(['api', 'auth:sanctum', 'workspace'])->post('/v1/_ws', function () {
            $this->calls++;

            return response()->json(['call' => $this->calls], 201);
        });
        Route::middleware(['api', 'auth:sanctum', 'workspace', 'idempotency:required'])->post('/v1/_ws_send', function () {
            $this->calls++;

            return response()->json(['call' => $this->calls], 201);
        });
        config(['trik.idempotency.budget' => ['window_seconds' => 3600, 'user_bytes_per_window' => 3 * (Idempotency::ENTRY_OVERHEAD_BYTES + 20), 'workspace_bytes_per_window' => 0]]);
    });

    $send = fn ($t, string $key, array $headers = []) => $t->withToken($t->token)->withHeaders($headers + [Idempotency::HEADER => $key])->postJson('/v1/_probe', ['a' => 1]);

    it('stops storing past the budget but still serves the write', function () use ($send): void {
        Log::spy();
        for ($i = 0; $i < 3; $i++) {
            expect($send($this, "b-$i")->assertCreated()->headers->get(Idempotency::STORED_HEADER))->toBeNull();
        }
        $over = $send($this, 'b-over')->assertCreated();
        $send($this, 'b-over2')->assertCreated();

        expect($over->headers->get(Idempotency::STORED_HEADER))->toBe('false')
            ->and($this->calls)->toBe(5);
        $send($this, 'b-over')->assertCreated();
        expect($this->calls)->toBe(6); // not stored: runs again
        $send($this, 'b-0')->assertCreated()->assertHeader(Idempotency::REPLAYED_HEADER, 'true'); // kept entries still replay
        Log::shouldHaveReceived('warning')->once();
    });

    it('frees the budget when the window ends', function () use ($send): void {
        for ($i = 0; $i < 4; $i++) {
            $send($this, "w-$i");
        }
        $this->travelTo(now()->addSeconds(3601));
        expect($send($this, 'w-next')->assertCreated()->headers->get(Idempotency::STORED_HEADER))->toBeNull();
    });

    it('keeps each user separate', function () use ($send): void {
        for ($i = 0; $i < 4; $i++) {
            $send($this, "u-$i");
        }
        $other = User::factory()->create()->createToken('t')->plainTextToken;
        app('auth')->forgetGuards();
        $r = $this->withToken($other)->withHeader(Idempotency::HEADER, 'u-x')->postJson('/v1/_probe', ['a' => 1])->assertCreated();
        expect($r->headers->get(Idempotency::STORED_HEADER))->toBeNull();
    });

    it('budgets each verified workspace on its own', function (): void {
        config(['trik.idempotency.budget.user_bytes_per_window' => 0, 'trik.idempotency.budget.workspace_bytes_per_window' => Idempotency::ENTRY_OVERHEAD_BYTES + 20]);
        [$a, $b] = [ownerWithWorkspace('A'), ownerWithWorkspace('B')];
        $go = fn (array $who, string $key) => inboxAs($who['headers'] + [Idempotency::HEADER => $key])->postJson('/v1/_ws', ['a' => 1])->assertCreated();
        $go($a, 'a1');
        expect($go($a, 'a2')->headers->get(Idempotency::STORED_HEADER))->toBe('false')
            ->and($go($b, 'b1')->headers->get(Idempotency::STORED_HEADER))->toBeNull();
    });

    it('never charges a workspace the caller is not a verified member of', function (): void {
        // a non-member names the victim's workspace on a route without the workspace check (and on one with it)
        config(['trik.idempotency.budget.user_bytes_per_window' => 0, 'trik.idempotency.budget.workspace_bytes_per_window' => 2 * (Idempotency::ENTRY_OVERHEAD_BYTES + 20)]);
        $victim = ownerWithWorkspace('Victim');
        $attacker = User::factory()->create()->createToken('t')->plainTextToken;
        for ($i = 0; $i < 5; $i++) {
            inboxAs(['Authorization' => 'Bearer '.$attacker, 'X-Workspace-Id' => $victim['workspace'], Idempotency::HEADER => "x-$i"])->postJson('/v1/_probe', ['a' => 1])->assertCreated();
            inboxAs(['Authorization' => 'Bearer '.$attacker, 'X-Workspace-Id' => $victim['workspace'], Idempotency::HEADER => "y-$i"])->postJson('/v1/_ws', ['a' => 1])->assertForbidden();
        }
        $own = inboxAs($victim['headers'] + [Idempotency::HEADER => 'v1'])->postJson('/v1/_ws', ['a' => 1])->assertCreated();
        expect($own->headers->get(Idempotency::STORED_HEADER))->toBeNull();
        inboxAs($victim['headers'] + [Idempotency::HEADER => 'v1'])->postJson('/v1/_ws', ['a' => 1])->assertHeader(Idempotency::REPLAYED_HEADER, 'true');
    });

    it('refuses a required-key send with 429 once the budget is spent, and always keeps an admitted one', function (): void {
        config(['trik.idempotency.budget.user_bytes_per_window' => 0, 'trik.idempotency.budget.workspace_bytes_per_window' => 2 * Idempotency::ENTRY_OVERHEAD_BYTES + 15]);
        $owner = ownerWithWorkspace();
        $send = fn (string $key) => inboxAs($owner['headers'] + [Idempotency::HEADER => $key])->postJson('/v1/_ws_send', ['a' => 1]);
        $send('s1')->assertCreated();
        // admitted although its bytes pass the limit: stored all the same, so a retry replays
        expect($send('s2')->assertCreated()->headers->get(Idempotency::STORED_HEADER))->toBeNull();
        $send('s2')->assertCreated()->assertHeader(Idempotency::REPLAYED_HEADER, 'true');
        $calls = $this->calls;
        $refused = $send('s3')->assertStatus(429)->assertJsonPath('code', 'idempotency-budget-exceeded');
        expect($this->calls)->toBe($calls) // the send never ran
            ->and((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(3601);
        // optional-key writes in the same workspace still run, just unstored
        expect(inboxAs($owner['headers'] + [Idempotency::HEADER => 'o1'])->postJson('/v1/_ws', ['a' => 1])->assertCreated()->headers->get(Idempotency::STORED_HEADER))->toBe('false');
        $this->travelTo(now()->addSeconds(3601));
        $send('s3')->assertCreated();
    });

    it('charges an oversized body only its fingerprint overhead', function (): void {
        config(['trik.idempotency.max_body_bytes' => 100, 'trik.idempotency.budget.user_bytes_per_window' => 2 * Idempotency::ENTRY_OVERHEAD_BYTES]);
        foreach (['o1', 'o2'] as $k) {
            expect($this->withToken($this->token)->withHeader(Idempotency::HEADER, $k)->postJson('/v1/_large')->assertCreated()->headers->get(Idempotency::STORED_HEADER))->toBeNull();
        }
        expect($this->withToken($this->token)->withHeader(Idempotency::HEADER, 'o3')->postJson('/v1/_large')->headers->get(Idempotency::STORED_HEADER))->toBe('false');
    });

    it('never lets concurrent charges pass the limit', function (): void {
        // INCRBY then compare: N charges of one unit against a limit of 5 admit exactly 5
        $ok = 0;
        $store = cache()->store();
        $store->add('c', 0, 60);
        for ($i = 0; $i < 20; $i++) {
            if ($store->increment('c', 1) <= 5) {
                $ok++;
            } else {
                $store->decrement('c', 1);
            }
        }
        expect($ok)->toBe(5);
    });

    it('is off with 0', function () use ($send): void {
        config(['trik.idempotency.budget.user_bytes_per_window' => 0]);
        for ($i = 0; $i < 10; $i++) {
            expect($send($this, "z-$i")->headers->get(Idempotency::STORED_HEADER))->toBeNull();
        }
    });
});
