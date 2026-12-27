<?php

declare(strict_types=1);

use App\Support\Sharding\Shards;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Redis\Connections\Connection as Redis;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\AcceptWebhook;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Exceptions\NumberTaken;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\NumberLock;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * One worker at a time takes a number's messages. A killed one frees the number at once, a slow one never loses it (the
 * module README, "Message order").
 */

/** The locks as in production: in Redis, not in this process. */
function nlRedis(): string
{
    config(['cache.default' => 'redis']);
    app()->forgetInstance('cache.store');
    app()->forgetInstance(Repository::class);

    return useRedisQueue();
}

function nlLocks(): Redis
{
    return Cache::getStore()->lockConnection();
}

function nlKey(string $number): string
{
    return Cache::getStore()->getPrefix().NumberLock::name($number);
}

/** What a worker of this release that is gone, or lives without its session, left behind. */
function nlNote(string $number, string $doing, int $silentFor = 0): void
{
    nlLocks()->command('set', [nlKey($number), "session:somebody-else:{$doing}", ['px' => (NumberLock::SECONDS - $silentFor) * 1000]]);
}

/** Takes a number that a session which was just closed had: PostgreSQL needs a moment to end it. */
function nlTakeSoon(string $number): ?NumberLock
{
    $until = microtime(true) + 5;
    while (($lock = NumberLock::take($number)) === null && microtime(true) < $until) {
        usleep(10_000);
    }

    return $lock;
}

describe('the lock', function (): void {
    beforeEach(function (): void {
        nlRedis();
        $this->id = (string) Str::uuid7();
        // another worker: its own session on the same database
        config(['database.connections.another' => config('database.connections.'.DB::getDefaultConnection())]);
        $this->another = DB::connection('another');
        $this->has = fn (): bool => (bool) $this->another->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [NumberLock::name($this->id)]);
    });
    afterEach(function (): void {
        nlLocks()->del(nlKey($this->id));
        $this->another->disconnect();
    });

    it('is one worker\'s, whatever Redis says', function (): void {
        expect(($this->has)())->toBeTrue()
            ->and(NumberLock::take($this->id))->toBeNull();
        nlNote($this->id, 'storing', silentFor: 60);
        expect(NumberLock::take($this->id))->toBeNull();

        $this->another->disconnect(); // killed: its session ends, and the lock with it
        $lock = nlTakeSoon($this->id);
        expect($lock)->not->toBeNull()
            ->and(NumberLock::take($this->id))->toBeNull(); // not twice in one process either
        nlLocks()->del(nlKey($this->id)); // Redis lost it: the session still has it
        expect(($this->has)())->toBeFalse();
        $lock->release();
        expect(($this->has)())->toBeTrue();
    });

    it('and the lock of the release before respect each other', function (): void {
        $old = Cache::lock('whatsapp-drain:'.$this->id, 75); // as v1.12.0 has it
        expect($old->get())->toBeTrue()
            ->and(NumberLock::take($this->id))->toBeNull()
            ->and(($this->has)())->toBeTrue(); // nothing of ours is left behind
        $this->another->disconnect();
        $old->release();

        $new = nlTakeSoon($this->id);
        expect($new)->not->toBeNull()->and(Cache::lock('whatsapp-drain:'.$this->id, 75)->get())->toBeFalse()
            ->and(nlLocks()->pttl(nlKey($this->id)))->toBeGreaterThan(70_000);
        $new->committing();
        expect(Cache::lock('whatsapp-drain:'.$this->id, 75)->get())->toBeFalse();
        $new->release();
        expect($old->get())->toBeTrue();
    });

    it('goes at once to the next worker, and after some silence when the first version of this lock was publishing', function (): void {
        nlNote($this->id, 'storing');
        $lock = NumberLock::take($this->id);
        expect($lock)->not->toBeNull();
        $lock->release();

        nlNote($this->id, 'publishing');
        expect(NumberLock::take($this->id))->toBeNull();
        nlNote($this->id, 'publishing', silentFor: NumberLock::SILENT_SECONDS + 1);
        expect(NumberLock::take($this->id))->not->toBeNull()->release();
    });

    it('can\'t commit after somebody else took the number over', function (): void {
        $lock = NumberLock::take($this->id);
        $lock->committing(); // still ours
        nlNote($this->id, 'storing');
        expect(fn () => $lock->committing())->toThrow(NumberTaken::class);
        $lock->release(); // and leaves the other's alone
        expect(nlLocks()->get(nlKey($this->id)))->toContain('somebody-else');
    });

    it('gives the number back when Redis is away', function (): void {
        Cache::shouldReceive('getStore')->andThrow(new RuntimeException('Redis is away'));
        expect(fn () => NumberLock::take($this->id))->toThrow(RuntimeException::class, 'Redis is away')
            ->and(($this->has)())->toBeTrue();
        Cache::clearResolvedInstances();
        app()->forgetInstance('cache');
    });
});

describe('the drain', function (): void {
    beforeEach(function (): void {
        $this->queue = nlRedis();
        $this->inbox = inboxWithConversation();
        $this->ws = $this->inbox['workspace'];
        $this->id = $this->inbox['number']->id;
        while (queueWork() > 0);
        $this->delayed = fn (): int => Queue::connection('redis')->delayedSize($this->queue);
        $this->wrote = fn (string $text): WebhookEvent => inWs($this->ws, fn () => WebhookEvent::query()->create(['number_id' => $this->id, 'provider' => Provider::Fake,
            'payload' => CloudApi::inboundText($this->inbox['number']->external_id, 'wamid.'.Str::random(12), text: $text)]));
    });
    afterEach(fn () => nlLocks()->del(nlKey($this->id)));

    it('stores nothing when it lost the number in the middle', function (): void {
        $event = ($this->wrote)('mine or theirs');
        Event::listen(MessagesLogged::class, fn () => nlNote($this->id, 'publishing'));
        inWs($this->ws, fn () => ProcessWebhookEvents::dispatchSync($this->ws));
        expect(inWs($this->ws, fn () => $event->fresh()->only('processed_at', 'attempts')))->toBe(['processed_at' => null, 'attempts' => 0])
            ->and(inWs($this->ws, fn () => Message::query()->whereRaw("body->>'text' = 'mine or theirs'")->count()))->toBe(0);
    });

    it('comes back some seconds after a delivery without anybody\'s help, for as long as one waits', function (): void {
        $at = fn (int $seconds) => $this->travelTo($this->start->copy()->addSeconds($seconds));
        $this->start = now();
        nlNote($this->id, 'publishing');
        $event = inWs($this->ws, fn () => app(AcceptWebhook::class)->handle($this->id, Provider::Fake, CloudApi::inboundText($this->inbox['number']->external_id, 'wamid.LATE', text: 'late')));
        expect(($this->delayed)())->toBe(1);
        $killed = queueTake(); // the job's worker takes it and dies
        expect($killed)->not->toBeNull()->and(queueWork())->toBe(0);

        $at(4);
        expect(queueWork())->toBe(1) // the number still counts as somebody's
            ->and(inWs($this->ws, fn () => $event->fresh()->processed_at))->toBeNull()
            ->and(($this->delayed)())->toBe(1);

        nlNote($this->id, 'publishing', silentFor: 7);
        $at(8);
        queueWork();
        expect(inWs($this->ws, fn () => $event->fresh()->processed_at))->not->toBeNull();
        $at(12);
        queueWork();
        expect(($this->delayed)())->toBe(0); // nothing waits: no look any more
    });

    it('leaves a delivery that failed to its own next try', function (): void {
        $event = ($this->wrote)('failed before');
        inWs($this->ws, fn () => $event->update(['attempts' => 1]));
        inWs($this->ws, function (): void {
            ProcessWebhookEvents::wake($this->ws);
        });
        queueTake(); // the one that has all deliveries dies
        $this->travel(4)->seconds();
        expect(queueWork())->toBe(1)
            ->and(inWs($this->ws, fn () => $event->fresh()->attempts))->toBe(1)
            ->and(($this->delayed)())->toBe(0);
    });
});

/*
 * Workers as in production: processes of their own (queue:work), with their own sessions, so the rows are committed through
 * the owner's connection and removed afterwards, as in StatusLockOrderTest.
 */
describe('a worker that is killed', function (): void {
    beforeEach(function (): void {
        [$this->org, $this->ws, $this->number] = array_map(fn (): string => (string) Str::uuid7(), range(1, 3));
        $shard = config('shards.placement') ?? app(Shards::class)->ids()[0];
        $this->owner = fn (): Connection => DB::connection(app(Shards::class)->owner($shard));
        $this->databases = array_unique(['owner', app(Shards::class)->owner($shard)]);
        foreach ($this->databases as $name) {
            DB::connection($name)->table('workspaces_organizations')->insert(['id' => $this->org, 'name' => 'Killed', 'created_at' => now(), 'updated_at' => now()]);
            DB::connection($name)->table('workspaces')->insert(['id' => $this->ws, 'organization_id' => $this->org, 'name' => 'Killed', 'slug' => 'killed-'.$this->ws, 'shard' => $shard, 'created_at' => now(), 'updated_at' => now()]);
        }
        ($this->owner)()->table('whatsapp_numbers')->insert(['id' => $this->number, 'workspace_id' => $this->ws, 'provider' => 'fake', 'external_id' => 'killed-'.$this->number, 'credentials' => encrypt([]), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->queue = nlRedis();
        $this->workers = collect();
    });
    afterEach(function (): void {
        foreach ($this->workers as [$process]) {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
        nlLocks()->del(nlKey($this->number), $this->queue.':said', 'queues:'.$this->queue, 'queues:'.$this->queue.':notify', 'queues:'.$this->queue.':delayed', 'queues:'.$this->queue.':reserved');
        foreach ($this->databases as $name) {
            DB::connection($name)->table('workspaces')->where('id', $this->ws)->delete(); // cascades
            DB::connection($name)->table('workspaces_organizations')->where('id', $this->org)->delete();
        }
    });

    /**
     * A queue worker. At $event of the batch with $text (TransactionCommitted: when that is stored, and what it sets off isn't in the
     * queue yet) it says so on its output, goes on after $seconds (0: PostgreSQL is busy for it), and says that. Each message sets off a
     * job that writes its text in a list (nlSetOff()).
     *
     * @return array{0: resource, 1: resource} the process and its output
     */
    function nlWorker(?string $event = null, string $text = '', int $seconds = 0): array
    {
        $process = proc_open([PHP_BINARY, '-r', <<<'PHP'
            require 'vendor/autoload.php';
            ($app = require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [, $queue, $ws, $event, $text, $seconds] = $argv;
            Illuminate\Support\Facades\Event::listen(Modules\WhatsApp\Application\Events\MessageReceived::class, function (object $e) use ($queue): void {
                Tests\Fixtures\NoteJob::dispatch($queue.':said', (string) $e->message->text, $e->message->from, $e->messageId);
            });
            if ($event !== '') {
                $once = false;
                Illuminate\Support\Facades\Event::listen($event, function (object $e) use ($text, $seconds, &$once): void {
                    $seen = $e instanceof Illuminate\Database\Events\TransactionCommitted
                        ? ! $once && $e->connection->transactionLevel() === 0 && app(App\Support\Tenancy\TenantContext::class)->has() && $e->connection->table('whatsapp_reactions')->exists()
                        : ($e->message->text ?? $e->messages[0]->preview ?? null) === $text;
                    if ($seen) {
                        $once = true;
                        echo "in the middle\n";
                        $seconds > 0 ? sleep((int) $seconds) : Illuminate\Support\Facades\DB::select('select pg_sleep(60)');
                        echo 'went on at '.microtime(true)."\n";
                    }
                });
            }
            echo "ready\n";
            Illuminate\Support\Facades\Artisan::call('queue:work', ['connection' => 'redis', '--queue' => $queue, '--sleep' => 0.1, '--max-time' => 60]);
            PHP, '--', test()->queue, test()->ws, (string) $event, $text, (string) $seconds], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, base_path(), [
            ...getenv(), 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'QUEUE_CONNECTION' => 'redis', 'CACHE_STORE' => 'redis', 'WHATSAPP_QUEUE' => test()->queue,
        ]);
        expect($process)->not->toBeFalse();
        $worker = [$process, $pipes[1]];
        test()->workers->push($worker);
        expect(fgets($pipes[1]))->toBe("ready\n");

        return $worker;
    }

    /** A customer writes: stored, and the workers are woken, as the webhook does. */
    function nlWrites(string ...$texts): void
    {
        foreach ($texts as $text) {
            (test()->owner)()->table('whatsapp_webhook_events')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => test()->ws, 'number_id' => test()->number, 'provider' => 'fake', 'only_statuses' => false,
                'payload' => json_encode(CloudApi::inboundText('killed-'.test()->number, "wamid.{$text}", text: $text)), 'created_at' => now()->format('Y-m-d H:i:s.uP')]);
        }
        inWs(test()->ws, function (): void {
            ProcessWebhookEvents::wake(test()->ws);
        });
    }

    /** Ends the session that holds the number, not the worker (with two shards it has another one, on the catalog). */
    function nlCutsConnection(): void
    {
        $cut = (test()->owner)()->select("select pg_terminate_backend(pid) from pg_locks where locktype = 'advisory' and granted and database = (select oid from pg_database where datname = current_database())"
            .' and (classid::bigint << 32 | objid::bigint) = hashtextextended(?, 0)', [NumberLock::name(test()->number)]);
        expect($cut)->toHaveCount(1);
    }

    /** Seconds until everything is processed. */
    function nlDone(): float
    {
        $began = microtime(true);
        while ((test()->owner)()->table('whatsapp_webhook_events')->where('workspace_id', test()->ws)->whereNull('processed_at')->exists() && microtime(true) - $began < 30) {
            usleep(50_000);
        }

        return microtime(true) - $began;
    }

    /** @return list<string> the thread */
    function nlThread(): array
    {
        return (test()->owner)()->table('whatsapp_messages')->where('workspace_id', test()->ws)->orderBy('id')->pluck(DB::raw("body->>'text' as text"))->all();
    }

    /** What the messages set off, in the order it was done; waits for $count. @return list<string> */
    function nlSetOff(int $count): array
    {
        $list = test()->queue.':said';
        for ($until = microtime(true) + 15; nlLocks()->command('llen', [$list]) < $count && microtime(true) < $until; usleep(20_000));
        usleep(300_000); // and none twice

        return nlLocks()->command('lrange', [$list, 0, -1]);
    }

    it('frees the number within seconds, and no message is lost, doubled or out of order, nor what it sets off', function (string $event, int $busy, array $before, int $seconds): void {
        [$dying, $says] = nlWorker($event, '1', $busy);
        nlWrites('1', '2');
        expect(fgets($says))->toBe("in the middle\n");
        nlWrites('3'); // meanwhile
        nlWorker();
        usleep(500_000);
        expect(nlThread())->toBe($before); // it lives: the number is its own

        $pid = proc_get_status($dying)['pid'];
        posix_kill($pid, SIGKILL);
        expect(nlDone())->toBeLessThan($seconds) // nobody writes, no sweep runs
            ->and(nlThread())->toBe(['1', '2', '3'])
            ->and(nlSetOff(3))->toBe(['1', '2', '3'])
            ->and(($this->owner)()->table('whatsapp_reactions')->where('workspace_id', $this->ws)->count())->toBe(0);
    })->with([
        'while it stored the batch' => [MessagesLogged::class, 60, [], 6],
        'while PostgreSQL worked for it' => [MessagesLogged::class, 0, [], 8],
        'after it stored the batch, before the queue had what that sets off' => [TransactionCommitted::class, 60, ['1', '2'], 6],
    ]);

    it('is nobody\'s loss when it only lost its connection to the database: the next one queues what it hadn\'t yet, and it queues nothing twice', function (): void {
        [, $says] = nlWorker(TransactionCommitted::class, '1', 6);
        nlWrites('1', '2');
        expect(fgets($says))->toBe("in the middle\n");
        nlWorker();
        nlCutsConnection();
        nlWrites('3');
        expect(nlDone())->toBeLessThan(5) // the first one is still in the middle
            ->and(nlSetOff(3))->toBe(['1', '2', '3'])
            ->and(fgets($says))->toStartWith('went on'); // and lives
        usleep(500_000);
        expect(nlThread())->toBe(['1', '2', '3'])->and(nlSetOff(3))->toBe(['1', '2', '3'])
            ->and(($this->owner)()->table('whatsapp_reactions')->where('workspace_id', $this->ws)->count())->toBe(0);
    });

    it('never reads on a new connection without the number: nobody overtakes what it has in hand', function (): void {
        [, $says] = nlWorker(MessagesLogged::class, '1', 4); // each try to store it takes that long
        nlWrites('1', '2');
        expect(fgets($says))->toBe("in the middle\n");
        nlCutsConnection();
        expect(fgets($says))->toStartWith('went on'); // the batch is lost
        nlWorker();
        nlWrites('3');
        nlDone();
        expect(nlThread())->toBe(['1', '2', '3']);
    });
});
