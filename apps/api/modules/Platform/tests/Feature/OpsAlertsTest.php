<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\Platform\Application\Alerts\AlertSource;
use Modules\Platform\Application\Alerts\AlertSources;
use Modules\Platform\Application\Alerts\BackupsSource;
use Modules\Platform\Application\Alerts\QueueLagSource;
use Modules\Platform\Application\Alerts\RedisMemorySource;
use Modules\Platform\Application\Alerts\SchedulerSource;
use Modules\Platform\Application\Alerts\TombstoneKeySource;
use Modules\Platform\Application\Alerts\WebhookBacklogSource;
use Modules\Platform\Application\FailedJobsWatch;
use Modules\Platform\Application\PlatformAlerts;
use Modules\Platform\Application\StaffDirectory;
use Modules\Platform\Domain\AlertLevel;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Infrastructure\Notifications\PlatformAlertNotice;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

require_once __DIR__.'/../PlatformHelpers.php';

/*
 * The operational alerts beyond failed jobs (OpsWatch, `platform:watch`): queue lag, webhook backlog, late scheduled
 * tasks, backups and Redis memory. Each source runs the same life cycle (alert, hold, reminder, recovery), warns in HQ
 * only, and is unknown (never ok, never alert) when it can't be read.
 */

const OA_URL = 'https://hc-ping.test/ping/ops-secret-check';

function oaWatch(): void
{
    expect(Artisan::call('platform:watch'))->toBe(0);
}

function oaRow(string $key): ?stdClass
{
    $row = Catalog::table('platform_alerts')->where('key', $key)->first();

    return $row instanceof stdClass ? $row : null;
}

/** @return array<string, mixed>|null HQ's view of one key */
function oaSnap(string $key): ?array
{
    return collect(app(PlatformAlerts::class)->snapshot())->firstWhere('key', $key);
}

function oaHook(): void
{
    Http::fake(['hc-ping.test/*' => Http::response('OK')]);
}

/** @return list<string> */
function oaPings(): array
{
    return array_values(array_map(fn (array $pair): string => str_ends_with($pair[0]->url(), '/fail') ? 'fail' : 'ok',
        Http::recorded(fn (Request $r): bool => str_starts_with($r->url(), OA_URL))->all()));
}

/** @return list<PlatformAlertNotice> */
function oaNotices(): array
{
    $sent = [];
    foreach (Notification::sentNotifications()[AnonymousNotifiable::class] ?? [] as $byClass) {
        foreach ($byClass[PlatformAlertNotice::class] ?? [] as $n) {
            $sent[] = $n['notification'];
        }
    }

    return $sent;
}

/** @return list<string> */
function oaKinds(): array
{
    return array_map(fn (PlatformAlertNotice $n): string => $n->kind, oaNotices());
}

/** The email in one language: staff get theirs, never both (ui-refresh E15). */
function oaMailText(PlatformAlertNotice $n, string $locale = 'en'): string
{
    app()->setLocale($locale);
    $m = $n->toMail(new AnonymousNotifiable);
    app()->setLocale('en');

    return implode("\n", [$m->subject, ...$m->introLines, ...$m->outroLines]);
}

/** The watch with these sources only. */
function oaSources(AlertSource ...$sources): void
{
    app()->instance(AlertSources::class, new AlertSources(array_values($sources)));
}

/** A source that answers like $source, except that reading it throws. */
function oaBroken(AlertSource $source): AlertSource
{
    return new class($source) implements AlertSource
    {
        public function __construct(private readonly AlertSource $s) {}

        public function family(): string
        {
            return $this->s->family();
        }

        public function keys(): array
        {
            return $this->s->keys();
        }

        public function read(): array
        {
            throw new RuntimeException('connection refused to 10.0.0.7 (secret)');
        }

        public function rule(string $key, AlertLevel $current, array $reading): AlertLevel
        {
            return $this->s->rule($key, $current, $reading);
        }

        public function holdSeconds(string $key): int
        {
            return $this->s->holdSeconds($key);
        }

        public function remindSeconds(string $key): int
        {
            return $this->s->remindSeconds($key);
        }

        public function latestError(string $key): ?string
        {
            return null;
        }

        public function present(array $reading): array
        {
            return $this->s->present($reading);
        }
    };
}

/** Redis INFO answers from $info (or throws $fail), whatever the connection. */
function oaFakeRedis(ArrayObject $info): void
{
    $fake = new class($info)
    {
        public function __construct(private readonly ArrayObject $info) {}

        /** @param array<mixed> $args */
        public function command(string $method, array $args = []): array
        {
            if (isset($this->info['fail'])) {
                throw new RedisException('Connection refused');
            }

            return $this->info->getArrayCopy();
        }
    };
    Redis::shouldReceive('connection')->andReturn($fake);
}

/** A waiting delivery, $secondsAgo old, in the test's seller workspace. */
function oaDelivery(string $workspace, string $numberId, int $secondsAgo, int $attempts = 0): string
{
    return app(TenantContext::class)->run($workspace, function () use ($workspace, $numberId, $secondsAgo, $attempts): string {
        $id = (string) Str::uuid7();
        DB::table('whatsapp_webhook_events')->insert([
            'id' => $id, 'workspace_id' => $workspace, 'number_id' => $numberId, 'provider' => 'fake',
            'payload' => json_encode(['text' => 'عنواني ١٢ شارع التحرير، 201099998888']), 'attempts' => $attempts, 'created_at' => now()->subSeconds($secondsAgo),
        ]);

        return $id;
    });
}

function oaQueueJob(int $ageSeconds, int $attempts = 0, ?int $delay = null, ?string $uuid = null): void
{
    $redis = Queue::connection('redis');
    assert($redis instanceof RedisQueue);
    $redis->getConnection()->rpush($redis->getQueue('default'), json_encode([
        'uuid' => $uuid ?? (string) Str::uuid(), 'displayName' => 'App\\Jobs\\X', 'attempts' => $attempts,
        'createdAt' => now()->getTimestamp() - $ageSeconds, 'delay' => $delay,
    ]));
}

function oaClearQueue(): void
{
    $redis = Queue::connection('redis');
    assert($redis instanceof RedisQueue);
    $redis->getConnection()->del($redis->getQueue('default'));
}

/** @param array<string, mixed> $overrides */
function oaBackupsFile(string $dir, array $overrides = []): void
{
    $now = now()->getTimestamp();
    file_put_contents("{$dir}/backups.json", json_encode([
        'checked_at' => $now, 'ok' => true, 'problems' => [],
        'repos' => [['repo' => 1, 'kind' => 'local', 'backups' => 3, 'ok' => true,
            'last_full' => ['at' => $now - 3 * 86400], 'last_diff' => ['at' => $now - 3600]]],
        ...$overrides,
    ]));
}

function oaScheduled(string $task, int $dueSecondsAgo): void
{
    Catalog::table('platform_schedule_runs')->upsert([[
        'task' => $task, 'expression' => '* * * * *', 'next_due_at' => now()->subSeconds($dueSecondsAgo), 'updated_at' => now(),
    ]], ['task'], ['next_due_at', 'updated_at']);
}

/**
 * One source set up on its own, with what moves its reading.
 *
 * @return array{key: string, alert: Closure, warn: Closure, ok: Closure, break: Closure, remind: int}
 */
function oaFixture(string $name): array
{
    $t = test();

    return match ($name) {
        'queue' => (function () use ($t): array {
            config(['queue.default' => 'redis', 'whatsapp.queue' => 'default', 'trik.lab.queue' => 'default']);
            oaClearQueue();
            oaSources(app(QueueLagSource::class));

            return [
                'key' => 'queue.lag.default', 'remind' => 60,
                'alert' => function (): void {
                    oaClearQueue();
                    oaQueueJob(400);
                },
                'warn' => fn () => oaQueueJob(200),
                'ok' => fn () => oaClearQueue(),
                'break' => function () use ($t): void {
                    // the queue's Redis stops answering (a new manager: the old one keeps the configuration it was made with)
                    $t->oaRedisDown = true;
                    app()->instance('redis', new RedisManager(app(), (string) config('database.redis.client'), [...config('database.redis'),
                        'default' => [...config('database.redis.default'), 'url' => null, 'port' => 1, 'max_retries' => 0]]));
                    app()->forgetInstance('queue');
                    Queue::clearResolvedInstances();
                },
            ];
        })(),
        'webhooks' => (function () use ($t): array {
            $seller = ownerWithWorkspace('Laila Store');
            $number = app(TenantContext::class)->run($seller['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-OA', ['api_key' => 'k']));
            $t->oaSeller = $seller['workspace'];
            $t->oaNumber = $number->id;
            oaSources(app(WebhookBacklogSource::class));
            $pending = fn (): bool => app(TenantContext::class)->run($seller['workspace'], fn (): bool => DB::table('whatsapp_webhook_events')->whereNull('processed_at')->exists());

            return [
                'key' => 'webhooks.backlog', 'remind' => 60,
                'alert' => function () use ($seller, $number, $pending): void {
                    if (! $pending()) {
                        oaDelivery($seller['workspace'], $number->id, 700);
                    }
                },
                'warn' => fn () => oaDelivery($seller['workspace'], $number->id, 400),
                'ok' => fn () => app(TenantContext::class)->run($seller['workspace'], fn () => DB::table('whatsapp_webhook_events')->whereNull('processed_at')->update(['processed_at' => now()])),
                'break' => function (): void {
                    // a shard that can't be reached
                    config(['database.connections.oa_down' => [...config('database.connections.pgsql'), 'port' => 1, 'read' => null, 'write' => null],
                        'shards.shards' => [...config('shards.shards'), 99 => ['app' => 'oa_down', 'owner' => 'oa_down']]]);
                },
            ];
        })(),
        'scheduler' => (function (): array {
            oaSources(app(SchedulerSource::class));

            return [
                'key' => 'scheduler.overdue', 'remind' => 60,
                'alert' => fn () => oaScheduled('whatsapp:sweep', 400),
                'warn' => fn () => oaScheduled('whatsapp:sweep', 200),
                'ok' => fn () => oaScheduled('whatsapp:sweep', -60),
                'break' => fn () => oaSources(oaBroken(app(SchedulerSource::class))),
            ];
        })(),
        'backups' => (function () use ($t): array {
            $dir = sys_get_temp_dir().'/oa-status-'.Str::random(12);
            mkdir($dir);
            $t->oaDir = $dir;
            config(['trik.ops.status_dir' => $dir]);
            oaBackupsFile($dir);
            oaSources(app(BackupsSource::class));

            return [
                'key' => 'backups.stale', 'remind' => 24 * 60,
                'alert' => fn () => oaBackupsFile($dir, ['ok' => false, 'problems' => ['repo2: unreachable']]),
                'warn' => fn () => oaBackupsFile($dir, ['checked_at' => now()->getTimestamp() - 20 * 60]),
                'ok' => fn () => oaBackupsFile($dir),
                'break' => fn () => file_put_contents("{$dir}/backups.json", '{not json'),
            ];
        })(),
        'redis' => (function (): array {
            $info = new ArrayObject(['used_memory' => 10 * 1048576, 'maxmemory' => 100 * 1048576, 'maxmemory_policy' => 'noeviction']);
            oaFakeRedis($info);
            oaSources(new RedisMemorySource('queue', 'default'));

            return [
                'key' => 'redis.memory.queue', 'remind' => 60,
                'alert' => fn () => $info['used_memory'] = 85 * 1048576,
                'warn' => fn () => $info['used_memory'] = 65 * 1048576,
                'ok' => fn () => $info['used_memory'] = 10 * 1048576,
                'break' => fn () => $info['maxmemory'] = 0,
            ];
        })(),
    };
}

const OA_SOURCES = ['queue', 'webhooks', 'scheduler', 'backups', 'redis'];

beforeEach(function (): void {
    Notification::fake();
    Sleep::fake();
    config(['trik.alerts.webhook_url' => OA_URL]);
    $this->owner = paUser(PlatformRole::Owner);
    $this->shardsBefore = config('shards.shards');
});

afterEach(function (): void {
    config(['shards.shards' => $this->shardsBefore]);
    if (isset($this->oaDir)) {
        array_map('unlink', glob("{$this->oaDir}/*") ?: []);
        rmdir($this->oaDir);
    }
    if (config('queue.default') === 'redis' && ! isset($this->oaRedisDown)) {
        oaClearQueue();
    }
});

describe('every source', function (): void {
    it('opens an alert, reminds while it stays open, holds it an hour after the last notice, then recovers once', function (string $name): void {
        $f = oaFixture($name);
        oaHook();

        ($f['alert'])();
        oaWatch();
        $row = oaRow($f['key']);
        expect($row->state)->toBe('alert')->and($row->notified_at)->not->toBeNull()
            ->and(oaKinds())->toBe(['opened'])->and(oaPings())->toBe(['fail']);

        // a minute later, still over the line: nothing new, and no "all good" ping
        $this->travel(1)->minutes();
        ($f['alert'])();
        oaWatch();
        expect(oaKinds())->toBe(['opened'])->and(oaPings())->toBe(['fail']);

        // the reminder interval later: one reminder
        $this->travel($f['remind'])->minutes();
        ($f['alert'])();
        oaWatch();
        expect(oaKinds())->toBe(['opened', 'reminder'])->and(oaPings())->toBe(['fail', 'fail']);

        // back under the line inside the hour after the reminder: still open, silent; HQ says it is held
        $this->travel(5)->minutes();
        ($f['ok'])();
        oaWatch();
        $snap = oaSnap($f['key']);
        expect(oaRow($f['key'])->state)->toBe('alert')->and(oaKinds())->toBe(['opened', 'reminder'])->and(oaPings())->toBe(['fail', 'fail'])
            ->and($snap['state'])->toBe('alert')->and($snap['held'])->toBeTrue()->and($snap['closes_after'])->not->toBeNull();

        // after the hold: closes with one "recovered", and the plain ping again
        $this->travel(56)->minutes();
        ($f['ok'])();
        oaWatch();
        expect(oaRow($f['key'])->state)->toBe('ok')->and(oaKinds())->toBe(['opened', 'reminder', 'recovered'])
            ->and(oaPings())->toBe(['fail', 'fail', 'ok'])
            ->and(oaSnap($f['key']))->toMatchArray(['state' => 'ok', 'held' => false, 'closes_after' => null]);
    })->with(OA_SOURCES);

    it('warns in HQ only: no email, and the "all good" ping', function (string $name): void {
        $f = oaFixture($name);
        oaHook();

        ($f['warn'])();
        oaWatch();

        expect(oaRow($f['key'])->state)->toBe('warn')->and(oaKinds())->toBe([])->and(oaPings())->toBe(['ok'])
            ->and(oaSnap($f['key'])['state'])->toBe('warn');
    })->with(OA_SOURCES);

    it('is unknown when it can\'t be read: never ok, never alert, logged once', function (string $name): void {
        $f = oaFixture($name);
        oaHook();
        Log::spy();

        ($f['break'])();
        oaWatch();
        $this->travel(1)->minutes();
        oaWatch();

        $snap = oaSnap($f['key']);
        expect($snap)->toMatchArray(['state' => 'unknown', 'readable' => false, 'reading' => null])
            ->and(oaKinds())->toBe([])
            ->and(oaPings())->toBe(['ok', 'ok']); // unknown is not an alert
        Log::shouldHaveReceived('warning')->with('platform:watch could not read a source', Mockery::on(function (array $context): bool {
            expect(json_encode($context))->not->toContain('10.0.0.7')->not->toContain('secret');

            return true;
        }))->once();
    })->with(OA_SOURCES);

    it('keeps an open alert open and silent while its source can\'t be read', function (string $name): void {
        $f = oaFixture($name);
        oaHook();
        ($f['alert'])();
        oaWatch();
        expect(oaRow($f['key'])->state)->toBe('alert');

        ($f['break'])();
        $this->travel($f['remind'] + 1)->minutes();
        oaWatch();

        // no reminder, no recovery, no "all good" ping: the alert is still open
        expect(oaRow($f['key'])->state)->toBe('alert')->and(oaKinds())->toBe(['opened'])->and(oaPings())->toBe(['fail'])
            ->and(oaSnap($f['key']))->toMatchArray(['state' => 'alert', 'readable' => false]);
    })->with(OA_SOURCES);
});

describe('queue lag', function (): void {
    beforeEach(function (): void {
        $this->f = oaFixture('queue');
        oaHook();
    });

    it('reads the oldest waiting job and how many wait; an empty queue is ok', function (): void {
        oaWatch();
        expect(json_decode(oaRow('queue.lag.default')->last_reading, true))->toMatchArray(['pending' => 0, 'oldest_seconds' => null]);

        $this->freezeTime();
        oaQueueJob(400);
        oaQueueJob(10);
        oaWatch();
        expect(oaSnap('queue.lag.default'))->toMatchArray(['family' => 'queue_lag', 'subject' => 'default', 'state' => 'alert',
            'reading' => ['queue' => 'default', 'pending' => 2, 'oldest_seconds' => 400]]);
        expect(oaMailText(oaNotices()[0]))->toContain('Queue default is falling behind')->toContain('Oldest waiting for: 6 min')->toContain('Jobs waiting: 2')
            ->and(oaMailText(oaNotices()[0], 'ar'))->toContain('طابور')->toContain('متأخر في التنفيذ');
    });

    it('stays open down to 120 s (no flapping around the line), and warns from 150 s', function (): void {
        $rule = fn (AlertLevel $now, int $seconds): AlertLevel => app(QueueLagSource::class)->rule('queue.lag.default', $now, ['oldest_seconds' => $seconds]);

        expect($rule(AlertLevel::Alert, 150))->toBe(AlertLevel::Alert)
            ->and($rule(AlertLevel::Alert, 119))->toBe(AlertLevel::Ok)
            ->and($rule(AlertLevel::Ok, 299))->toBe(AlertLevel::Warn)
            ->and($rule(AlertLevel::Ok, 300))->toBe(AlertLevel::Alert)
            ->and($rule(AlertLevel::Warn, 149))->toBe(AlertLevel::Ok);
    });

    it('watches the queue of imports and exports too, by the hour', function (): void {
        $rule = fn (int $seconds): AlertLevel => app(QueueLagSource::class)->rule('queue.lag.long', AlertLevel::Ok, ['oldest_seconds' => $seconds]);

        expect(app(QueueLagSource::class)->keys())->toContain('queue.lag.default', 'queue.lag.long')
            ->and($rule(3600))->toBe(AlertLevel::Ok)
            ->and($rule(3 * 3600))->toBe(AlertLevel::Alert);
    });

    it('counts a delayed job from when it became due, not when it was created', function (): void {
        $this->freezeTime();
        oaQueueJob(3600, delay: 3590); // created an hour ago, due 10 s ago
        oaWatch();

        expect(oaRow('queue.lag.default')->state)->toBe('ok')
            ->and(json_decode(oaRow('queue.lag.default')->last_reading, true)['oldest_seconds'])->toBe(10);
    });

    it('counts a retried job from the first run that saw it at the head', function (): void {
        $this->freezeSecond(); // or a real second between the two runs is counted too
        oaQueueJob(3600, attempts: 1, uuid: 'retry-1'); // released for a retry: its createdAt says nothing
        oaWatch();
        expect(oaRow('queue.lag.default')->state)->toBe('ok');

        $this->travel(6)->minutes(); // still at the head: stuck
        oaWatch();
        expect(oaRow('queue.lag.default')->state)->toBe('alert')
            ->and(json_decode(oaRow('queue.lag.default')->last_reading, true)['oldest_seconds'])->toBe(360);
    });

    it('keeps no key with another queue driver', function (): void {
        config(['queue.default' => 'sync']);
        expect(app(QueueLagSource::class)->keys())->toBe([]);
    });
});

describe('webhook backlog', function (): void {
    beforeEach(function (): void {
        $this->f = oaFixture('webhooks');
        $this->number = $this->oaNumber;
        oaHook();
    });

    it('leaves parked deliveries out (they never drain by themselves)', function (): void {
        oaDelivery($this->oaSeller, $this->number, 7200, attempts: 5);
        oaWatch();

        expect(oaSnap('webhooks.backlog'))->toMatchArray(['state' => 'ok', 'reading' => [
            'pending' => 0, 'capped' => false, 'oldest_seconds' => null,
            'by_source' => [['source' => 'whatsapp', 'pending' => 0, 'oldest_seconds' => null], ['source' => 'commerce', 'pending' => 0, 'oldest_seconds' => null]],
            'shards' => 1,
        ]]);
    })->skip(fn (): bool => secondShardIsConfigured(), 'counts one database');

    it('alerts on the count too, counted up to the line, and closes only under both lines', function (): void {
        config(['trik.alerts.webhooks.alert_pending' => 3, 'trik.alerts.webhooks.recover_pending' => 2, 'trik.alerts.webhooks.warn_pending' => 2]);
        foreach (range(1, 4) as $i) {
            oaDelivery($this->oaSeller, $this->number, 5);
        }
        oaWatch();

        $reading = oaSnap('webhooks.backlog')['reading'];
        expect(oaRow('webhooks.backlog')->state)->toBe('alert')->and($reading['pending'])->toBe(3)->and($reading['capped'])->toBeTrue();
        expect(oaMailText(oaNotices()[0]))->toContain('Webhook deliveries are piling up')->toContain('Deliveries waiting: 3+')
            ->not->toContain('201099998888')->not->toContain('التحرير')
            ->and(oaMailText(oaNotices()[0], 'ar'))->toContain('الإشعارات الواردة')->not->toContain('201099998888')->not->toContain('التحرير');
    });
});

describe('late scheduled tasks', function (): void {
    beforeEach(function (): void {
        $this->f = oaFixture('scheduler');
        oaHook();
    });

    it('names the late critical tasks; platform:watch and other tasks never count; an unseen task is listed', function (): void {
        $this->freezeTime(); // overdue seconds are exact: a second boundary between setup and the watch made this flaky
        config(['trik.alerts.scheduler.critical_tasks' => ['whatsapp:sweep', 'queue:prune-failed', 'platform:watch', 'commerce:sweep']]);
        oaScheduled('whatsapp:sweep', 400);
        oaScheduled('queue:prune-failed --hours=336', 900);
        oaScheduled('platform:watch', 3600);
        oaScheduled('inbox:recount-badges', 7200);
        oaWatch();

        expect(oaSnap('scheduler.overdue'))->toMatchArray(['state' => 'alert', 'subject' => null, 'reading' => [
            'overdue_seconds' => 900,
            'tasks' => [['task' => 'queue:prune-failed --hours=336', 'overdue_seconds' => 900], ['task' => 'whatsapp:sweep', 'overdue_seconds' => 400]],
            'unseen' => ['commerce:sweep'],
        ]]);
        expect(oaMailText(oaNotices()[0]))->toContain('Scheduled tasks are late')->toContain('queue:prune-failed --hours=336: 15 min late')
            ->and(oaMailText(oaNotices()[0], 'ar'))->toContain('مهام مجدولة');
    });

    it('ignores rows of tasks no longer scheduled (taken out, or other arguments since)', function (): void {
        config(['trik.alerts.scheduler.critical_tasks' => ['whatsapp:sweep', 'queue:prune-failed']]);
        oaScheduled('queue:prune-failed --hours=999', 86_400);
        oaScheduled('whatsapp:sweep --old-flag', 86_400);
        oaScheduled('whatsapp:sweep', -60);
        oaWatch();

        expect(oaRow('scheduler.overdue')->state)->toBe('ok')
            ->and(oaSnap('scheduler.overdue')['reading'])->toBe(['overdue_seconds' => 0, 'tasks' => [], 'unseen' => ['queue:prune-failed']])
            ->and(oaNotices())->toBe([]);
    });

    it('keeps no key when no task is critical', function (): void {
        config(['trik.alerts.scheduler.critical_tasks' => ['platform:watch']]);
        expect(app(SchedulerSource::class)->keys())->toBe([]);
    });
});

describe('backups', function (): void {
    beforeEach(function (): void {
        $this->f = oaFixture('backups');
        oaHook();
    });

    it('alerts when the check stopped, found a problem, or no backup or full backup is recent enough', function (array $file, array $reasons): void {
        $now = now()->getTimestamp();
        $file = array_map(fn (mixed $v): mixed => is_int($v) && $v < 0 ? $now + $v : $v, $file);
        $repo = ['repo' => 1, 'kind' => 'local', 'backups' => 3, 'ok' => true,
            'last_full' => ['at' => $file['full'] ?? $now - 86400], 'last_diff' => isset($file['diff']) ? ['at' => $file['diff']] : null];
        oaBackupsFile($this->oaDir, ['repos' => [$repo], ...array_intersect_key($file, ['checked_at' => 1, 'ok' => 1])]);
        oaWatch();

        expect(oaRow('backups.stale')->state)->toBe($reasons === [] ? 'ok' : 'alert')
            ->and(oaSnap('backups.stale')['reading']['reasons'])->toBe($reasons);
    })->with([
        'all good' => [[], []],
        'check stopped' => [['checked_at' => -31 * 60], ['check_stale']],
        'a problem' => [['ok' => false], ['not_ok']],
        'no backup in 36 h' => [['full' => -37 * 3600], ['no_recent_backup']],
        'differentials, but no full for 8 days' => [['full' => -9 * 86400, 'diff' => -3600], ['no_recent_full']],
    ]);

    it('writes the reasons in the email, never the problems\' text', function (): void {
        ($this->f['alert'])();
        oaWatch();

        expect(oaMailText(oaNotices()[0]))->toContain('Backups need attention')->toContain('the backup check found a problem')->not->toContain('repo2: unreachable')
            ->and(oaMailText(oaNotices()[0], 'ar'))->toContain('النسخ الاحتياطية')->not->toContain('repo2: unreachable');
    });

    it('keeps no key where the status folder is not mounted', function (): void {
        config(['trik.ops.status_dir' => '/nonexistent/oa']);
        expect(app(BackupsSource::class)->keys())->toBe([]);
    });

    it('reminds once a day, not every hour', function (): void {
        ($this->f['alert'])();
        oaWatch();
        $this->travel(2)->hours();
        ($this->f['alert'])();
        oaWatch();

        expect(oaKinds())->toBe(['opened']);
    });
});

describe('Redis memory', function (): void {
    it('only warns for the cache instance, which evicts by design', function (): void {
        $info = new ArrayObject(['used_memory' => 99, 'maxmemory' => 100, 'maxmemory_policy' => 'allkeys-lru']);
        oaFakeRedis($info);
        oaSources(new RedisMemorySource('cache', 'cache'));
        oaHook();
        oaWatch();

        expect(oaRow('redis.memory.cache')->state)->toBe('warn')->and(oaKinds())->toBe([])
            ->and(oaSnap('redis.memory.cache'))->toMatchArray(['family' => 'redis_memory', 'subject' => 'cache',
                'reading' => ['role' => 'cache', 'used_bytes' => 99, 'max_bytes' => 100, 'ratio' => 0.99, 'policy' => 'allkeys-lru']]);
    });

    it('says why a queue instance without maxmemory is unknown', function (): void {
        $f = oaFixture('redis');
        ($f['break'])();
        oaHook();
        oaWatch();

        expect(oaSnap('redis.memory.queue'))->toMatchArray(['state' => 'unknown', 'reason' => 'maxmemory is not set']);
    });

    it('alerts on the queue instance at 80 %, closing under 70 %', function (): void {
        $f = oaFixture('redis');
        oaHook();
        ($f['alert'])();
        oaWatch();
        expect(oaMailText(oaNotices()[0]))->toContain('Redis (queue) memory is filling up')->toContain('Memory used: 85.0 MB / 100.0 MB (85.0%)')
            ->and(oaMailText(oaNotices()[0], 'ar'))->toContain('ذاكرة Redis');

        $this->travel(61)->minutes();
        ($f['warn'])(); // 65 %: still over the recovery line? no: under 70 %
        oaWatch();
        expect(oaRow('redis.memory.queue')->state)->toBe('warn');
    });

    it('keeps one source when both roles share a server, two otherwise', function (): void {
        $families = fn (): array => array_values(array_filter(array_map(fn (AlertSource $s): ?string => $s instanceof RedisMemorySource ? $s->keys()[0] : null,
            (new AlertSources)->all())));
        config(['database.redis.cache.host' => config('database.redis.default.host'), 'database.redis.cache.port' => config('database.redis.default.port'), 'database.redis.cache.url' => null, 'database.redis.default.url' => null]);
        expect($families())->toBe(['redis.memory.queue']);

        config(['database.redis.cache.port' => 16399]);
        expect($families())->toBe(['redis.memory.queue', 'redis.memory.cache']);
    });
});

describe('the watch', function (): void {
    it('pings "all good" only when no key of any source is in alert', function (): void {
        oaSources(app(FailedJobsWatch::class), app(SchedulerSource::class));
        oaHook();

        oaWatch();
        expect(oaPings())->toBe(['ok']);
        $body = json_decode(Http::recorded()->first()[0]->body(), true);
        expect($body)->toMatchArray(['state' => 'ok', 'total_state' => 'ok', 'failed_last_5m' => 0])
            ->and($body['alerts'])->toBe(['failed_jobs.rate' => 'ok', 'failed_jobs.total' => 'ok', 'scheduler.overdue' => 'ok']);

        oaScheduled('whatsapp:sweep', 400); // failed jobs stay fine
        $this->travel(1)->minutes();
        oaWatch();
        expect(oaPings())->toBe(['ok', 'fail'])->and(oaRow(PlatformAlerts::RATE)->state)->toBe('ok');

        $this->travel(1)->minutes();
        oaWatch();
        expect(oaPings())->toBe(['ok', 'fail']); // still open: no "all good"
    });

    it('carries on with the other sources when one throws', function (): void {
        oaSources(oaBroken(app(SchedulerSource::class)), app(FailedJobsWatch::class));
        oaHook();
        Log::spy();

        oaWatch();

        expect(oaRow(PlatformAlerts::RATE)->state)->toBe('ok')->and(oaRow('scheduler.overdue')->state)->toBe('ok')
            ->and(json_decode(oaRow('scheduler.overdue')->last_reading, true))->toEqual(['unknown' => true, 'error' => RuntimeException::class, 'reason' => null])
            ->and(oaPings())->toBe(['ok']);
    });

    it('runs every source by default and logs one line per run', function (): void {
        oaHook();
        expect(Artisan::call('platform:watch'))->toBe(0);
        $out = Artisan::output();

        expect($out)->toContain('platform:watch failed_jobs rate=ok')->toContain('webhooks.backlog=ok')->toContain('scheduler.overdue=ok');
    });
    it('emails owner staff only: not other staff or sellers', function (): void {
        $support = paUser(PlatformRole::Support);
        $engineer = paUser(PlatformRole::Engineer);
        $seller = ownerWithWorkspace('Seller Co');
        oaSources(app(SchedulerSource::class));
        oaHook();
        oaScheduled('whatsapp:sweep', 400);

        oaWatch();

        $recipients = app(StaffDirectory::class)->ownerEmails();
        expect($recipients)->toContain($this->owner['user']->email)
            ->not->toContain($support['user']->email)->not->toContain($engineer['user']->email)->not->toContain($seller['user']->email)
            ->and(oaKinds())->toBe(['opened']);
        Notification::assertSentOnDemand(PlatformAlertNotice::class, fn ($n, $channels, $notifiable): bool => $notifiable->routes['mail'] === $this->owner['user']->email);
        Notification::assertSentOnDemandTimes(PlatformAlertNotice::class, 1);
    });

    it('keeps /admin/health from non-owner staff without the permission, and from sellers', function (): void {
        $seller = ownerWithWorkspace('Seller Co');
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->getJson('/v1/admin/health')->assertForbidden();
        test()->flushHeaders()->withHeaders($seller['headers'])->getJson('/v1/admin/health')->assertStatus(403);
    });
});

describe('Trik HQ', function (): void {
    it('lists the alerts in /admin/health, loudest first, failed jobs and unconfigured keys aside', function (): void {
        $this->freezeTime(); // overdue seconds are exact: a second boundary between setup and the watch made this flaky
        oaSources(app(FailedJobsWatch::class), app(SchedulerSource::class), app(WebhookBacklogSource::class));
        oaHook();
        oaScheduled('whatsapp:sweep', 400);
        oaWatch();
        // a key no source keeps any more
        Catalog::table('platform_alerts')->insert(['key' => 'queue.lag.gone', 'state' => 'alert', 'since' => now(), 'last_reading' => '{}', 'checked_at' => now(), 'updated_at' => now()]);

        $engineer = paSignIn(paUser(PlatformRole::Engineer));
        $alerts = paAs($engineer)->getJson('/v1/admin/health')->assertOk()->json('data.alerts');

        expect(array_column($alerts, 'key'))->toBe(['scheduler.overdue', 'webhooks.backlog'])
            ->and($alerts[0])->toMatchArray([
                'family' => 'scheduler_overdue', 'subject' => null, 'state' => 'alert', 'readable' => true, 'reason' => null,
                'stale' => false, 'held' => false, 'closes_after' => null,
                'reading' => ['overdue_seconds' => 400, 'tasks' => [['task' => 'whatsapp:sweep', 'overdue_seconds' => 400]],
                    'unseen' => ['queue:resume-stored', 'commerce:sweep', 'confirmation:tick', 'platform:run-deletions', 'whatsapp:maintain', 'platform:maintain', 'queue:prune-failed']],
            ])
            ->and($alerts[0]['notified_at'])->not->toBeNull()
            ->and(array_keys($alerts[0]))->toBe(['key', 'family', 'subject', 'state', 'readable', 'reason', 'since', 'checked_at', 'stale', 'notified_at', 'held', 'closes_after', 'reading', 'cause']);
    });

    it('says when the watch stopped', function (): void {
        oaSources(app(SchedulerSource::class));
        oaHook();
        oaWatch();
        $this->travel(4)->minutes();

        expect(oaSnap('scheduler.overdue')['stale'])->toBeTrue();
    });
});

describe('the tombstone key (secrets.tombstone_key)', function (): void {
    it('alerts in production while TOMBSTONE_KEY is missing or unusable, by email only, never with a key', function (): void {
        oaHook();
        oaSources(new TombstoneKeySource);
        config(['contacts.tombstones.key' => '', 'contacts.tombstones.previous_keys' => [], 'contacts.tombstones.legacy_app_key' => false]);

        // outside production a default key is derived: nothing to watch
        oaWatch();
        expect(oaRow(TombstoneKeySource::KEY))->toBeNull();

        app()->detectEnvironment(fn (): string => 'production');
        oaWatch();
        expect(oaRow(TombstoneKeySource::KEY)->state)->toBe('alert')
            ->and(oaKinds())->toBe(['opened'])
            ->and(oaMailText(oaNotices()[0]))->toContain('TOMBSTONE_KEY: Not set')->toContain('TOMBSTONE_KEY')
            ->and(array_slice(oaPings(), -1))->toBe(['fail'])
            // HQ's list leaves the family out until the admin app knows it
            ->and(oaSnap(TombstoneKeySource::KEY))->toBeNull();

        // too short is no better; a usable key closes it (no hold), a short previous key opens it again
        $previous = Str::random(16);
        config(['contacts.tombstones.key' => Str::random(20)]);
        oaWatch();
        expect(oaRow(TombstoneKeySource::KEY)->state)->toBe('alert');

        $key = 'base64:'.base64_encode(random_bytes(32));
        config(['contacts.tombstones.key' => $key]);
        oaWatch();
        expect(oaRow(TombstoneKeySource::KEY)->state)->toBe('ok')
            ->and(oaKinds())->toBe(['opened', 'recovered']);

        config(['contacts.tombstones.previous_keys' => [$previous]]);
        oaWatch();
        expect(oaRow(TombstoneKeySource::KEY)->state)->toBe('alert')
            ->and(oaMailText(oaNotices()[2]))->toContain('TOMBSTONE_PREVIOUS_KEYS: 1 entry is shorter than 32 bytes');

        // the one-time legacy APP_KEY fallback is never on silently: it alerts until it is turned off
        config(['contacts.tombstones.previous_keys' => []]);
        oaWatch();
        expect(oaRow(TombstoneKeySource::KEY)->state)->toBe('ok');
        config(['contacts.tombstones.legacy_app_key' => true]);
        oaWatch();
        expect(oaRow(TombstoneKeySource::KEY)->state)->toBe('alert')
            ->and(oaKinds())->toBe(['opened', 'recovered', 'opened', 'recovered', 'opened'])
            ->and(oaMailText(oaNotices()[4]))->toContain('TOMBSTONE_LEGACY_APP_KEY: On')->not->toContain('TOMBSTONE_KEY: Not set');
        config(['contacts.tombstones.legacy_app_key' => false]);
        oaWatch();
        expect(oaRow(TombstoneKeySource::KEY)->state)->toBe('ok');
        config(['contacts.tombstones.previous_keys' => [$previous]]);

        // no key's value anywhere: the stored reading, the emails
        $stored = (string) oaRow(TombstoneKeySource::KEY)->last_reading;
        foreach ([$key, substr($key, 7), $previous] as $secret) {
            expect($stored)->not->toContain($secret);
            foreach (oaNotices() as $n) {
                expect(oaMailText($n))->not->toContain($secret);
            }
        }
    });
});
