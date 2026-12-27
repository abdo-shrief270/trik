<?php

declare(strict_types=1);

use App\Support\Queue\StoredJobs;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Tests\Fixtures\RealProcesses;

/*
 * A message that is in the log is sent, or marked failed: also when the process that wrote it is killed before the queue has it.
 */
describe('a message whose process died before the queue had it', function (): void {
    beforeEach(function (): void {
        useRedisQueue();
        $owner = ownerWithWorkspace();
        $this->ws = $owner['workspace'];
        $this->number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
        $this->reply = fn (string $text, string $to = '201012345678', mixed $goodUntil = null): string => inWs($this->ws, fn () => app(SendMessage::class)->handle($this->number, PhoneNumber::fromString($to), new TextMessage($text), goodUntil: $goodUntil)->id);
        $this->sent = fn (): array => array_map(fn (array $s): string => $s['message']->body, app(FakeWhatsApp::class)->sent);
        $this->message = fn (string $text): Message => inWs($this->ws, fn () => Message::query()->whereRaw("body->'text'->>'body' = ?", [$text])->firstOrFail());
        $this->left = fn (): int => inWs($this->ws, fn () => DB::table('queue_stored_jobs')->count());
        // the first thing after the commit fails: nothing that comes after it happens
        $this->dies = function (Closure $sends): void {
            $dying = true;
            Event::listen(MessagesLogged::class, function () use (&$dying): void {
                if ($dying) {
                    DB::afterCommit(fn () => throw new RuntimeException('killed'));
                }
            });
            expect($sends)->toThrow(RuntimeException::class, 'killed');
            $dying = false;
        };
        $this->resume = function (int $after = 11): int {
            inWs($this->ws, fn () => DB::table('queue_stored_jobs')->update(['created_at' => DB::raw("created_at - interval '{$after} seconds'")]));

            return inWs($this->ws, fn () => app(StoredJobs::class)->queueLeft());
        };
    });

    it('leaves nothing behind and is sent once when nobody died', function (): void {
        ($this->reply)('1');
        expect(($this->left)())->toBe(0);
        queueWork();
        expect(($this->sent)())->toBe(['1']);
    });

    it('goes out with the next one to the same customer, before it', function (): void {
        ($this->dies)(fn () => ($this->reply)('1'));
        ($this->reply)('to someone else', '201099999999');
        expect(($this->left)())->toBe(1)->and(queueWork())->toBe(1);
        ($this->reply)('2');
        queueWork();
        expect(($this->sent)())->toBe(['to someone else', '1', '2'])->and(($this->left)())->toBe(0);
    });

    it('goes out when nobody writes again, and once, however often it is found', function (): void {
        ($this->dies)(fn () => ($this->reply)('1'));
        expect(($this->resume)(1))->toBe(0); // its own process may be at it
        $row = inWs($this->ws, fn () => (array) DB::table('queue_stored_jobs')->first());
        expect(($this->resume)())->toBe(1);
        inWs($this->ws, fn () => DB::table('queue_stored_jobs')->insert($row)); // the push arrived, and the row stayed
        expect(($this->resume)())->toBe(1)->and(queueWork())->toBe(1)->and(($this->sent)())->toBe(['1']);

        // found once more after the queue forgot that it had it: the message is sent already
        inWs($this->ws, fn () => DB::table('queue_stored_jobs')->insert([...$row, 'id' => (string) Str::uuid7()]));
        expect(($this->resume)())->toBe(1)->and(queueWork())->toBe(1)->and(($this->sent)())->toBe(['1']);
    });

    it('goes out, too, when the queue was away: the writer isn\'t told that it failed', function (): void {
        Exceptions::fake();
        $redis = config('database.redis.default');
        config(['database.redis.default' => [...$redis, 'port' => 1, 'timeout' => 0.2, 'read_timeout' => 0.2]]);
        app()->forgetInstance('redis');
        Queue::connection('redis')->setContainer(app());
        $queue = Queue::connection('redis');
        (new ReflectionProperty(RedisQueue::class, 'redis'))->setValue($queue, app('redis'));
        $id = ($this->reply)('1');
        config(['database.redis.default' => $redis]);
        app()->forgetInstance('redis');
        (new ReflectionProperty(RedisQueue::class, 'redis'))->setValue($queue, app('redis'));
        Exceptions::assertReportedCount(1);
        expect($id)->not->toBe('')->and(($this->left)())->toBe(1)->and(($this->resume)())->toBe(1);
        queueWork();
        expect(($this->sent)())->toBe(['1']);
    });

    it('is failed, not sent, when it is too late for it', function (string $kind): void {
        ($this->dies)(match ($kind) {
            'a reply' => fn () => ($this->reply)('1'),
            'an automatic answer' => fn () => ($this->reply)('1', goodUntil: now()->addMinutes(10)),
        });
        $this->travel($kind === 'a reply' ? 119 * 60 : 9 * 60)->seconds();
        ($this->reply)('in time', '201099999999');
        inWs($this->ws, fn () => DB::table('queue_stored_jobs')->update(['line' => 'send:elsewhere']));
        $this->travel(61)->seconds();
        ($this->resume)();
        queueWork();
        expect(($this->sent)())->toBe(['in time'])->and(($this->message)('1')->status->value)->toBe('failed')
            ->and(($this->message)('1')->error['code'])->toBe(SendOutgoingMessage::TOO_LATE);
    })->with(['a reply', 'an automatic answer']);

    it('keeps the end of its life while it waits for a paused number', function (): void {
        $this->freezeSecond();
        ($this->reply)('1', goodUntil: now()->addMinutes(10));
        inWs($this->ws, fn () => SendRate::throttled($this->number->id, new ProviderRequestFailed('slow down', true, 429, retryAfter: 300)));
        foreach (range(1, 4) as $_) { // a fresh copy of the job each time
            queueWork();
            inWs($this->ws, fn () => SendRate::throttled($this->number->id, new ProviderRequestFailed('slow down', true, 429, retryAfter: 300)));
            $this->travel(240)->seconds();
        }
        queueWork();
        expect(($this->sent)())->toBe([])->and(($this->message)('1')->error['code'])->toBe(SendOutgoingMessage::TOO_LATE);
    });

    it('never has a secret in clear in the database', function (): void {
        $code = new TemplateMessage('login', 'ar', [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '734512']]]]);
        $masked = new TemplateMessage('login', 'ar', [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '••••••']]]]);
        ($this->dies)(fn () => inWs($this->ws, fn () => app(SendMessage::class)->secret($this->number->id, PhoneNumber::fromString('201012345678'), $code, $masked, goodUntil: now()->addMinutes(10))));
        expect((string) inWs($this->ws, fn () => DB::table('queue_stored_jobs')->value('jobs')))->not->toContain('734512')->and(($this->resume)())->toBe(1);
        queueWork();
        expect(app(FakeWhatsApp::class)->sent)->toHaveCount(1)->and(json_encode(app(FakeWhatsApp::class)->sent[0]['message']))->toContain('734512');
    });

    it('is sent once, too, when two workers have it at the same moment', function (): void {
        ($this->reply)('1');
        $first = queueTake();
        Queue::connection('redis')->pushRaw((string) json_encode([...json_decode((string) $first->getRawBody(), true), 'attempts' => 0]), config('queue.connections.redis.queue'));
        app(FakeWhatsApp::class)->whileSending = function (): void {
            app(FakeWhatsApp::class)->whileSending = null;
            expect(queueWork(1))->toBe(1);
        };
        queueRun($first);
        $this->travel(31)->seconds();
        queueWork();
        expect(($this->sent)())->toBe(['1']);
    });

    it('stays in its workspace', function (): void {
        ($this->dies)(fn () => ($this->reply)('1'));
        $other = ownerWithWorkspace('Another shop')['workspace'];
        inWs($this->ws, fn () => DB::table('queue_stored_jobs')->update(['created_at' => DB::raw("now() - interval '1 minute'")]));
        expect(inWs($other, fn () => app(StoredJobs::class)->queueLeft()))->toBe(0)
            ->and(inWs($other, fn () => DB::table('queue_stored_jobs')->count()))->toBe(0)->and(($this->left)())->toBe(1);
    });
});

describe('a process that is killed', function (): void {
    beforeEach(function (): void {
        $this->real = new RealProcesses;
        $this->number = (string) Str::uuid7();
        $this->real->db()->table('whatsapp_numbers')->insert(['id' => $this->number, 'workspace_id' => $this->real->ws, 'provider' => 'fake', 'external_id' => 'killed-'.$this->number,
            'credentials' => encrypt('{"api_key":"k"}', false), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->messages = fn (): array => $this->real->db()->table('whatsapp_messages')->where('workspace_id', $this->real->ws)->orderBy('sent_at')->orderBy('id')
            ->get([DB::raw("body->'text'->>'body' as text"), 'status', 'attempts'])->map(fn (object $m): array => [$m->text, $m->status, $m->attempts])->all();
    });
    afterEach(fn () => $this->real->end());

    it('between the commit and the queue: the message is sent within a minute by the scheduler, once', function (): void {
        [$dying, $says] = $this->real->start(<<<'PHP'
            [, $ws, $number] = $argv;
            Illuminate\Support\Facades\Event::listen(Modules\WhatsApp\Application\Events\MessagesLogged::class, fn () => Illuminate\Support\Facades\DB::afterCommit(function (): void {
                echo "stored\n";
                sleep(60);
            }));
            app(App\Support\Tenancy\TenantContext::class)->run($ws, fn () => app(Modules\WhatsApp\Application\SendMessage::class)
                ->fromNumber($number, Modules\WhatsApp\Domain\PhoneNumber::fromString('201012345678'), new Modules\WhatsApp\Domain\Messages\TextMessage('your order is confirmed')));
            PHP, $this->real->ws, $this->number);
        expect(fgets($says))->toBe("stored\n");
        RealProcesses::kill($dying);
        $this->real->worker();

        expect($this->real->artisan('queue:resume-stored'))->toContain('0 stored jobs queued, 0 workspaces failed');
        usleep(500_000);
        expect(($this->messages)())->toBe([['your order is confirmed', 'queued', 0]]); // a moment ago: its process could still be at it

        $this->real->db()->table('queue_stored_jobs')->where('workspace_id', $this->real->ws)->update(['created_at' => DB::raw("now() - interval '11 seconds'")]);
        expect($this->real->artisan('queue:resume-stored'))->toContain('1 stored jobs queued, 0 workspaces failed')
            ->and($this->real->artisan('queue:resume-stored'))->toContain('0 stored jobs queued');
        for ($until = microtime(true) + 15; ($this->messages)()[0][1] !== 'sent' && microtime(true) < $until; usleep(50_000));
        usleep(300_000);
        expect(($this->messages)())->toBe([['your order is confirmed', 'sent', 1]])
            ->and($this->real->db()->table('queue_stored_jobs')->where('workspace_id', $this->real->ws)->count())->toBe(0);
    });

    it('leaves nothing for the next minute, however much a queue that was away left behind', function (): void {
        $this->real->db()->insert("insert into queue_stored_jobs (workspace_id, id, jobs, created_at) select ?, gen_random_uuid(), '[]', now() - interval '1 minute' from generate_series(1, 1200)", [$this->real->ws]);
        expect($this->real->artisan('queue:resume-stored'))->toContain('1200 stored jobs queued, 0 workspaces failed')
            ->and($this->real->db()->table('queue_stored_jobs')->where('workspace_id', $this->real->ws)->count())->toBe(0);
    });

    it('is sent before the next one, also when the scheduler is at it at that moment', function (): void {
        $send = <<<'PHP'
            [, $ws, $number, $to, $text] = $argv;
            app(App\Support\Tenancy\TenantContext::class)->run($ws, fn () => app(Modules\WhatsApp\Application\SendMessage::class)
                ->fromNumber($number, Modules\WhatsApp\Domain\PhoneNumber::fromString($to), new Modules\WhatsApp\Domain\Messages\TextMessage($text)));
            echo "sent\n";
            PHP;
        $dies = 'Illuminate\\Support\\Facades\\Event::listen(Modules\\WhatsApp\\Application\\Events\\MessagesLogged::class, fn () => Illuminate\\Support\\Facades\\DB::afterCommit(fn () => posix_kill(getmypid(), SIGKILL)));';
        foreach (['201099999999' => 'to someone else', '201012345678' => '1'] as $to => $text) {
            [, $says] = $this->real->start($dies.$send, $this->real->ws, $this->number, (string) $to, $text);
            stream_get_contents($says);
        }
        $rows = fn (): Builder => $this->real->db()->table('queue_stored_jobs')->where('workspace_id', $this->real->ws);
        expect($rows()->count())->toBe(2);
        $rows()->update(['created_at' => DB::raw("now() - interval '11 seconds'")]);

        // the scheduler queued the first row and has the second one, "1", in its hands
        [, $scheduler] = $this->real->start(<<<'PHP'
            $slow = true;
            Illuminate\Support\Facades\DB::listen(function ($q) use (&$slow): void {
                if ($slow && str_starts_with($q->sql, 'delete from "queue_stored_jobs"')) {
                    $slow = false;
                    echo "half\n";
                    sleep(3);
                }
            });
            app(App\Support\Tenancy\TenantContext::class)->run($argv[1], fn () => app(App\Support\Queue\StoredJobs::class)->queueLeft());
            PHP, $this->real->ws);
        expect(fgets($scheduler))->toBe("half\n");
        $this->real->worker();
        [, $says] = $this->real->start($send, $this->real->ws, $this->number, '201012345678', '2');
        expect(stream_get_contents($says))->toBe("sent\n");
        $sent = fn (): array => array_column(array_filter(($this->messages)(), fn (array $m): bool => $m[1] === 'sent'), 0);
        for ($until = microtime(true) + 20; count($sent()) < 3 && microtime(true) < $until; usleep(50_000));
        expect($sent())->toBe(['to someone else', '1', '2'])->and($rows()->count())->toBe(0);
    });
});
