<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardConnections;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Connection;
use Illuminate\Encryption\Encrypter;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Billing\Application\Plans;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Inbox\Application\WakeSnoozed;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Domain\OrderSource;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;
use Tests\TestCase;

/** Creates a user and returns its id. */
function userId(): string
{
    return User::factory()->create()->id;
}

/**
 * A signed-in owner with a fresh workspace.
 *
 * @return array{user: User, workspace: string, headers: array<string, string>}
 */
function ownerWithWorkspace(string $name = 'Test Store'): array
{
    $user = User::factory()->create();
    $workspace = app(CreateWorkspace::class)->forUser($name, $user->id);

    return [
        'user' => $user,
        'workspace' => $workspace->id,
        'headers' => [
            'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
            ResolveWorkspace::HEADER => $workspace->id,
        ],
    ];
}

/** Records what would be pushed to Centrifugo. */
final class RecordingRealtime implements Realtime
{
    /** @var list<array{channel: string, data: array<string, mixed>}> */
    public array $sent = [];

    /** @var list<array{channel: string, data: array<string, mixed>}> the "this changed" messages (Live), beside the events */
    public array $live = [];

    /** @var list<array{0: string, 1: list<string>}> who left which channels */
    public array $left = [];

    public function leave(string $userId, array $channels): void
    {
        $this->left[] = [$userId, $channels];
    }

    public function publish(array $messages): void
    {
        foreach ($messages as $message) {
            if (($message['data']['type'] ?? null) === 'changed') {
                $this->live[] = $message;
            } else {
                $this->sent[] = $message;
            }
        }
    }
}

/** A customer message, as the provider sends it, written $minutesAgo minutes ago. */
function customerWrites(string $from = '201012345678', string $text = 'السلام عليكم', string $id = 'wamid.A1', string $pnid = 'PNID-1', int $minutesAgo = 0, bool $fromAd = false): array
{
    return CloudApi::wrap($pnid, [
        'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => $from]],
        'messages' => [array_filter([
            'from' => $from, 'id' => $id, 'timestamp' => (string) (now()->getTimestamp() - $minutesAgo * 60),
            'type' => 'text', 'text' => ['body' => $text],
            'referral' => $fromAd ? ['source_type' => 'ad', 'source_id' => '120200000', 'ctwa_clid' => 'abc'] : null,
        ])],
    ]);
}

/** Requests as one user: forgets the previous user (the test client keeps the first one otherwise). */
function inboxAs(array $headers): TestCase
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($headers);
}

function deliver(WhatsAppNumber $number, array $payload): void
{
    test()->flushHeaders()->withHeader('X-Trik-Webhook-Secret', $number->webhookSecret())
        ->postJson("/webhooks/whatsapp/fake/{$number->id}", $payload)
        ->assertOk();
}

function teammate(string $workspace, WorkspaceRole $role): array
{
    $user = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $workspace, 'user_id' => $user->id, 'role' => $role]);

    return ['user' => $user, 'headers' => [
        'Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken,
        'X-Workspace-Id' => $workspace,
    ]];
}

/** Runs the callback inside a workspace. */
/** The workspace's database connection (its shard's app connection; the only one with one database). */
function shardOf(string $ws): Connection
{
    $shards = app(Shards::class);

    return DB::connection($shards->app(app(ShardDirectory::class)->of($ws)));
}

function inWs(string $ws, callable $fn): mixed
{
    return app(TenantContext::class)->run($ws, $fn);
}

/**
 * Registers `$name`: a copy of the `$from` connection with its own read connection (ADR 0015). It reads from the
 * configured replica (DB_READ_HOST) when there is one, otherwise from a second session on the same server, so the
 * routing and the tenant settings can be checked without a replica. Outside the test's transaction (RefreshDatabase
 * wraps only the default connection): it sees committed data only.
 */
function splitConnection(string $name, string $from = 'pgsql'): Connection
{
    $base = config("database.connections.{$from}");
    $replica = config('database.connections.pgsql.read') ?? ['host' => [$base['host']], 'port' => $base['port']];
    config(["database.connections.{$name}" => [...$base, 'read' => $replica, 'write' => ['host' => [$base['host']], 'port' => $base['port']], 'sticky' => false]]);
    app('db')->purge($name);

    return app('db')->connection($name);
}

/** True when the suite runs with a real read replica (the CI replica job, or `make replica-test`). */
function hasRealReplica(): bool
{
    return config('database.connections.pgsql.read') !== null;
}

/**
 * Turns on a second shard for the current test (ADR 0015): a second database on the test server (`<db>_shard2`),
 * created and migrated once per run. Shard 1 stays the catalog's database. Its writes are committed: clean them up,
 * and call leaveSecondShard() afterwards. When the whole suite runs on two shards, returns the configured shard 2
 * (its writes then roll back with the test).
 */
function useSecondShard(): Connection
{
    static $ready = false;
    if (secondShardIsConfigured()) {
        return DB::connection('shard_2'); // the two-shard suite: it is on already, inside the test's transaction
    }
    $app = config('database.connections.pgsql');
    $owner = config('database.connections.owner');
    $database = $app['database'].'_shard2';

    if (! $ready) {
        if (! DB::connection('owner')->table('pg_database')->where('datname', $database)->exists()) {
            DB::connection('owner')->statement('create database "'.$database.'"');
        }
    }
    $single = array_diff_key($app, array_flip(['read', 'write', 'sticky', 'url']));
    config([
        'database.connections.shard_2' => [...$single, 'database' => $database],
        'database.connections.shard_2_owner' => [...array_diff_key($owner, ['url' => true]), 'database' => $database],
        'shards.shards' => [1 => ['app' => 'pgsql', 'owner' => 'owner'], 2 => ['app' => 'shard_2', 'owner' => 'shard_2_owner']],
    ]);
    DB::purge('shard_2');
    DB::purge('shard_2_owner');
    if (! $ready) {
        Artisan::call('migrate:fresh', ['--database' => 'shard_2_owner', '--force' => true, '--drop-views' => true, '--drop-types' => true]);
        $ready = true;
    }
    app(ShardDirectory::class)->forget();

    return DB::connection('shard_2');
}

/** True when the whole suite runs on two shards (TRIK_SHARDS=1,2 and DB_SHARD_2_DATABASE: the CI two-shard job). */
function secondShardIsConfigured(): bool
{
    return (ShardConnections::map(fn (string $key): mixed => env($key))[2]['app'] ?? null) === 'shard_2';
}

function leaveSecondShard(): void
{
    if (secondShardIsConfigured()) {
        return;
    }
    config(['shards.shards' => [1 => ['app' => 'pgsql', 'owner' => 'owner']]]);
    DB::setDefaultConnection('pgsql');
    DB::purge('shard_2');
    DB::purge('shard_2_owner');
    app(ShardDirectory::class)->forget();
}

/**
 * Switches APP_KEY and APP_PREVIOUS_KEYS for the rest of the test (#362): the encrypter, the cookie middleware's and
 * the encrypted casts' alike, is built again from them. Keys as in .env (`base64:…`).
 *
 * @param  list<string>  $previous
 */
function useAppKeys(string $key, array $previous = []): void
{
    config(['app.key' => $key, 'app.previous_keys' => $previous]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

/** A new random APP_KEY, as `php artisan key:generate` writes it. */
function newAppKey(): string
{
    return 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher')));
}

/**
 * An owner with a workspace, a Fake WhatsApp number and one conversation with a customer who wrote $minutesAgo minutes
 * ago (the inbox productivity tests, #57–#71).
 *
 * @return array{user: User, workspace: string, headers: array<string, string>, number: WhatsAppNumber, conversation: string}
 */
function inboxWithConversation(string $name = 'Inbox Store', string $from = '201012345678', int $minutesAgo = 0): array
{
    $owner = ownerWithWorkspace($name);
    $number = inWs($owner['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-'.substr(md5($owner['workspace']), 0, 8), ['api_key' => 'k']));
    deliver($number, customerWrites(from: $from, id: 'wamid.'.Str::random(10), pnid: $number->external_id, minutesAgo: $minutesAgo));
    $conversation = inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->assertOk()->json('data.0.id');

    return [...$owner, 'number' => $number, 'conversation' => (string) $conversation];
}

/**
 * What inbox:wake-snoozed does on each shard. Its owner connection can't see the test's uncommitted rows, so the
 * workspace's own connection reads as the owner for a moment (inside the test's transaction), then wakes as the app.
 */
function wakeSnoozed(string $ws): int
{
    $db = shardOf($ws);
    $appRole = (string) config('database.connections.pgsql.role');
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    $due = app(WakeSnoozed::class)->due($db, 100);
    $db->statement('set role "'.$appRole.'"');
    $woken = 0;
    foreach ($due as $workspaceId => $ids) {
        $woken += app(WakeSnoozed::class)->wake($workspaceId, $ids);
    }

    return $woken;
}

/**
 * Changes a plan of the catalogue (`billing_plans`) for a test, as HQ would (the cache generation bumped). Subscriptions
 * take the new terms when their next term begins.
 *
 * @param  array<string, int|string|bool>  $changes
 */
function setPlan(string $key, array $changes): void
{
    Catalog::table('billing_plans')->where('key', $key)->update($changes);
    Plans::invalidate();
}

/**
 * Confirmation power-ups (WP19): a workspace with a fake number and the confirmation engine on, plus any settings.
 *
 * @param  array<string, mixed>  $settings
 * @return array{owner: array{user: User, workspace: string, headers: array<string, string>}, ws: string, number: WhatsAppNumber}
 */
function confirmationWorkspace(string $name = 'Powerups Store', array $settings = [], string $pnid = 'PNID-1'): array
{
    $owner = ownerWithWorkspace($name);
    $number = app(TenantContext::class)->run($owner['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, $pnid, ['api_key' => 'k']));
    inboxAs($owner['headers'])->putJson('/v1/confirmation/settings', [
        'enabled' => true, 'template_name' => 'order_confirmation', 'template_language' => 'ar',
        'reminder_after_minutes' => 60, 'max_reminders' => 1, 'escalate_after_minutes' => 60, ...$settings,
    ])->assertOk();

    return ['owner' => $owner, 'ws' => $owner['workspace'], 'number' => $number];
}

/** A cash-on-delivery order from a store (950 EGP: 900 + 50 shipping). */
function powerupOrder(string $externalId, string $phone = '01012345678', string $raw = '12 شارع التحرير، الدقي، الجيزة', string $payment = 'cod', int $price = 90000): OrderInput
{
    return new OrderInput(OrderSource::Shopify, $externalId, '#'.$externalId, $phone, 'Mona', new Address(raw: $raw),
        [new OrderItemInput('فستان', 1, $price, 'DRESS-1')], now(), shipping: 5000, paymentMethod: $payment);
}

/** The customer taps a quick-reply button. */
function tapButton(WhatsAppNumber $number, string $payload, string $from = '201012345678', ?string $id = null): void
{
    deliver($number, CloudApi::wrap($number->external_id, [
        'messages' => [['from' => $from, 'id' => $id ?? 'wamid.'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'button', 'button' => ['text' => 'x', 'payload' => $payload]]],
    ]));
}

/**
 * A real Redis queue for this test, with nothing else in it, worked by hand with queueWork() and queueTake(): what
 * happens when several workers run at once can't be seen on the `sync` queue.
 */
function useRedisQueue(): string
{
    $name = 'test-'.Str::lower(Str::random(12));
    config(['queue.default' => 'redis', 'queue.connections.redis.queue' => $name, 'whatsapp.queue' => $name, 'ai.queue' => $name]);
    Queue::connection('redis')->getConnection()->del('campaign-queues', 'campaign-queues:slow', 'campaign-queues:alone', 'campaign-queues:way',
        'queues:long', 'queues:long:delayed', 'queues:long:reserved', 'queues:long:notify', 'queue-workers', 'queue-workers:long');

    return $name;
}

/** Takes a job off the queue like a worker that is about to run it (run it with queueRun(), or never: a killed worker). */
function queueTake(): ?Job
{
    return Queue::connection('redis')->pop();
}

/** One worker runs what is due, up to $jobs, as `queue:work` does (retries, failures, scoped services). Returns how many it took. */
function queueWork(int $jobs = 50): int
{
    for ($done = 0; $done < $jobs; $done++) {
        $job = queueTake();
        if ($job === null) {
            break;
        }
        queueRun($job);
    }

    return $done;
}

/** Runs a job taken with queueTake() to its end, retries and failure included. */
function queueRun(Job $job): void
{
    app()->forgetScopedInstances();
    try {
        app('queue.worker')->process('redis', $job, new WorkerOptions(maxTries: 3));
    } catch (Throwable) {
        // the worker released or failed the job already
    }
}
