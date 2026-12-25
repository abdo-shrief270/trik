<?php

declare(strict_types=1);

use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;

/*
 * What the Go writer may do in the database (ADR 0017), and who wakes the drain. Another session has to see the rows, so
 * they are committed through the owner's connection and removed afterwards, as in SweepTest.
 */
beforeEach(function (): void {
    $this->org = (string) Str::uuid7();
    $this->ws = [(string) Str::uuid7(), (string) Str::uuid7()];
    $this->number = [(string) Str::uuid7(), (string) Str::uuid7()];
    $shard = config('shards.placement') ?? app(Shards::class)->ids()[0];
    $this->owner = fn (): Connection => DB::connection(app(Shards::class)->owner($shard));
    $databases = array_unique(['owner', app(Shards::class)->owner($shard)]);
    foreach ($databases as $name) {
        DB::connection($name)->table('workspaces_organizations')->insert(['id' => $this->org, 'name' => 'Ingest', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($this->ws as $ws) {
            DB::connection($name)->table('workspaces')->insert(['id' => $ws, 'organization_id' => $this->org, 'name' => 'Ingest', 'slug' => 'ingest-'.$ws, 'shard' => $shard, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
    foreach ($this->ws as $i => $ws) {
        ($this->owner)()->table('whatsapp_numbers')->insert(['id' => $this->number[$i], 'workspace_id' => $ws, 'provider' => 'meta_cloud', 'external_id' => 'ingest-'.$this->number[$i], 'credentials' => encrypt([]), 'status' => 'active', 'created_at' => now()->subDay(), 'updated_at' => now()]);
    }
    $this->databases = $databases;
});

afterEach(function (): void {
    foreach ($this->databases as $name) {
        DB::connection($name)->table('workspaces')->whereIn('id', $this->ws)->delete(); // cascades
        DB::connection($name)->table('workspaces_organizations')->where('id', $this->org)->delete();
    }
});

/** @param list<array{0: string, 1: string, 2: string, 3?: string, 4?: string}> $rows id, workspace, number, payload, received at */
function ingest(Connection $db, array $rows, bool $onlyStatuses = false): array
{
    $list = fn (int $i, string $default = ''): string => '{'.implode(',', array_map(fn (array $r): string => '"'.addcslashes((string) ($r[$i] ?? $default), '"\\').'"', $rows)).'}';
    $answer = $db->scalar('select array_to_json(whatsapp_ingest_store(?::uuid[], ?::uuid[], ?::uuid[], ?::timestamptz[], ?::text[], ?))', [$list(0), $list(1), $list(2), $list(4, '2027-01-01 10:00:00.123456+00'), $list(3, '{}'), $onlyStatuses ? 'true' : 'false']);

    return json_decode((string) $answer, true);
}

it('stores a delivery only for the workspace that has the number, and only once', function (): void {
    $db = ($this->owner)();
    [$a, $b] = $this->ws;
    [$na, $nb] = $this->number;
    $rows = [
        [$first = (string) Str::uuid7(), $a, $na, '{"n":1}'],
        [(string) Str::uuid7(), $a, $nb], // another workspace's number
        [(string) Str::uuid7(), $b, $nb],
        [(string) Str::uuid7(), $b, (string) Str::uuid7()],
    ];

    expect(ingest($db, $rows, onlyStatuses: true))->toBe(['stored', 'refused', 'stored', 'refused'])
        ->and(ingest($db, $rows))->toBe(['repeated', 'refused', 'repeated', 'refused']);

    $stored = $db->table('whatsapp_webhook_events')->whereIn('workspace_id', $this->ws)->orderBy('id')->get(['id', 'workspace_id', 'number_id', 'provider', 'only_statuses', 'attempts', 'processed_at', DB::raw('payload::text as payload'), DB::raw('created_at::text as created_at')]);
    expect($stored)->toHaveCount(2)
        ->and((array) $stored[0])->toEqual(['id' => $first, 'workspace_id' => $a, 'number_id' => $na, 'provider' => 'meta_cloud', 'only_statuses' => true, 'attempts' => 0, 'processed_at' => null, 'payload' => '{"n": 1}', 'created_at' => '2027-01-01 10:00:00.123456+00']);
});

it('refuses a number that is disconnected, on the seller\'s own app, on another provider or not there yet', function (array $change): void {
    $db = ($this->owner)();
    $db->table('whatsapp_numbers')->where('id', $this->number[0])->update($change);

    expect(ingest($db, [[(string) Str::uuid7(), $this->ws[0], $this->number[0]]]))->toBe(['refused']);
})->with([
    'disconnected' => [['status' => 'disconnected']],
    'another provider' => [['provider' => '360dialog']],
    'connected after the message came' => [['created_at' => '2027-01-01 10:02:00+00']],
]);

it('refuses a number whose own app has delivered, and takes it until then', function (): void {
    $db = ($this->owner)();
    $app = (string) Str::uuid7();
    $db->table('whatsapp_meta_apps')->insert(['id' => $app, 'workspace_id' => $this->ws[0], 'app_id' => '1', 'credentials' => encrypt([])]);
    $db->table('whatsapp_numbers')->where('id', $this->number[0])->update(['meta_app_id' => $app]);
    expect(ingest($db, [[(string) Str::uuid7(), $this->ws[0], $this->number[0]]]))->toBe(['stored']);

    $db->table('whatsapp_numbers')->where('id', $this->number[0])->update(['own_app_verified_at' => now()]);
    expect(ingest($db, [[(string) Str::uuid7(), $this->ws[0], $this->number[0]]]))->toBe(['refused']);
});

it('stores nothing of a batch with a payload the database can\'t read', function (string $payload): void {
    $db = ($this->owner)();
    $rows = [[(string) Str::uuid7(), $this->ws[0], $this->number[0]], [(string) Str::uuid7(), $this->ws[0], $this->number[0], $payload]];

    expect(fn () => ingest($db, $rows))->toThrow(QueryException::class)
        ->and($db->table('whatsapp_webhook_events')->where('workspace_id', $this->ws[0])->count())->toBe(0);
})->with(['not JSON' => '{', 'a NUL character' => '"\u0000"']);

it('lets trik_ingest call its functions and touch nothing else', function (): void {
    $db = ($this->owner)();

    // a new function for the Go services is added here on purpose, never by accident
    $allowed = $db->table('pg_proc as p')->join('pg_namespace as n', 'n.oid', '=', 'p.pronamespace')->where('n.nspname', 'public')->where('p.prosecdef', true)
        ->whereRaw("has_function_privilege('trik_ingest', p.oid, 'execute')")->orderBy('p.proname')->pluck('p.proname')->all();
    expect($allowed)->toBe(['whatsapp_ingest_store', 'whatsapp_webhook_route_trik_app', 'whatsapp_webhook_route_trik_waba']);

    // a temporary table named as one of ours must never stand before it: what is in it would run as the owner
    $paths = $db->table('pg_proc as p')->join('pg_namespace as n', 'n.oid', '=', 'p.pronamespace')->where('n.nspname', 'public')->whereIn('p.proname', [...$allowed, 'whatsapp_ingest_waiting'])
        ->selectRaw("array_to_string(p.proconfig, ';') as path")->pluck('path')->unique()->all();
    expect($paths)->toBe(['search_path=pg_catalog, public, pg_temp']);

    $tables = $db->select("select c.relname from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relkind in ('r', 'p', 'v', 'm', 'S') and has_table_privilege('trik_ingest', c.oid, 'select, insert, update, delete, truncate, references, trigger')");
    expect($tables)->toBe([]);

    $db->transaction(function () use ($db): void {
        $db->statement('grant trik_ingest to current_user');
        $db->statement('set local role trik_ingest');
        expect(ingest($db, [[(string) Str::uuid7(), $this->ws[0], $this->number[0]]]))->toBe(['stored'])
            ->and(fn () => $db->transaction(fn () => $db->select('select 1 from whatsapp_webhook_events')))->toThrow(QueryException::class, 'permission denied');
    });
});

it('wakes the drain of each workspace that got something', function (): void {
    Queue::fake();
    $db = ($this->owner)();
    $shard = app(ShardDirectory::class)->of($this->ws[0]);
    // sessions outside the test's transaction: a LISTEN counts from the commit
    foreach (app(Shards::class)->appConnections() as $name) {
        DB::purge($name);
    }

    // stored while nobody listened: found at the start
    ingest($db, [[(string) Str::uuid7(), $this->ws[0], $this->number[0], '{}', now()->toIso8601String()]]);
    $this->artisan('whatsapp:wake', ['--max-time' => 0.4])->assertSuccessful();
    Queue::assertPushed(ProcessWebhookEvents::class, fn (ProcessWebhookEvents $job): bool => $job->workspaceId === $this->ws[0]);
    Queue::assertNotPushed(ProcessWebhookEvents::class, fn (ProcessWebhookEvents $job): bool => $job->workspaceId === $this->ws[1]);

    // and while it listens: another process stores for the second workspace a moment after the start
    $config = config('database.connections.'.app(Shards::class)->owner($shard));
    $writer = proc_open([PHP_BINARY, '-r', <<<'PHP'
        [, $dsn, $user, $password, $id, $ws, $number] = $argv;
        $db = new PDO($dsn, $user, $password);
        usleep(900_000);
        $db->prepare("select whatsapp_ingest_store(array[?]::uuid[], array[?]::uuid[], array[?]::uuid[], array[now()], array['{}'], false)")->execute([$id, $ws, $number]);
        PHP, '--', "pgsql:host={$config['host']};port={$config['port']};dbname={$config['database']}", $config['username'], $config['password'], (string) Str::uuid7(), $this->ws[1], $this->number[1]], [], $pipes);
    $this->artisan('whatsapp:wake', ['--max-time' => 2.5])->assertSuccessful();
    expect(proc_close($writer))->toBe(0);
    Queue::assertPushed(ProcessWebhookEvents::class, fn (ProcessWebhookEvents $job): bool => $job->workspaceId === $this->ws[1]);
});
