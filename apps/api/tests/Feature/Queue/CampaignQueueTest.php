<?php

declare(strict_types=1);

use App\Support\Queue\CampaignQueue;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/** A campaign's job, or a customer's (no campaign). Writes its name down. */
final class NamedJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** @var list<string> */
    public static array $ran = [];

    public function __construct(public string $name, ?string $campaign = null)
    {
        $this->onQueue($campaign === null ? config('whatsapp.queue') : CampaignQueue::of($campaign));
    }

    public function handle(): void
    {
        self::$ran[] = $this->name;
    }
}

beforeEach(function (): void {
    $this->queue = useRedisQueue();
    // new sellers each time: what a test left in Redis is nobody's here
    [$this->a, $this->b] = [(string) Str::uuid7(), (string) Str::uuid7()];
    NamedJob::$ran = [];
});

/** `$count` jobs of a seller's campaign. */
function campaignJobs(string $seller, string $campaign, int $count): void
{
    app(TenantContext::class)->run($seller, function () use ($campaign, $count): void {
        foreach (range(1, $count) as $_) {
            NamedJob::dispatch($campaign, $campaign);
        }
    });
}

/** Another worker process of `queue:work --queue=<the test's queue>`. */
function campaignWorker(): CampaignQueue
{
    return new CampaignQueue(app('queue'));
}

function campaignTake(CampaignQueue $worker): ?Job
{
    return $worker->next(fn (string $queue, int $index = 0): ?Job => Queue::connection('redis')->pop($queue, $index), test()->queue);
}

/** The last slice is over: who made way in it isn't counted any more. */
function campaignNextSlice(): void
{
    Queue::connection('redis')->getConnection()->del('campaign-queues:way');
}

/** What the next `$jobs` jobs are, each run to its end. @return list<string> */
function campaignRun(CampaignQueue $worker, int $jobs): array
{
    NamedJob::$ran = [];
    while ($jobs-- > 0 && ($job = campaignTake($worker)) !== null) {
        queueRun($job);
    }

    return NamedJob::$ran;
}

it('is served by the workers as they are, behind everything else', function (): void {
    campaignJobs($this->a, 'sale', 3);
    NamedJob::dispatch('customer 1');
    NamedJob::dispatch('customer 2');

    $worker = app('queue.worker')->setName('default'); // queue:work's own name for itself
    foreach (range(1, 5) as $_) {
        $worker->runNextJob('redis', $this->queue, new WorkerOptions(sleep: 0));
    }
    expect(NamedJob::$ran)->toBe(['customer 1', 'customer 2', 'sale', 'sale', 'sale']);
});

it('leaves the campaigns to the workers of the campaigns\' queue: the lab\'s never take one', function (): void {
    campaignJobs($this->a, 'sale', 1);
    expect(campaignWorker()->next(fn (string $queue): ?Job => Queue::connection('redis')->pop($queue), 'lab'))->toBeNull()
        ->and(campaignRun(campaignWorker(), 1))->toBe(['sale']);
});

it('gives sellers turns, whatever the number of their jobs and campaigns', function (): void {
    campaignJobs($this->a, 'big', 8);
    campaignJobs($this->a, 'second', 8);
    campaignJobs($this->b, 'small', 4);

    $ran = campaignRun(campaignWorker(), 8);
    $count = array_count_values($ran);
    expect($count['small'])->toBe(4)->and($count['big'])->toBe(2)->and($count['second'])->toBe(2);
    foreach (range(0, 6) as $i) {
        expect($ran[$i] === 'small')->not->toBe($ran[$i + 1] === 'small'); // one, then the other
    }
    expect(campaignRun(campaignWorker(), 99))->toHaveCount(12); // and nothing is left behind
});

it('gives sellers the same share of two workers, whoever has more campaigns or jobs, and none waits long', function (): void {
    $sellers = ['a' => $this->a, 'b' => $this->b, 'c' => (string) Str::uuid7()];
    foreach (['a1' => 8, 'a2' => 8, 'a3' => 8, 'b1' => 8, 'c1' => 1] as $campaign => $jobs) {
        campaignJobs($sellers[$campaign[0]], $campaign, $jobs);
    }
    $workers = [campaignWorker(), campaignWorker()];
    $running = [];
    $slices = [];
    foreach (range(0, 119) as $i) {
        // both always have one; a run that ends has queued the campaign's next one before, as a drain does
        if (($job = $running[$i % 2] ?? null) !== null) {
            campaignJobs($sellers[$slices[$i - 2][0]], $slices[$i - 2], 1);
            queueRun($job);
        }
        $running[$i % 2] = campaignTake($workers[$i % 2]);
        $slices[$i] = unserialize($running[$i % 2]->payload()['data']['command'])->name;
    }

    $of = array_count_values(array_map(fn (string $c): string => $c[0], $slices));
    $own = array_count_values($slices);
    foreach (['a', 'b', 'c'] as $seller) {
        expect($of[$seller])->toBeGreaterThanOrEqual(37)->toBeLessThanOrEqual(43);
        $turns = array_keys(array_filter($slices, fn (string $c): bool => $c[0] === $seller));
        expect(max(array_map(fn (int $x, int $y): int => $y - $x, array_slice($turns, 0, -1), array_slice($turns, 1))))->toBeLessThanOrEqual(5);
    }
    expect(min($own['a1'], $own['a2'], $own['a3']))->toBeGreaterThanOrEqual(11);
});

it('ends a run after a slice when somebody waits, and not before its time when nobody does', function (): void {
    campaignJobs($this->a, 'sale', 2);
    $worker = campaignWorker();
    expect(campaignTake($worker))->not->toBeNull();
    $just = hrtime(true);
    $slice = $just - (int) (CampaignQueue::SLICE_SECONDS * 1e9);

    expect($worker->turnOver($slice, 30))->toBeFalse() // only its own campaign's second job
        ->and($worker->turnOver($just - 31_000_000_000, 30))->toBeTrue();

    NamedJob::dispatch('customer');
    expect($worker->turnOver($just, 30))->toBeFalse()->and($worker->turnOver($slice, 30))->toBeTrue();
    queueWork(1);
    expect($worker->turnOver($slice, 30))->toBeFalse();

    campaignNextSlice();
    campaignJobs($this->b, 'other', 1);
    expect($worker->turnOver($slice, 30))->toBeTrue()
        ->and(campaignWorker()->turnOver($slice, 30))->toBeFalse(); // outside a worker nobody waits
});

it('has as many runs make way as jobs wait, and one more a slice later', function (): void {
    campaignJobs($this->a, 'sale', 3);
    $workers = [campaignWorker(), campaignWorker(), campaignWorker()];
    array_map(campaignTake(...), $workers);
    $slice = hrtime(true) - 2_000_000_000;
    $asked = fn (): array => array_map(fn (CampaignQueue $w): bool => $w->turnOver($slice, 30), $workers);

    NamedJob::dispatch('customer 1');
    expect($asked())->toBe([true, false, false]);
    NamedJob::dispatch('customer 2');
    expect($asked())->toBe([true, false, false]); // two wait, and two made way
    campaignNextSlice();
    expect($asked())->toBe([true, true, false]);
});

it('counts a job as waiting only once its delay is over', function (): void {
    campaignJobs($this->a, 'sale', 1);
    $worker = campaignWorker();
    campaignTake($worker);
    NamedJob::dispatch('reminder')->delay(60);
    $slice = hrtime(true) - 2_000_000_000;

    expect($worker->turnOver($slice, 30))->toBeFalse();
    $this->travel(61)->seconds();
    expect($worker->turnOver($slice, 30))->toBeTrue();
});

it('still gives campaigns a slice now and then where the other queues are never empty', function (): void {
    campaignJobs($this->a, 'sale', 1);
    foreach (range(1, 4) as $i) {
        NamedJob::dispatch("customer {$i}");
    }
    $worker = campaignWorker();
    expect(campaignRun($worker, 1))->toBe(['customer 1']);
    (new ReflectionProperty($worker, 'looked'))->setValue($worker, hrtime(true) / 1e9 - CampaignQueue::STARVED_SECONDS);
    expect(campaignRun($worker, 2))->toBe(['sale', 'customer 2']);
});

it('fits many short campaign jobs in that slice, and none after it', function (): void {
    campaignJobs($this->a, 'plan a', 2);
    campaignJobs($this->b, 'plan b', 2);
    foreach (range(1, 3) as $i) {
        NamedJob::dispatch("customer {$i}");
    }
    $worker = campaignWorker();
    expect(campaignRun($worker, 1))->toBe(['customer 1']);
    (new ReflectionProperty($worker, 'looked'))->setValue($worker, hrtime(true) / 1e9 - CampaignQueue::STARVED_SECONDS);
    expect(campaignRun($worker, 3))->toEqualCanonicalizing(['plan a', 'plan a', 'plan b']);

    (new ReflectionProperty($worker, 'slice'))->setValue($worker, hrtime(true) / 1e9);
    expect(campaignRun($worker, 3))->toBe(['customer 2', 'customer 3', 'plan b']);
});

it('keeps all workers but one free for the rest while WhatsApp answers slowly', function (): void {
    campaignJobs($this->a, 'sale', 4);
    [$a, $b] = [campaignWorker(), campaignWorker()];
    campaignTake($a);
    $a->answered(1.5);
    expect(campaignTake($b))->not->toBeNull(); // not slow: both send

    $a->answered(15.0);
    expect(campaignTake($a))->not->toBeNull()   // it tells the others as it goes on
        ->and(campaignTake($b))->toBeNull();
    NamedJob::dispatch('customer');
    expect(campaignTake($b)?->payload()['displayName'])->toBe(NamedJob::class)
        ->and(campaignTake($b))->toBeNull()
        ->and(campaignTake($a))->not->toBeNull()
        ->and(campaignTake($a))->toBeNull()     // the last one is done: its turn is over with it
        ->and(app(CampaignQueue::class)->sizes()['pending'])->toBe(0);
    campaignJobs($this->b, 'other', 1);
    expect(campaignTake($b))->not->toBeNull();
});

it('forgets a campaign\'s queue once it is empty, and never one whose job runs or waits for a retry', function (): void {
    $known = fn (): int => (int) Queue::connection('redis')->getConnection()->zcard('campaign-queues');
    campaignJobs($this->a, 'sale', 1);
    $worker = campaignWorker();
    $job = campaignTake($worker);
    campaignTake($worker);
    expect($known())->toBe(1);
    $job->release(30);
    expect(campaignTake($worker))->toBeNull()->and($known())->toBe(1)->and($worker->sizes())->toBe(['pending' => 0, 'delayed' => 1, 'reserved' => 0]);

    $this->travel(31)->seconds();
    expect(campaignRun($worker, 1))->toBe(['sale'])->and(campaignTake($worker))->toBeNull()->and($known())->toBe(0);
});

it('sends a failed campaign job that is retried by hand to the workers\' own queue', function (): void {
    $job = (object) ['queue' => CampaignQueue::PREFIX.$this->a.':sale'];
    event(new JobRetryRequested($job));
    expect($job->queue)->toBe($this->queue);
});

it('changes nothing with another queue driver, or outside a workspace', function (): void {
    expect(CampaignQueue::of('sale'))->toBe($this->queue);
    config(['queue.default' => 'sync', 'whatsapp.queue' => 'default']);
    expect(app(TenantContext::class)->run($this->a, fn (): string => CampaignQueue::of('sale')))->toBe('default');
});
