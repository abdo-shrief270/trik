<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Modules\Platform\Domain\PlatformRole;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

require_once __DIR__.'/../PlatformHelpers.php';

beforeEach(function (): void {
    $this->engineer = paSignIn(paUser(PlatformRole::Engineer));
    $this->seller = ownerWithWorkspace('Laila Store');
    $this->number = app(TenantContext::class)->run($this->seller['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-H', ['api_key' => 'k']));
});

/** A delivery that gave up after five attempts (or $attempts), kept with its error. */
function parkedDelivery(string $workspace, string $numberId, int $attempts = 5): string
{
    return inWs($workspace, function () use ($workspace, $numberId, $attempts): string {
        $id = (string) Str::uuid7();
        DB::table('whatsapp_webhook_events')->insert([
            'id' => $id, 'workspace_id' => $workspace, 'number_id' => $numberId, 'provider' => 'fake',
            'payload' => json_encode(['text' => 'عنواني ١٢ شارع التحرير، 201099998888']), 'attempts' => $attempts, 'last_error' => 'boom', 'created_at' => now(),
        ]);

        return $id;
    });
}

function failedJob(string $display, ?string $workspace = null, string $exception = "RuntimeException: send to 201012345678 failed (mona@example.com)\n#0 /app/x.php(12)"): string
{
    $uuid = (string) Str::uuid();
    Catalog::table('failed_jobs')->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default',
        'payload' => json_encode(['uuid' => $uuid, 'displayName' => $display, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'attempts' => 3,
            'workspace_id' => $workspace, 'data' => ['command' => 'O:8:"stdClass":1:{s:4:"text";s:12:"secret token";}']]),
        'exception' => $exception, 'failed_at' => now(),
    ]);

    return $uuid;
}

describe('system health (#425)', function (): void {
    it('shows queues, the scheduler, webhook backlog and the infrastructure, without any payload', function (): void {
        config(['queue.default' => 'database', 'services.centrifugo.url' => 'http://centrifugo:8000', 'services.centrifugo.api_key' => 'k']);
        Http::fake(['centrifugo:8000/api/info' => Http::response(['result' => ['nodes' => [['num_clients' => 7], ['num_clients' => 5]]]])]);
        Queue::connection('database')->push(new ProcessWebhookEvents($this->seller['workspace']));
        failedJob('Modules\\WhatsApp\\Application\\Jobs\\SendOutgoingMessage');
        parkedDelivery($this->seller['workspace'], $this->number->id);
        parkedDelivery($this->seller['workspace'], $this->number->id, attempts: 1);

        $task = app(Schedule::class)->command('whatsapp:sweep')->everyMinute();
        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.42));

        $res = paAs($this->engineer)->getJson('/v1/admin/health')->assertOk();
        $h = $res->json('data');
        $default = collect($h['queues'])->firstWhere('name', 'default');
        expect($default['pending'])->toBe(1)->and($default['oldest_pending_at'])->not->toBeNull()->and($default['failed'])->toBe(1);
        expect(collect($h['scheduler'])->firstWhere('task', 'whatsapp:sweep'))
            ->toMatchArray(['expression' => '* * * * *', 'runtime_ms' => 420, 'failed' => false, 'overdue' => false]);
        expect($h['webhooks']['totals'][0])->toMatchArray(['source' => 'whatsapp', 'provider' => 'fake', 'pending' => 1, 'parked' => 1])
            ->and($h['webhooks']['workspaces'][0])->toMatchArray(['workspace_id' => $this->seller['workspace'], 'workspace_name' => 'Laila Store']);
        expect($h['postgres']['size_bytes'])->toBeGreaterThan(0)->and($h['postgres']['connections'])->toBeGreaterThan(0)
            ->and($h['redis']['used_bytes'])->toBeGreaterThan(0)->and($h['disk']['free_bytes'])->toBeGreaterThan(0)
            ->and($h['centrifugo'])->toBe(['nodes' => 2, 'clients' => 12]);
        expect($res->getContent())->not->toContain('201099998888')->not->toContain('التحرير');

        // a task that stopped running shows as overdue
        $this->travel(5)->minutes();
        expect(collect(paAs($this->engineer)->getJson('/v1/admin/health')->json('data.scheduler'))->firstWhere('task', 'whatsapp:sweep')['overdue'])->toBeTrue();
    });

    it('still answers when a dependency is down', function (): void {
        config(['services.centrifugo.url' => 'http://centrifugo:8000']);
        Http::fake(['centrifugo:8000/*' => Http::response('down', 503)]);
        paAs($this->engineer)->getJson('/v1/admin/health')->assertOk()->assertJsonPath('data.centrifugo', null)
            ->assertJsonPath('data.redis.clients', fn ($n) => $n >= 1);
    });

    it('shows both Redis roles: the queue instance with its backlog, the cache instance beside it (#361)', function (): void {
        // one Redis (REDIS_CACHE_* unset): the cache is database 1 of the queue instance
        config(['queue.default' => 'database', 'database.redis.cache' => [...config('database.redis.default'), 'database' => '1']]);
        Redis::purge('cache');
        Queue::connection('database')->push(new ProcessWebhookEvents($this->seller['workspace']));

        $h = paAs($this->engineer)->getJson('/v1/admin/health')->assertOk()->json('data');
        [$queue, $cache] = $h['redis_instances'];

        expect($queue)->toMatchArray(['role' => 'queue', 'reachable' => true, 'shared' => true, 'pending' => 1])
            ->and($queue['oldest_pending_at'])->not->toBeNull()
            ->and($queue['used_bytes'])->toBeGreaterThan(0)->and($queue['policy'])->toBeString()->and($queue['aof_enabled'])->toBeBool()
            ->and($queue['state'])->toBe($queue['aof_enabled'] && $queue['aof_last_write_status'] === 'ok' && $queue['policy'] === 'noeviction' && $queue['evicted_keys'] === 0 ? 'ok' : 'degraded')
            ->and($cache)->toMatchArray(['role' => 'cache', 'reachable' => true, 'shared' => true, 'pending' => null, 'oldest_pending_at' => null])
            ->and($h['redis'])->toBe(['used_bytes' => $queue['used_bytes'], 'peak_bytes' => $queue['peak_bytes'], 'max_bytes' => $queue['max_bytes'],
                'clients' => $queue['clients'], 'version' => $queue['version']]);
    });

    // workspace requests still read the suspension state through the cache (until #514): unreachable is an outage
    it('shows the cache instance unreachable as down, and the queue instance unaffected', function (): void {
        config(['database.redis.cache' => [...config('database.redis.default'), 'port' => 1, 'max_retries' => 0]]);
        Redis::purge('cache');

        $h = paAs($this->engineer)->getJson('/v1/admin/health')->assertOk()->json('data');
        expect($h['redis_instances'][1])->toMatchArray(['role' => 'cache', 'reachable' => false, 'state' => 'down', 'shared' => false, 'used_bytes' => null])
            ->and($h['redis_instances'][0])->toMatchArray(['role' => 'queue', 'reachable' => true, 'shared' => false])
            ->and($h['redis'])->not->toBeNull();
    });

    it('shows the queue instance down, and keeps the cache instance readable', function (): void {
        config(['database.redis.broken' => [...config('database.redis.default'), 'port' => 1, 'max_retries' => 0], 'queue.connections.redis.connection' => 'broken',
            'database.redis.cache' => [...config('database.redis.default'), 'database' => '1']]);
        Redis::purge('cache');

        $h = paAs($this->engineer)->getJson('/v1/admin/health')->assertOk()->json('data');
        expect($h['redis_instances'][0])->toMatchArray(['role' => 'queue', 'reachable' => false, 'state' => 'down'])
            ->and($h['redis_instances'][1])->toMatchArray(['role' => 'cache', 'reachable' => true])
            ->and($h['redis'])->toBeNull();
    });

    it('rates each role from its INFO: what the queue instance must never do, and a full cache', function (array $queueInfo, array $cacheInfo, string $queueState, string $cacheState): void {
        config(['database.redis.cache' => [...config('database.redis.default'), 'host' => 'redis-cache']]);
        $base = ['used_memory' => 100, 'used_memory_peak' => 120, 'maxmemory' => 1000, 'maxmemory_policy' => 'noeviction', 'aof_enabled' => '1',
            'aof_last_write_status' => 'ok', 'evicted_keys' => 0, 'connected_clients' => 3, 'redis_version' => '8.0.0'];
        $conn = fn (array $info) => Mockery::mock()->shouldReceive('command')->with('info')->andReturn($info)->getMock();
        Redis::shouldReceive('connection')->with('default')->andReturn($conn([...$base, ...$queueInfo]));
        Redis::shouldReceive('connection')->with('cache')->andReturn($conn([...$base, 'maxmemory_policy' => 'allkeys-lru', ...$cacheInfo]));

        [$queue, $cache] = paAs($this->engineer)->getJson('/v1/admin/health')->assertOk()->json('data.redis_instances');
        expect([$queue['state'], $cache['state'], $queue['shared']])->toBe([$queueState, $cacheState, false]);
    })->with([
        'healthy' => [[], [], 'ok', 'ok'],
        'queue without AOF' => [['aof_enabled' => '0'], [], 'degraded', 'ok'],
        'queue AOF write failed' => [['aof_last_write_status' => 'err'], [], 'degraded', 'ok'],
        'queue may evict' => [['maxmemory_policy' => 'allkeys-lru'], [], 'degraded', 'ok'],
        'queue evicted keys' => [['evicted_keys' => 4], [], 'degraded', 'ok'],
        'queue at 90 %' => [['used_memory' => 900], [], 'degraded', 'ok'],
        'cache evicting is normal' => [[], ['evicted_keys' => 5000, 'used_memory' => 800], 'ok', 'ok'],
        'cache full' => [[], ['used_memory' => 960], 'ok', 'degraded'],
    ]);

    it('lists failed jobs with the error masked and never their data; retries and forgets them with a reason', function (): void {
        Queue::fake();
        $a = failedJob('Modules\\WhatsApp\\Application\\Jobs\\SendOutgoingMessage', $this->seller['workspace']);
        $b = failedJob('Modules\\Commerce\\Application\\Jobs\\RefreshShopifyOrder');

        $res = paAs($this->engineer)->getJson('/v1/admin/failed-jobs')->assertOk();
        expect($res->json('data.1'))->toMatchArray([
            'id' => $a, 'job' => 'Modules\\WhatsApp\\Application\\Jobs\\SendOutgoingMessage', 'queue' => 'default', 'workspace_id' => $this->seller['workspace'],
            'attempts' => 3, 'error' => 'RuntimeException: send to ••• failed (•@•)',
        ]);
        expect($res->getContent())->not->toContain('201012345678')->not->toContain('secret token')->not->toContain('mona@');
        expect(paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=Shopify')->json('data.*.id'))->toBe([$b]);

        paAs($this->engineer)->postJson('/v1/admin/failed-jobs/retry', ['ids' => [$a]])->assertUnprocessable();
        paAs($this->engineer)->postJson('/v1/admin/failed-jobs/retry', ['ids' => array_fill(0, 101, (string) Str::uuid()), 'reason' => 'too many'])->assertUnprocessable();
        paAs($this->engineer)->postJson('/v1/admin/failed-jobs/retry', ['ids' => [$a, (string) Str::uuid()], 'reason' => 'Meta outage over'])
            ->assertOk()->assertJsonPath('data.count', 1)->assertJsonPath('data.ids', [$a]);
        paAs($this->engineer)->postJson('/v1/admin/failed-jobs/forget', ['ids' => [$b], 'reason' => 'store deleted'])->assertOk()->assertJsonPath('data.count', 1);
        expect(Catalog::table('failed_jobs')->count())->toBe(0);

        expect(Catalog::table('platform_audit_events')->whereIn('action', ['failed_jobs.retry', 'failed_jobs.forget'])->orderBy('action')->pluck('reason')->all())
            ->toBe(['store deleted', 'Meta outage over']);
    });

    it('filters failed jobs by part of the class: the last 14 days, the class only, payloads Postgres can\'t parse as JSON', function (): void {
        $shopify = failedJob('Modules\\Commerce\\Application\\Jobs\\RefreshShopifyOrder');
        failedJob('Modules\\WhatsApp\\Application\\Jobs\\SendOutgoingMessage');
        // a seller-typed string in the job's data that names the class: strpos() lets it through, the class check doesn't
        $uuid = (string) Str::uuid();
        Catalog::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'redis', 'queue' => 'default', 'exception' => 'x', 'failed_at' => now(),
            'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'App\\Jobs\\Other', 'data' => ['command' => 'O:8:"stdClass":1:{s:4:"'."\0*\0".'to";s:20:"RefreshShopifyOrder";}']])]);
        $old = failedJob('Modules\\Commerce\\Application\\Jobs\\RefreshShopifyOrder');
        Catalog::table('failed_jobs')->where('uuid', $old)->update(['failed_at' => now()->subDays(15)]);
        $ids = fn (string $q): array => paAs($this->engineer)->getJson('/v1/admin/failed-jobs?'.$q)->assertOk()->json('data.*.id');

        expect($ids('job=Shopify'))->toBe([$shopify])
            ->and($ids('job='.urlencode('Commerce\\Application\\Jobs\\Refresh')))->toBe([$shopify]) // backslashes as typed
            ->and($ids('job=shopify'))->toBe([]) // case-sensitive (the cheap prefilter is)
            ->and($ids('job=50%25'))->toBe([])
            ->and($ids('queue=default'))->toHaveCount(3); // ?queue= alone searches the same 14 days (#504)
    });

    it('gives up on a slow filter with a 503 problem instead of holding the worker', function (): void {
        // 40 payloads of 1 MB each (TOASTed): reading them takes longer than the 1 ms allowed here
        $big = str_repeat('a seller typed this ', 50_000);
        for ($i = 0; $i < 40; $i++) {
            $uuid = (string) Str::uuid();
            Catalog::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'redis', 'queue' => 'default', 'exception' => 'x', 'failed_at' => now(),
                'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'App\\Jobs\\Big'.$i, 'data' => ['command' => $big]])]);
        }
        config(['trik.platform.failed_jobs_search.slice_timeout_ms' => 1]); // every slice, down to the smallest, times out

        paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=NoSuchJob')->assertStatus(503)
            ->assertJsonPath('code', 'failed-jobs-filter-timeout');

        config(['trik.platform.failed_jobs_search.slice_timeout_ms' => 5000]);
        expect(paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=Big1')->assertOk()->json('data'))->toHaveCount(11); // Big1, Big10…Big19
    });

    it('replays a workspace\'s parked webhooks only, inside the workspace, and wakes the drain', function (): void {
        Queue::fake();
        $parked = parkedDelivery($this->seller['workspace'], $this->number->id);
        $retrying = parkedDelivery($this->seller['workspace'], $this->number->id, attempts: 2);
        $other = ownerWithWorkspace('Nour');
        $otherNumber = app(TenantContext::class)->run($other['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-N', ['api_key' => 'k']));
        $otherParked = parkedDelivery($other['workspace'], $otherNumber->id);

        paAs($this->engineer)->postJson("/v1/admin/workspaces/{$this->seller['workspace']}/webhooks/replay", ['source' => 'all', 'reason' => 'fixed the parser'])
            ->assertOk()->assertJson(['data' => ['whatsapp' => 1, 'commerce' => 0]]);
        Queue::assertPushed(ProcessWebhookEvents::class, fn (ProcessWebhookEvents $j) => $j->workspaceId === $this->seller['workspace']);
        $attempts = fn (string $ws, string $id) => inWs($ws, fn () => DB::table('whatsapp_webhook_events')->where('id', $id)->value('attempts'));
        expect($attempts($this->seller['workspace'], $parked))->toBe(0)
            ->and($attempts($this->seller['workspace'], $retrying))->toBe(2)
            ->and($attempts($other['workspace'], $otherParked))->toBe(5);
        expect(json_decode((string) Catalog::table('platform_audit_events')->where('action', 'webhooks.replayed')->value('data'), true))
            ->toMatchArray(['source' => 'all', 'whatsapp' => 1, 'commerce' => 0]);

        paAs($this->engineer)->postJson('/v1/admin/workspaces/'.Str::uuid7().'/webhooks/replay', ['source' => 'all', 'reason' => 'x x x'])->assertNotFound();
        paAs($this->engineer)->postJson("/v1/admin/workspaces/{$this->seller['workspace']}/webhooks/replay", ['source' => 'sms', 'reason' => 'x x x'])->assertUnprocessable();
    });

    it('needs platform.maintenance.manage, and a fresh code to change anything', function (): void {
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->getJson('/v1/admin/health')->assertForbidden();
        paAs($support)->getJson('/v1/admin/failed-jobs')->assertForbidden();
        paAs($support)->postJson("/v1/admin/workspaces/{$this->seller['workspace']}/webhooks/replay", ['source' => 'all', 'reason' => 'x x x'])->assertForbidden();

        $this->travel(11)->minutes();
        paAs($this->engineer)->getJson('/v1/admin/health')->assertOk();
        paAs($this->engineer)->postJson('/v1/admin/failed-jobs/forget', ['ids' => [(string) Str::uuid()], 'reason' => 'x x x'])
            ->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
    });
});
