<?php

declare(strict_types=1);

use App\Support\Sharding\Shards;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Two workers apply the same messages, or statuses of the same messages, at the same time: each is a process of its own with its own connection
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
 * @param  list<string>  $ids  the messages' ids, in the order of the batch
 * @param  bool  $inbound  customers' messages with these ids, not statuses
 * @return array{0: resource, 1: array<int, resource>} the process and its pipes
 */
function slWorker(array $ids, bool $inbound = false): array
{
    $process = proc_open([PHP_BINARY, '-r', <<<'PHP'
        require 'vendor/autoload.php';
        (require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        [, $ws, $number, $ids, $inbound] = $argv;
        $events = array_map(fn (string $id) => new Modules\WhatsApp\Infrastructure\Models\WebhookEvent(['number_id' => $number, 'provider' => 'meta_cloud',
            'payload' => $inbound === '1' ? Modules\WhatsApp\Tests\Fixtures\CloudApi::inboundText(messageId: $id)
                : Modules\WhatsApp\Tests\Fixtures\CloudApi::status($id, 'delivered', timestamp: time())]), explode(',', $ids));
        try {
            app(App\Support\Tenancy\TenantContext::class)->run($ws, function () use ($events, $ws): void {
                Illuminate\Support\Facades\DB::statement("set application_name = 'locks-{$ws}'");
                echo count(Illuminate\Support\Facades\DB::transaction(fn () => app(Modules\WhatsApp\Application\WebhookBatchProcessor::class)->process($events, $ws)));
            });
        } catch (Throwable $e) {
            echo $e->getMessage();
        }
        PHP, '--', test()->ws, test()->number, implode(',', $ids), $inbound ? '1' : '0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), [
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

/**
 * Lets the workers go once both wait, and gives what each said.
 *
 * @return list<string>
 */
function slSaid(Closure $go): array
{
    for ($until = microtime(true) + 20; slWaiting() < 2 && microtime(true) < $until; usleep(20_000));
    expect(slWaiting())->toBe(2);
    $go();
    $said = array_map(fn (array $worker): string => stream_get_contents($worker[1][1]).stream_get_contents($worker[1][2]), test()->workers);
    sort($said);

    return $said;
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

    // a third session makes the message in the middle read, and holds it: each worker takes what comes before it and stops there. When the
    // two come from opposite ends, each now holds the row that the other one needs next
    $db->beginTransaction();
    $db->table($table)->where('id', $rows[1]['id'])->update(['status' => 'read', 'read_at' => now()]);
    $this->workers = [slWorker($ids), slWorker(array_reverse($ids))];
    expect(slSaid(fn () => $db->commit()))->toBe(['0', (string) $events]) // whoever came second found nothing left to move: each change counts once, and what is read stays read
        ->and($db->table($table)->where('workspace_id', $this->ws)->whereIn('provider_message_id', $ids)->pluck('status', 'provider_message_id')->sortKeys()->all())
        ->toBe([$ids[0] => 'delivered', $ids[1] => 'read', $ids[2] => 'delivered']);
})->with(['messages' => ['whatsapp_messages', 2], 'a campaign' => ['whatsapp_broadcast_sends', 1]]);

it('counts for the same campaigns in two workers without a deadlock', function (): void {
    $db = ($this->owner)();
    // enough others that PostgreSQL looks each campaign up, in the order of the batch
    $campaigns = array_map(fn (): string => (string) Str::uuid7(), range(1, 3000));
    foreach (array_chunk($campaigns, 1000) as $chunk) {
        $db->table('whatsapp_broadcast_stats')->insert(array_map(fn (string $id): array => ['broadcast_id' => $id, 'workspace_id' => $this->ws, 'number_id' => $this->number, 'sent' => 2], $chunk));
    }
    $db->statement('analyze whatsapp_broadcast_stats');
    // messages of their own: the first worker's go through the three campaigns forwards, the second one's backwards
    $db->table('whatsapp_broadcast_sends')->insert(array_map(fn (int $i, int $campaign): array => ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'number_id' => $this->number,
        'broadcast_id' => $campaigns[$campaign], 'provider_message_id' => "wamid.COUNT{$i}", 'contact_phone' => '201012345678', 'template' => 'sale', 'status' => 'sent', 'created_at' => now()],
        range(1, 6), [0, 1, 2, 2, 1, 0]));

    $db->beginTransaction();
    $db->select('select 1 from whatsapp_broadcast_stats where broadcast_id = ? for update', [$campaigns[1]]);
    $this->workers = [slWorker(['wamid.COUNT1', 'wamid.COUNT2', 'wamid.COUNT3']), slWorker(['wamid.COUNT4', 'wamid.COUNT5', 'wamid.COUNT6'])];
    expect(slSaid(fn () => $db->commit()))->toBe(['3', '3']);
    $stats = $db->table('whatsapp_broadcast_stats')->whereIn('broadcast_id', array_slice($campaigns, 0, 3))->get(['sent', 'delivered']);
    expect($stats->map(fn (stdClass $s): array => [$s->sent, $s->delivered])->all())->toBe([[0, 2], [0, 2], [0, 2]]);
});

it('stores the same messages once from two workers without a deadlock', function (): void {
    $db = ($this->owner)();
    $ids = ['wamid.SAME1', 'wamid.SAME2', 'wamid.SAME3'];

    // the third session has the one in the middle, and gives it back
    $db->beginTransaction();
    $db->table('whatsapp_inbound_keys')->insert(['number_id' => $this->number, 'provider_message_id' => $ids[1], 'workspace_id' => $this->ws]);
    $this->workers = [slWorker($ids, true), slWorker(array_reverse($ids), true)];
    expect(slSaid(fn () => $db->rollBack()))->toBe(['0', '3'])
        ->and($db->table('whatsapp_messages')->where('workspace_id', $this->ws)->pluck('provider_message_id')->sort()->values()->all())->toBe($ids);
});
