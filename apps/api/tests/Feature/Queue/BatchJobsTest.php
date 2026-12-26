<?php

declare(strict_types=1);

use App\Support\Queue\BatchJobs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

/** Something a batch set off: `$name` says which listener wanted it. */
final class Wanted implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(public string $name) {}

    public function uniqueId(): string
    {
        return config('queue.connections.redis.queue').$this->name;
    }
}

final class Happened
{
    public function __construct(public string $what) {}
}

beforeEach(function (): void {
    useRedisQueue();
    $this->batch = app(BatchJobs::class);
    $this->names = fn (array $jobs): array => array_map(fn (array $j): string => unserialize(json_decode($j['payload'], true)['data']['command'])->name, $jobs);
});

it('writes down what is queued, and what follows from it, instead of queueing it', function (): void {
    Event::listen(Happened::class, fn (Happened $e) => Wanted::dispatch("after {$e->what}"));
    Event::listen(Happened::class, function (Happened $e): void {
        if ($e->what === 'one') {
            $this->batch->afterwards(new Happened('two'));
        }
    });
    $jobs = DB::transaction(fn (): array => $this->batch->record(function (): void {
        $this->batch->afterwards(new Happened('one'));
        Wanted::dispatch('at once')->afterCommit();
        $this->batch->afterwards(fn () => Wanted::dispatch('a closure'));
    }));
    expect(($this->names)($jobs))->toBe(['at once', 'after one', 'a closure', 'after two'])
        ->and(Queue::connection('redis')->size())->toBe(0)
        ->and($this->batch->recording())->toBeFalse();
    Wanted::dispatch('not in a batch');
    expect(Queue::connection('redis')->size())->toBe(1);
});

it('loses only what a listener that fails wanted: its changes and its jobs, not the others\'', function (): void {
    Exceptions::fake();
    DB::statement('create temporary table noted (what text) on commit drop');
    Event::listen(Happened::class, function (Happened $e): void {
        DB::table('noted')->insert(['what' => "first, {$e->what}"]);
        Wanted::dispatch("first, {$e->what}");
    });
    Event::listen(Happened::class, function (Happened $e): void {
        DB::table('noted')->insert(['what' => 'never']);
        Wanted::dispatch('never');
        if ($e->what === 'bad') {
            DB::select('select 1 / 0'); // PostgreSQL takes no other statement after it
        }
        Wanted::dispatch('second, good');
    });
    Event::listen(Happened::class, fn (Happened $e) => Wanted::dispatch("third, {$e->what}"));

    $jobs = DB::transaction(fn (): array => $this->batch->record(function (): void {
        $this->batch->afterwards(new Happened('bad'));
        $this->batch->afterwards(new Happened('good'));
    }));
    // a unique job wanted twice is there once, and one that was undone can be wanted again
    expect(($this->names)($jobs))->toBe(['first, bad', 'third, bad', 'first, good', 'never', 'second, good', 'third, good'])
        ->and(DB::table('noted')->pluck('what')->all())->toBe(['first, bad', 'first, good', 'never']);
    Exceptions::assertReportedCount(1);
});

it('survives a listener that catches PostgreSQL\'s error and says nothing', function (): void {
    Exceptions::fake();
    Event::listen(Happened::class, function (): void {
        Wanted::dispatch('undone with it');
        rescue(fn () => DB::select('select 1 / 0'), report: false);
    });
    Event::listen(Happened::class, fn () => Wanted::dispatch('the other'));
    $jobs = DB::transaction(function (): array {
        $jobs = $this->batch->record(fn () => $this->batch->afterwards(new Happened('x')));
        DB::select('select 1'); // the batch can go on

        return $jobs;
    });
    expect(($this->names)($jobs))->toBe(['the other']);
    Exceptions::assertReportedCount(1);
});

it('fails as a whole, and reports nothing by itself, when the connection is gone', function (): void {
    Exceptions::fake();
    config(['database.connections.batch' => config('database.connections.'.DB::getDefaultConnection())]);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('batch'); // not the test's own transaction
    Event::listen(Happened::class, function (): void {
        $pid = DB::scalar('select pg_backend_pid()');
        DB::connection('owner')->select('select pg_terminate_backend(?)', [$pid]);
        usleep(200_000);
        DB::select('select 1');
    });
    try {
        expect(fn () => DB::transaction(fn (): array => $this->batch->record(function (): void {
            foreach (range(1, 3) as $_) {
                $this->batch->afterwards(new Happened('x'));
            }
        })))->toThrow(Exception::class);
        Exceptions::assertNothingReported();
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('batch');
    }
});

it('keeps nothing of work that fails', function (): void {
    expect(fn () => DB::transaction(fn () => $this->batch->record(function (): void {
        Wanted::dispatch('undone');
        throw new RuntimeException('no');
    })))->toThrow(RuntimeException::class, 'no');
    expect($this->batch->recording())->toBeFalse()
        ->and(($this->names)(DB::transaction(fn (): array => $this->batch->record(fn () => Wanted::dispatch('undone')))))->toBe(['undone']); // its unique lock went with it
});

it('waits for the commit outside a batch, as ever', function (): void {
    $seen = [];
    Event::listen(Happened::class, function (Happened $e) use (&$seen): void {
        $seen[] = $e->what;
    });
    DB::transaction(function () use (&$seen): void {
        $this->batch->afterwards(new Happened('x'));
        expect($seen)->toBe([]);
    });
    expect($seen)->toBe(['x']);
});
