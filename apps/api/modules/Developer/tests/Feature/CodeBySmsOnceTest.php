<?php

declare(strict_types=1);

use App\Support\Messaging\SmsNotTaken;
use App\Support\Messaging\SmsSender;
use App\Support\Queue\StoredJobs;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once dirname(__DIR__).'/DeveloperHelpers.php';

/* A one-time code by SMS goes to the gateway once, whatever happens to its worker, and isn't lost before it. */
beforeEach(function (): void {
    devSetUp();
    $this->owner = ownerWithWorkspace('Nile Gadgets');
    $this->ws = $this->owner['workspace'];
    [, $this->key] = devKey($this->owner, ['otp:write']);
    useRedisQueue();
    config(['developer.queue' => config('queue.connections.redis.queue')]);
    // what happens at the gateway, once the code is there
    $this->gateway = new class implements SmsSender
    {
        /** @var list<string> */
        public array $taken = [];

        /** @var list<Closure> */
        public array $then = [];

        public function send(string $phoneDigits, string $text): string
        {
            $then = array_shift($this->then) ?? fn (): string => 'taken';
            if ($then() === 'taken') {
                $this->taken[] = $text;
            }

            return 'sms';
        }

        public function name(): string
        {
            return 'test';
        }

        public function usable(): bool
        {
            return true;
        }
    };
    app()->instance(SmsSender::class, $this->gateway);
    $this->ask = fn (): string => (string) devApi($this->key, 'POST', 'otp', ['to' => '+201012345678', 'channel' => 'sms'], ['Idempotency-Key' => (string) Str::uuid()])->assertAccepted()->json('data.id');
});

it('never goes out twice when its worker is killed right after the gateway\'s answer', function (): void {
    ($this->ask)();
    $killed = queueTake();
    $payload = (string) $killed->getRawBody();
    queueRun($killed);
    Queue::connection('redis')->pushRaw($payload, config('queue.connections.redis.queue')); // it comes back
    expect(queueWork())->toBe(1)->and($this->gateway->taken)->toHaveCount(1);
});

it('isn\'t sent again when the gateway gives no clear answer, and is when it surely wasn\'t taken', function (): void {
    $this->gateway->then = [fn () => throw new SmsNotTaken('refused'), function (): string {
        $this->gateway->taken[] = 'maybe';

        throw new RuntimeException('no answer');
    }];
    ($this->ask)();
    queueWork();
    expect($this->gateway->taken)->toBe([]);
    $this->travel(6)->seconds();
    queueWork();
    expect($this->gateway->taken)->toBe(['maybe']);
    $this->travel(60)->seconds();
    queueWork();
    expect($this->gateway->taken)->toBe(['maybe']);
});

it('isn\'t sent after its life', function (): void {
    ($this->ask)();
    $this->travel(601)->seconds();
    queueWork();
    expect($this->gateway->taken)->toBe([]);
});

it('is kept with its row, encrypted, when the process dies before the queue has it', function (): void {
    $dying = true;
    DB::listen(function (QueryExecuted $q) use (&$dying): void {
        if ($dying && str_contains($q->sql, 'insert into "developer_otp_codes"')) {
            $dying = false;
            DB::afterCommit(fn () => throw new RuntimeException('killed'));
        }
    });
    devApi($this->key, 'POST', 'otp', ['to' => '+201012345678', 'channel' => 'sms'], ['Idempotency-Key' => (string) Str::uuid()]);
    expect(queueWork())->toBe(0);
    $row = inWs($this->ws, fn () => DB::table('queue_stored_jobs')->first());
    inWs($this->ws, function (): void {
        DB::table('queue_stored_jobs')->update(['created_at' => DB::raw("now() - interval '11 seconds'")]);
        app(StoredJobs::class)->queueLeft();
    });
    queueWork();
    expect($this->gateway->taken)->toHaveCount(1);
    preg_match('/\d{6}/', $this->gateway->taken[0], $code);
    expect($row->jobs)->not->toContain($code[0]);
});
