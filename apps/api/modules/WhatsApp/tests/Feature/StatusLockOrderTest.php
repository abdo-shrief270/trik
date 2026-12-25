<?php

declare(strict_types=1);

use App\Support\Sharding\Shards;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Two workers apply statuses of the same messages at the same time: each is a process of its own with its own connection
 * to PostgreSQL, so their rows are committed through the owner's connection and removed afterwards, as in IngestTest.
 */
beforeEach(function (): void {
    [$this->org, $this->ws, $this->number, $this->broadcast] = array_map(fn (): string => (string) Str::uuid7(), range(1, 4));
    $shard = config('shards.placement') ?? app(Shards::class)->ids()[0];
    $this->owner = fn (): Connection => DB::connection(app(Shards::class)->owner($shard));
    $this->databases = array_unique(['owner', app(Shards::class)->owner($shard)]);
    foreach ($this->databases as $name) {
        DB::connection($name)->table('workspaces_organizations')->insert(['id' => $this->org, 'name' => 'Locks', 'created_at' => now(), 'updated_at' => now()]);
        DB::connection($name)->table('workspaces')->insert(['id' => $this->ws, 'organization_id' => $this->org, 'name' => 'Locks', 'slug' => 'locks-'.$this->ws, 'shard' => $shard, 'created_at' => now(), 'updated_at' => now()]);
    }
    ($this->owner)()->table('whatsapp_numbers')->insert(['id' => $this->number, 'workspace_id' => $this->ws, 'provider' => 'meta_cloud', 'external_id' => 'locks-'.$this->number, 'credentials' => encrypt([]), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $this->workers = [];
});

afterEach(function (): void {
    foreach ($this->workers as [$process]) {
        proc_terminate($process);
        proc_close($process);
    }
    while (($this->owner)()->transactionLevel() > 0) {
        ($this->owner)()->rollBack();
    }
    foreach ($this->databases as $name) {
        DB::connection($name)->table('workspaces')->where('id', $this->ws)->delete(); // cascades
        DB::connection($name)->table('workspaces_organizations')->where('id', $this->org)->delete();
    }
});

/**
 * A worker that applies one batch, once: the queue's job would try again and hide a deadlock. It says how many
 * events came of it, or the error.
 *
 * @param  list<string>  $ids  the messages' ids, in the order of their statuses in the batch
 * @return array{0: resource, 1: array<int, resource>} the process and its pipes
 */
function slWorker(array $ids): array
{
    $process = proc_open([PHP_BINARY, '-r', <<<'PHP'
        require 'vendor/autoload.php';
        (require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        [, $ws, $number, $ids] = $argv;
        $events = array_map(fn (string $id) => new Modules\WhatsApp\Infrastructure\Models\WebhookEvent(['number_id' => $number, 'provider' => 'meta_cloud',
            'payload' => Modules\WhatsApp\Tests\Fixtures\CloudApi::status($id, 'delivered', timestamp: time())]), explode(',', $ids));
        try {
            app(App\Support\Tenancy\TenantContext::class)->run($ws, function () use ($events, $ws): void {
                Illuminate\Support\Facades\DB::statement("set application_name = 'locks-{$ws}'");
                echo count(Illuminate\Support\Facades\DB::transaction(fn () => app(Modules\WhatsApp\Application\WebhookBatchProcessor::class)->process($events, $ws)));
            });
        } catch (Throwable $e) {
            echo $e->getMessage();
        }
        PHP, '--', test()->ws, test()->number, implode(',', $ids)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), [
        ...getenv(), 'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
    ]);
    expect($process)->not->toBeFalse();

    return [$process, $pipes];
}

/** How many of the workers wait for a row that somebody else holds. */
function slWaiting(): int
{
    $db = (test()->owner)();
    $db->select('select pg_stat_clear_snapshot()'); // a transaction sees the same activity until then

    return (int) $db->scalar("select count(*) from pg_stat_activity where application_name = ? and wait_event_type = 'Lock'", ['locks-'.test()->ws]);
}

it('applies statuses of the same messages in two workers without a deadlock', function (string $table, int $events): void {
    $db = ($this->owner)();
    // enough others that PostgreSQL looks each message up, in the order of the batch, as it does with a table of real size
    $all = array_map(fn (int $i): string => "wamid.LOCK{$i}", range(1, 3000));
    $rows = array_map(fn (string $id): array => ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'number_id' => $this->number, 'provider_message_id' => $id,
        'contact_phone' => '201012345678', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()]
        + ($table === 'whatsapp_messages' ? ['direction' => 'out', 'type' => 'text', 'body' => '{}'] : ['broadcast_id' => $this->broadcast, 'template' => 'sale']), $all);
    foreach (array_chunk($rows, 1000) as $chunk) {
        $db->table($table)->insert($chunk);
    }
    $db->statement("analyze {$table}");
    $ids = array_slice($all, 0, 3);

    // a third session holds the message in the middle: each worker takes what comes before it and stops there. When the
    // two come from opposite ends, each now holds the row that the other one needs next
    $db->beginTransaction();
    $db->select("select 1 from {$table} where id = ? for update", [$rows[1]['id']]);
    $this->workers = [slWorker($ids), slWorker(array_reverse($ids))];
    for ($until = microtime(true) + 20; slWaiting() < 2 && microtime(true) < $until; usleep(20_000));
    expect(slWaiting())->toBe(2);
    $db->commit();

    $said = array_map(fn (array $worker): string => stream_get_contents($worker[1][1]).stream_get_contents($worker[1][2]), $this->workers);
    sort($said);
    expect($said)->toBe(['0', (string) $events]) // whoever came second found nothing left to move: each change counts once
        ->and($db->table($table)->where('workspace_id', $this->ws)->where('status', 'delivered')->pluck('provider_message_id')->sort()->values()->all())->toBe($ids);
})->with(['messages' => ['whatsapp_messages', 3], 'a campaign' => ['whatsapp_broadcast_sends', 1]]);
