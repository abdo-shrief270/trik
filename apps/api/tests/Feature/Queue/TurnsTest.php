<?php

declare(strict_types=1);

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\TurnLapsing;
use App\Support\Queue\Turns;
use App\Support\Queue\WaitsItsTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/** Writes its name down; `$does` runs first (a failure, a job of its own). */
class LineJob implements InOrder, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use WaitsItsTurn;

    /** Before every line's name: what a test that failed left in Redis must not hold up the next run. */
    public static string $shop = '';

    /** @var list<string> */
    public static array $ran = [];

    /** @var array<string, Closure(self): mixed> */
    public static array $does = [];

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(public string $name, public ?string $line = 'mona', public bool $nested = false) {}

    public function turn(): ?Turn
    {
        return $this->nested ? app(Turns::class)->behindCurrent() : ($this->line === null ? null : new Turn(self::$shop.$this->line, $this->name, 60));
    }

    public function handle(): void
    {
        (self::$does[$this->name] ?? static fn (): null => null)($this);
        self::$ran[] = $this->name.($this->attempts() > 1 ? '('.$this->attempts().')' : '');
    }
}

final class SecretLineJob extends LineJob implements ShouldBeEncrypted {}

beforeEach(function (): void {
    LineJob::$shop = useRedisQueue().':';
    LineJob::$ran = [];
    LineJob::$does = [];
});

it('does not run the second in a line before the first, and goes on with everything else meanwhile', function (): void {
    foreach (['1', '2', '3'] as $n) {
        LineJob::dispatch($n);
    }
    LineJob::dispatch('other', 'omar');
    LineJob::dispatch('free', null);

    $first = queueTake(); // worker A takes 1 and hasn't started yet
    queueWork();          // worker B gets everything else
    expect(LineJob::$ran)->toBe(['other', 'free']);

    LineJob::dispatch('later', null);
    queueRun($first);       // A is done: 2 comes back at the head of the queue, before what was queued since
    queueWork();
    expect(LineJob::$ran)->toBe(['other', 'free', '1', '2', '3', 'later']); // no attempt was spent on waiting
});

it('lets the ones behind go as soon as a job fails for good', function (): void {
    LineJob::$does['1'] = fn (LineJob $j) => $j->fail(new RuntimeException('no'));
    LineJob::dispatch('1');
    LineJob::dispatch('2');
    $first = queueTake();
    queueWork();
    queueRun($first);
    LineJob::$ran = [];
    queueWork();
    expect(LineJob::$ran)->toBe(['2']);
});

it('waits for the retry of a failing job, and passes over it when its hold is used up', function (): void {
    Event::fake([TurnLapsing::class]);
    LineJob::$does['1'] = fn (LineJob $j) => $j->attempts() < 3 ? throw new RuntimeException('not yet') : null;
    LineJob::dispatch('1');
    LineJob::dispatch('2');
    queueWork();
    expect(LineJob::$ran)->toBe([]);
    $this->travel(6)->seconds();
    queueWork(); // the second try fails too, the third comes 30 seconds later
    $this->travel(31)->seconds();
    queueWork();
    expect(LineJob::$ran)->toBe(['1(3)', '2']);
    Event::assertNotDispatched(TurnLapsing::class);

    // one that would only try again after the hold: the line goes on without it
    LineJob::$ran = [];
    LineJob::$does['3'] = fn (LineJob $j) => $j->attempts() < 2 ? $j->release(300) : null;
    LineJob::dispatch('3');
    LineJob::dispatch('4');
    queueWork();
    $this->travel(50)->seconds();
    queueWork();
    expect(LineJob::$ran)->toBe(['3']); // it ran and asked to come back
    $this->travel(12)->seconds();
    queueWork();
    expect(LineJob::$ran)->toBe(['3', '4']);
    Event::assertDispatched(TurnLapsing::class, fn (TurnLapsing $e): bool => str_starts_with($e->place, '3.'));
    $this->travel(300)->seconds();
    queueWork(); // it still gets its own retry, out of the line
    expect(LineJob::$ran)->toBe(['3', '4', '3(2)']);
});

it('goes on after a worker was killed in the middle of a job', function (): void {
    LineJob::dispatch('1');
    LineJob::dispatch('2');
    $turns = app(Turns::class);
    $killed = queueTake();
    expect($turns->enter($killed, $turns->of($killed)))->toBeTrue(); // running, and never heard of again
    queueWork();
    $this->travel(61)->seconds();
    queueWork();
    expect(LineJob::$ran)->toBe([]); // it may still be running: a worker stops a job after 60 seconds
    $this->travel(16)->seconds();
    queueWork();
    expect(LineJob::$ran)->toBe(['2']);
});

it('puts what a job queues for its own line right behind it, before the next message', function (): void {
    LineJob::$does['1'] = function (): void {
        DB::transaction(function (): void {
            LineJob::dispatch('1a', nested: true)->afterCommit();
            LineJob::dispatch('1b', nested: true)->afterCommit();
        });
    };
    LineJob::dispatch('1');
    LineJob::dispatch('2');
    queueWork();
    expect(LineJob::$ran)->toBe(['1', '1a', '1b', '2']);

    LineJob::dispatch('loose', nested: true); // queued outside any line: no order
    queueWork();
    expect(LineJob::$ran)->toContain('loose');
});

it('keeps a batch\'s jobs back until all of them are queued, then runs them in order', function (): void {
    $turns = app(Turns::class);
    $place = new Turn(LineJob::$shop.'mona', '1');
    expect($turns->reserve($place, 'batch'))->toBeTrue();
    LineJob::dispatch('2');
    queueWork(); // another worker is faster than the batch
    LineJob::dispatch('1');
    queueWork();
    expect(LineJob::$ran)->toBe([]);

    $turns->release($place, 'batch');
    queueWork();
    expect(LineJob::$ran)->toBe(['1', '2']);
});

it('lets a line go on at once when the next worker gives up the places a killed one kept', function (): void {
    $turns = app(Turns::class);
    $turns->reserve(new Turn(LineJob::$shop.'mona', '1'), 'batch');
    $turns->reserve(new Turn(LineJob::$shop.'omar', '1'), 'another batch');
    LineJob::dispatch('2');
    LineJob::dispatch('3', 'omar');
    queueWork();
    expect(LineJob::$ran)->toBe([]);

    $turns->releaseGroup('batch');
    queueWork();
    expect(LineJob::$ran)->toBe(['2']);
    $turns->releaseGroup('batch'); // nothing left
    $turns->release(new Turn(LineJob::$shop.'omar', '1'), 'another batch');
    queueWork();
    expect(LineJob::$ran)->toBe(['2', '3']);
});

it('keeps the order of encrypted jobs, and runs a job whose place is not known', function (): void {
    SecretLineJob::dispatch('1');
    SecretLineJob::dispatch('2');
    $first = queueTake();
    expect($first->getRawBody())->not->toContain('LineJob\\"');
    queueWork();
    queueRun($first);
    queueWork();
    expect(LineJob::$ran)->toBe(['1', '2']);

    // retried by hand: the payload as it was, and no place in the line
    Queue::connection('redis')->pushRaw($first->getRawBody());
    LineJob::dispatch('3');
    queueWork();
    expect(LineJob::$ran)->toBe(['1', '2', '1', '3']);
});

it('leaves nothing behind in Redis once a line is empty', function (): void {
    foreach (range(1, 5) as $n) {
        LineJob::dispatch((string) $n, 'cleanup');
    }
    $first = queueTake();
    queueWork();
    queueRun($first);
    queueWork();
    $redis = Queue::connection('redis')->getConnection();
    expect(LineJob::$ran)->toBe(['1', '2', '3', '4', '5'])
        ->and((int) $redis->exists('turns:'.LineJob::$shop.'cleanup'))->toBe(0)
        ->and((int) $redis->exists('turns:'.LineJob::$shop.'cleanup:state'))->toBe(0);
    $this->travel(61)->seconds();
    queueWork(); // the watch finds nobody waiting and ends
    expect(Queue::connection('redis')->size())->toBe(0);
});
