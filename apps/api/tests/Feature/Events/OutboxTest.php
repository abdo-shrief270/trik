<?php

declare(strict_types=1);

use App\Support\Events\Outbox\ConsumedEvents;
use App\Support\Events\Outbox\NullTransport;
use App\Support\Events\Outbox\Outbox;
use App\Support\Events\Outbox\OutboxConsumer;
use App\Support\Events\Outbox\OutboxMessage;
use App\Support\Events\Outbox\OutboxRelay;
use App\Support\Events\Outbox\OutboxTransport;
use App\Support\Events\Outbox\RedpandaTransport;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\Events\OrderConfirmed;
use Modules\Orders\Application\RecordOrder;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;
use Tests\TestCase;

/** Records what the relay hands over; fails while $fail names a workspace. */
final class RecordingTransport implements OutboxTransport
{
    /** @var list<OutboxMessage> */
    public array $sent = [];

    public ?string $fail = null;

    public function name(): string
    {
        return 'recording';
    }

    public function publish(array $messages): void
    {
        if ($messages !== [] && $messages[0]->workspaceId === $this->fail) {
            throw new RuntimeException('broker down');
        }
        array_push($this->sent, ...$messages);
    }
}

final class CountingConsumer extends OutboxConsumer
{
    public int $handled = 0;

    public function consumer(): string
    {
        return 'test.counter';
    }

    public function schemas(): array
    {
        return ['order.confirmed.v1'];
    }

    protected function handle(array $envelope): void
    {
        $this->handled++;
    }
}

/**
 * A workspace and outbox rows committed through the owner connection (the relay lists rows there, outside the test's
 * transaction); removed after the test's transaction has rolled back (a cascade while it holds row locks would wait).
 *
 * @return array{ws: string, org: string}
 */
function committedOutboxWorkspace(TestCase $test, int $events, string $name = 'Outbox'): array
{
    $o = DB::connection('owner');
    $ids = ['org' => (string) Str::uuid7(), 'ws' => (string) Str::uuid7()];
    $o->table('workspaces_organizations')->insert(['id' => $ids['org'], 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    $o->table('workspaces')->insert(['id' => $ids['ws'], 'organization_id' => $ids['org'], 'name' => $name, 'slug' => 'outbox-'.$ids['ws'], 'created_at' => now(), 'updated_at' => now()]);
    foreach (range(1, $events) as $i) {
        $e = new OrderConfirmed($ids['ws'], (string) Str::uuid7(), 'agent');
        $o->table('events_outbox')->insert(['event_id' => $e->eventId, 'workspace_id' => $ids['ws'], 'schema' => 'order.confirmed.v1', 'aggregate_id' => $e->orderId,
            'payload' => json_encode($e->toContract()), 'occurred_at' => $e->occurredAt]);
    }
    $cleanup = function () use ($ids): void {
        DB::connection('owner')->table('workspaces')->where('id', $ids['ws'])->delete(); // cascades to the outbox
        DB::connection('owner')->table('workspaces_organizations')->where('id', $ids['org'])->delete();
    };
    (fn () => $this->beforeApplicationDestroyed($cleanup))->call($test);

    return $ids;
}

beforeEach(function (): void {
    $this->owner = ownerWithWorkspace('Outbox Store');
    $this->ws = $this->owner['workspace'];
    $this->ctx = app(TenantContext::class);
});

it('writes order.confirmed to the outbox in the confirmation\'s transaction, only where the feature is on', function (): void {
    Event::fake([OrderConfirmed::class]);
    $first = $this->ctx->run($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('o-1'))->id);
    $second = $this->ctx->run($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('o-2'))->id);

    inboxAs($this->owner['headers'])->postJson("/v1/orders/{$first}/confirm")->assertOk();
    expect($this->ctx->run($this->ws, fn () => DB::table('events_outbox')->count()))->toBe(0); // off: nothing, as before

    config(['trik.features.outbox' => $this->ws]);
    inboxAs($this->owner['headers'])->postJson("/v1/orders/{$second}/confirm")->assertOk();
    inboxAs($this->owner['headers'])->postJson("/v1/orders/{$second}/confirm")->assertOk(); // idempotent: no second event

    $rows = $this->ctx->run($this->ws, fn () => DB::table('events_outbox')->get());
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->schema)->toBe('order.confirmed.v1')
        ->and($rows[0]->aggregate_id)->toBe($second)
        ->and($rows[0]->published_at)->toBeNull();
    $payload = json_decode($rows[0]->payload, true);
    expect($payload['data'])->toEqual(['order_id' => $second, 'channel' => 'agent', 'confirmed_by' => $this->owner['user']->id])
        ->and($payload['event_id'])->toBe($rows[0]->event_id);
    // the in-process event is the same one, with the same id (listeners and consumers agree on it)
    Event::assertDispatched(OrderConfirmed::class, fn (OrderConfirmed $e): bool => $e->eventId === $rows[0]->event_id);
});

it('writes nothing when the change rolls back', function (): void {
    config(['trik.features.outbox' => 'all']);
    $event = new OrderConfirmed($this->ws, (string) Str::uuid7(), 'agent');

    $this->ctx->run($this->ws, function () use ($event): void {
        try {
            DB::transaction(function () use ($event): void {
                app(Outbox::class)->record($event);
                throw new RuntimeException('the change failed');
            });
        } catch (RuntimeException) {
        }
        expect(DB::table('events_outbox')->count())->toBe(0);
    });
});

it('keeps each workspace\'s rows to itself (row-level security)', function (): void {
    config(['trik.features.outbox' => 'all']);
    $other = ownerWithWorkspace('Other Store')['workspace'];
    $this->ctx->run($this->ws, fn () => DB::transaction(fn () => app(Outbox::class)->record(new OrderConfirmed($this->ws, (string) Str::uuid7(), 'agent'))));

    expect($this->ctx->run($other, fn () => DB::table('events_outbox')->count()))->toBe(0)
        ->and($this->ctx->run($this->ws, fn () => DB::table('events_outbox')->count()))->toBe(1);
    // and a workspace can't write another's event
    expect(fn () => $this->ctx->run($other, fn () => DB::transaction(fn () => app(Outbox::class)->record(new OrderConfirmed($this->ws, (string) Str::uuid7(), 'agent')))))
        ->toThrow(QueryException::class);
});

it('relays in order per workspace, stamps what went out, and retries a failed workspace without holding up the others', function (): void {
    $a = committedOutboxWorkspace($this, 3, 'A');
    $b = committedOutboxWorkspace($this, 2, 'B');
    $transport = new RecordingTransport;
    $transport->fail = $b['ws'];
    app()->instance(OutboxTransport::class, $transport);

    $result = app(OutboxRelay::class)->relayOnce(100);

    expect($result['published'])->toBe(3)->and($result['failed'])->toBe(2)
        ->and(array_map(fn (OutboxMessage $m): string => $m->workspaceId, $transport->sent))->toBe([$a['ws'], $a['ws'], $a['ws']]);
    $seqs = array_map(fn (OutboxMessage $m): int => $m->seq, $transport->sent);
    expect($seqs)->toBe(collect($seqs)->sort()->values()->all()); // oldest first

    $this->ctx->run($a['ws'], fn () => expect(DB::table('events_outbox')->whereNull('published_at')->count())->toBe(0));
    $failed = $this->ctx->run($b['ws'], fn () => DB::table('events_outbox')->get());
    expect($failed->pluck('published_at')->filter()->all())->toBe([])
        ->and($failed->pluck('attempts')->unique()->values()->all())->toBe([1])
        ->and($failed[0]->last_error)->toBe('broker down');

    // the broker is back: the same rows go out, in order; nothing is sent twice from A
    $transport->fail = null;
    $transport->sent = [];
    $this->artisan('trik:outbox:relay', ['--seconds' => 0])->assertSuccessful()->expectsOutputToContain('published 2, failed 0');
    expect(array_map(fn (OutboxMessage $m): string => $m->workspaceId, $transport->sent))->toBe([$b['ws'], $b['ws']]);
});

it('does not let a failing workspace with a full page of rows hold back the rest of the shard', function (): void {
    $stuck = committedOutboxWorkspace($this, 4, 'Stuck'); // older rows: the whole first page
    $next = committedOutboxWorkspace($this, 2, 'Next');
    $transport = new RecordingTransport;
    $transport->fail = $stuck['ws'];
    app()->instance(OutboxTransport::class, $transport);

    $result = app(OutboxRelay::class)->relayOnce(4);

    expect($result['failed'])->toBe(4)->and($result['published'])->toBe(2)
        ->and(array_map(fn (OutboxMessage $m): string => $m->workspaceId, $transport->sent))->toBe([$next['ws'], $next['ws']]);
    // the stuck workspace keeps its rows, in order, for the next run
    $this->ctx->run($stuck['ws'], fn () => expect(DB::table('events_outbox')->whereNull('published_at')->count())->toBe(4));
});

it('reports the backlog and prunes old published rows', function (): void {
    $a = committedOutboxWorkspace($this, 2, 'Backlog');
    DB::connection('owner')->table('events_outbox')->where('workspace_id', $a['ws'])->update(['created_at' => now()->subMinutes(5)]);

    $backlog = app(OutboxRelay::class)->backlog();
    expect($backlog[1]['pending'])->toBeGreaterThanOrEqual(2)->and($backlog[1]['oldest_seconds'])->toBeGreaterThanOrEqual(299);
    $this->artisan('trik:outbox:status')->assertSuccessful()->expectsOutputToContain('Transport: log');

    DB::connection('owner')->table('events_outbox')->where('workspace_id', $a['ws'])->update(['published_at' => now()->subDays(8)]);
    $this->artisan('trik:outbox:prune', ['--days' => 7])->assertSuccessful();
    expect(DB::connection('owner')->table('events_outbox')->where('workspace_id', $a['ws'])->count())->toBe(0);
});

it('lets a consumer handle each event once', function (): void {
    $consumer = new CountingConsumer;
    $envelope = (new OrderConfirmed($this->ws, (string) Str::uuid7(), 'whatsapp'))->toContract();

    expect($consumer->consume($envelope))->toBeTrue()
        ->and($consumer->consume($envelope))->toBeFalse() // a redelivery
        ->and($consumer->handled)->toBe(1)
        ->and($consumer->consume([...$envelope, 'schema' => 'deposit.paid.v1', 'event_id' => (string) Str::uuid7()]))->toBeFalse(); // not its schema
    expect(fn () => $consumer->consume(['schema' => 'order.confirmed.v1']))->toThrow(InvalidArgumentException::class);

    // a handler that fails leaves no mark: the redelivery runs it again
    $marks = fn () => $this->ctx->run($this->ws, fn () => DB::table('events_consumed')->count());
    $id = (string) Str::uuid7();
    expect(fn () => $this->ctx->run($this->ws, fn () => app(ConsumedEvents::class)->once('test.failing', $this->ws, $id, fn () => throw new RuntimeException('no'))))->toThrow(RuntimeException::class);
    expect($marks())->toBe(1);
});

it('publishes to the Redpanda HTTP proxy, keyed by aggregate, and fails on a refused record', function (): void {
    config(['trik.outbox.redpanda.proxy_url' => 'http://redpanda.test:8082', 'trik.outbox.redpanda.username' => 'trik', 'trik.outbox.redpanda.password' => 'pw']);
    Http::fake([
        'redpanda.test:8082/topics/trik.order.confirmed' => Http::sequence()
            ->push(['offsets' => [['partition' => 0, 'offset' => 1], ['partition' => 0, 'offset' => 2]]])
            ->push(['offsets' => [['partition' => 0, 'offset' => -1, 'error_code' => 50003, 'error' => 'too large']]]),
    ]);
    $message = fn (int $seq, string $order): OutboxMessage => new OutboxMessage($seq, (string) Str::uuid7(), 'order.confirmed.v1', $this->ws, $order,
        (string) json_encode((new OrderConfirmed($this->ws, $order, 'agent'))->toContract()));

    (new RedpandaTransport)->publish([$message(1, 'order-1'), $message(2, 'order-2')]);
    Http::assertSent(fn (Request $r): bool => $r->url() === 'http://redpanda.test:8082/topics/trik.order.confirmed'
        && $r->hasHeader('Content-Type', 'application/vnd.kafka.json.v2+json')
        && $r->hasHeader('Authorization')
        && array_column($r->data()['records'], 'key') === ['order-1', 'order-2']
        && $r->data()['records'][0]['value']['schema'] === 'order.confirmed.v1');

    expect(fn () => (new RedpandaTransport)->publish([$message(3, 'order-3')]))->toThrow(RuntimeException::class, 'error 50003');
    config(['trik.outbox.redpanda.proxy_url' => '']);
    expect(fn () => (new RedpandaTransport)->publish([$message(4, 'order-4')]))->toThrow(RuntimeException::class, 'REDPANDA_PROXY_URL');
});

it('binds the transport from config', function (): void {
    config(['trik.outbox.transport' => 'null']);
    expect(app(OutboxTransport::class))->toBeInstanceOf(NullTransport::class);
    config(['trik.outbox.transport' => 'redpanda']);
    expect(app(OutboxTransport::class))->toBeInstanceOf(RedpandaTransport::class);
});

it('writes on the workspace\'s own shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2, 'trik.features.outbox' => 'all']);
    try {
        $owner = User::factory()->create();
        $ws = app(CreateWorkspace::class)->handle('Shard Two', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
        expect(shardOf($ws)->getName())->toBe('shard_2');
        $event = new OrderConfirmed($ws, (string) Str::uuid7(), 'agent');
        inWs($ws, fn () => DB::transaction(fn () => app(Outbox::class)->record($event)));

        expect(inWs($ws, fn (): bool => shardOf($ws)->table('events_outbox')->where('event_id', $event->eventId)->exists()))->toBeTrue()
            ->and(DB::connection('pgsql')->table('events_outbox')->where('event_id', $event->eventId)->exists())->toBeFalse();
    } finally {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});
