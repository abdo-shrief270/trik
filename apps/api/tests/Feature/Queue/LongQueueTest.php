<?php

declare(strict_types=1);

use App\Support\Queue\CampaignQueue;
use App\Support\Queue\LongQueue;
use App\Support\Queue\WatchTurns;
use App\Support\Queue\WorkerSession;
use App\Support\Sharding\Shards;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\DatabaseManager;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Queue;
use Modules\Commerce\Application\Jobs\ImportShopifyBackfill;
use Modules\Contacts\Application\Jobs\ApplyContactImport;
use Modules\Orders\Application\Jobs\BuildOrderExport;

/*
 * Jobs that take minutes never take every worker (LongQueue).
 */
/** Another worker process: a memory and a database session of its own, the same Redis. It ends when the returned closure is called with false. */
function anotherWorker(): Closure
{
    $queue = Queue::connection();
    $session = new WorkerSession($db = new DatabaseManager(app(), app('db.factory')), app(Shards::class));
    $session->starts(60);
    $worker = new CampaignQueue(app('queue'), new LongQueue(app('queue'), $session));

    return function (bool $lives = true) use ($queue, $session, $worker, $db): ?Job {
        if (! $lives) {
            (new ReflectionProperty($session, 'session'))->setValue($session, null); // both hold the connection, which ends with the last of them
            $db->purge(app(Shards::class)->catalog());

            return null;
        }
        app()->instance(WorkerSession::class, $session); // the queue writes its name on the jobs it takes

        return $worker->next(fn (string $name, int $index = 0) => $queue->pop($name, $index), (string) config('whatsapp.queue'));
    };
}

it('puts what takes minutes apart, and leaves it where it was without Redis', function (): void {
    expect((new BuildOrderExport('x'))->queue)->toBe('default')->and((new ImportShopifyBackfill('w', 's', 'o', 'u'))->queue)->toBe('default');
    useRedisQueue();
    expect((new BuildOrderExport('x'))->queue)->toBe('long')->and((new ApplyContactImport('x'))->queue)->toBe('long')->and((new ImportShopifyBackfill('w', 's', 'o', 'u'))->queue)->toBe('long');
});

it('gives a long job to one of two workers, and never to both', function (): void {
    $queue = useRedisQueue();
    [$a, $b] = [anotherWorker(), anotherWorker()];
    expect($a())->toBeNull()->and($b())->toBeNull(); // both are there
    foreach (['one', 'two'] as $id) {
        BuildOrderExport::dispatch($id);
    }
    $first = $a();
    expect($first?->getQueue())->toBe('long')
        ->and($b())->toBeNull(); // the other one stays free

    dispatch(new WatchTurns('lane', 60, 'token')); // something short
    expect($b()?->getQueue())->toBe($queue);

    $first->delete();
    expect($a()?->getQueue())->toBe('long'); // over: the next one
});

it('lets half of the workers have one, and one alone always', function (): void {
    useRedisQueue();
    foreach (range(1, 5) as $i) {
        BuildOrderExport::dispatch("e{$i}");
    }
    $alone = anotherWorker();
    expect($alone()?->getQueue())->toBe('long');

    $workers = array_map(fn () => anotherWorker(), range(1, 5)); // six with the one that is busy
    $taken = 0;
    foreach (range(1, 3) as $_) {
        foreach ($workers as $i => $worker) {
            if ($worker() !== null) {
                $taken++;
                unset($workers[$i]); // busy
            }
        }
    }
    expect($taken)->toBe(2); // three of six
});

it('counts only workers that live: two that started again never both take one', function (): void {
    useRedisQueue();
    foreach ([anotherWorker(), anotherWorker()] as $before) { // a release, or the hour that a worker lives: both end, two others start
        $before();
        $before(false);
    }
    [$a, $b] = [anotherWorker(), anotherWorker()];
    expect($a())->toBeNull()->and($b())->toBeNull();
    BuildOrderExport::dispatch('one');
    BuildOrderExport::dispatch('two');
    expect($a()?->getQueue())->toBe('long')->and($b())->toBeNull();
});

it('goes on when the worker that had one was killed, also while that job still waits for its time to be over', function (): void {
    useRedisQueue();
    [$a, $b] = [anotherWorker(), anotherWorker()];
    ImportShopifyBackfill::dispatch('w', 's', 'o', 'u');
    BuildOrderExport::dispatch('x');
    expect($a()?->getQueue())->toBe('long')->and($b())->toBeNull();
    $a(false);
    $this->travel(2)->seconds();
    usleep(1_100_000); // it asks once a second while there is none for it
    expect($b()?->resolveName())->toBe(BuildOrderExport::class);
});

it('does not wait for ever where there is always something else', function (): void {
    useRedisQueue();
    BuildOrderExport::dispatch('x');
    $queue = Queue::connection();
    $long = new LongQueue(app('queue'), app(WorkerSession::class));
    $pop = fn (string $name, int $index = 0) => $queue->pop($name, $index);
    expect($long->overdue($pop))->toBeNull();
    (new ReflectionProperty($long, 'asked'))->setValue($long, hrtime(true) / 1e9 - 11);
    expect($long->overdue($pop)?->getQueue())->toBe('long');
});

it('looks for work again after a fifth of a second', function (): void {
    useRedisQueue();
    $name = (string) config('queue.default');
    event(new WorkerStarting($name, 'default', $options = new WorkerOptions(sleep: 1)));
    expect($options->sleep)->toBe(0.2);
    event(new WorkerStarting('sync', 'default', $options = new WorkerOptions(sleep: 1)));
    expect($options->sleep)->toBe(1);
});

it('knows every job that may take ten minutes or more', function (): void {
    $elsewhere = ['RescoreWorkspace' => 'it only queues short ones'];
    $wrong = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('modules'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $source = str_ends_with((string) $file, '.php') && ! str_contains((string) $file, '/tests/') ? (string) file_get_contents((string) $file) : '';
        if (preg_match('/public int \$timeout = ([\d_]+);/', $source, $m) === 1 && (int) str_replace('_', '', $m[1]) >= 600
            && ! str_contains($source, 'LongQueue::name(') && ! isset($elsewhere[basename((string) $file, '.php')])) {
            $wrong[] = basename((string) $file, '.php');
        }
    }
    expect($wrong)->toBe([], 'Queue these with LongQueue::name(), or say here why not');
});
