<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Confirmation\Application\Jobs\HandleReply;
use Modules\Confirmation\Domain\ReplyAction;
use Modules\Orders\Application\RecordOrder;
use Modules\WhatsApp\Application\DeliveryKind;
use Modules\WhatsApp\Application\Events\MessageReceived;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\Reactions;
use Modules\WhatsApp\Application\WebhookBatchProcessor;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * What a message sets off is stored with it: a "confirm" is never in the inbox without being handled, whatever happens to
 * the worker or to one listener. NumberLockTest kills real workers in between.
 */
beforeEach(function (): void {
    useRedisQueue();
    $this->shop = confirmationWorkspace();
    [$this->ws, $this->number] = [$this->shop['ws'], $this->shop['number']];
    $this->order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('9001')))->id;
    $this->run = inWs($this->ws, fn () => (string) DB::table('confirmation_runs')->value('id'));
    while (queueWork() > 0);
    $this->status = fn (): string => (string) inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $this->order)->value('status'));
    $this->left = fn (): int => inWs($this->ws, fn () => DB::table('whatsapp_reactions')->count());
    $this->taps = fn (ReplyAction $action, int $at): WebhookEvent => inWs($this->ws, function () use ($action, $at): WebhookEvent {
        $payload = CloudApi::wrap('PNID-1', ['messages' => [['from' => '201012345678', 'id' => 'wamid.'.Str::random(12), 'timestamp' => (string) $at,
            'type' => 'button', 'button' => ['text' => $action->value, 'payload' => $action->payload($this->run)]]]]);

        return WebhookEvent::query()->create(['number_id' => $this->number->id, 'provider' => Provider::Fake, 'payload' => $payload, 'only_statuses' => DeliveryKind::statusesOnly($payload)]);
    });
    // a worker stores the deliveries and dies before the queue has what they set off
    $this->dies = fn (WebhookEvent ...$events) => inWs($this->ws, fn () => DB::transaction(function () use ($events): void {
        app(Reactions::class)->of($this->number->id, fn (): array => app(WebhookBatchProcessor::class)->process(array_values($events), $this->ws));
        WebhookEvent::query()->whereKey(array_column($events, 'id'))->update(['processed_at' => now()]);
    }));
});

it('handles a "confirm" whose worker died right after storing it, before the "cancel" that came next', function (): void {
    ($this->dies)(($this->taps)(ReplyAction::Confirm, time() - 5));
    expect(($this->left)())->toBe(1)->and(queueWork())->toBe(0)->and(($this->status)())->not->toBe('confirmed');

    ($this->taps)(ReplyAction::Cancel, time() - 3);
    inWs($this->ws, fn () => ProcessWebhookEvents::dispatchSync($this->ws));
    queueWork();
    expect(($this->status)())->toBe('confirmed')->and(($this->left)())->toBe(0);
});

it('does so, too, when the worker died after the next one had looked what waits', function (): void {
    ($this->taps)(ReplyAction::Cancel, time() - 3);
    $died = false;
    DB::listen(function (QueryExecuted $query) use (&$died): void {
        if (! $died && str_contains($query->sql, 'pg_try_advisory_lock')) { // the number has just become free
            $died = true;
            ($this->dies)(($this->taps)(ReplyAction::Confirm, time() - 5));
        }
    });
    inWs($this->ws, fn () => ProcessWebhookEvents::dispatchSync($this->ws));
    $queued = array_map(fn (string $payload): object => unserialize(json_decode($payload, true)['data']['command']), Queue::connection('redis')->getConnection()->lrange('queues:'.config('queue.connections.redis.queue'), 0, -1));
    $replies = array_values(array_filter($queued, fn (object $job): bool => $job instanceof HandleReply));
    // in the queue before the other one: a fast worker finds "confirm" first
    expect($died)->toBeTrue()->and(($this->left)())->toBe(0)->and(array_column($replies, 'action'))->toBe([ReplyAction::Confirm, ReplyAction::Cancel]);
    queueWork();
    expect(($this->status)())->toBe('confirmed');
});

it('comes back for it when nobody writes again', function (): void {
    ($this->dies)(($this->taps)(ReplyAction::Confirm, time() - 5));
    inWs($this->ws, function (): void {
        ProcessWebhookEvents::wake($this->ws); // as when the tap was stored
    });
    queueTake(); // the dead worker's own job
    $this->travel(4)->seconds();
    queueWork(1);
    expect(($this->left)())->toBe(0);
    queueWork();
    expect(($this->status)())->toBe('confirmed');
});

it('queues it once, also when the row that says so outlives the push', function (): void {
    ($this->dies)(($this->taps)(ReplyAction::Confirm, time() - 5));
    $row = inWs($this->ws, fn () => (array) DB::table('whatsapp_reactions')->first());
    $queued = fn (): int => Queue::connection('redis')->pendingSize();
    inWs($this->ws, fn () => app(Reactions::class)->queueLeftBehind($this->number->id));
    $once = $queued();
    expect($once)->toBeGreaterThan(0);
    inWs($this->ws, fn () => DB::table('whatsapp_reactions')->insert($row));
    inWs($this->ws, fn () => app(Reactions::class)->queueLeftBehind($this->number->id));
    expect($queued())->toBe($once)->and(($this->left)())->toBe(0);
});

it('leaves what a batch of statuses set off to its own worker for some seconds', function (): void {
    inWs($this->ws, fn () => DB::table('whatsapp_reactions')->insert(['workspace_id' => $this->ws, 'id' => (string) Str::uuid7(), 'jobs' => '[]', 'created_at' => DB::raw("now() - interval '9 seconds'")]));
    inWs($this->ws, fn () => ProcessWebhookEvents::dispatchSync($this->ws));
    expect(($this->left)())->toBe(1);
    inWs($this->ws, fn () => DB::table('whatsapp_reactions')->update(['created_at' => DB::raw("now() - interval '11 seconds'")]));
    inWs($this->ws, fn () => ProcessWebhookEvents::dispatchSync($this->ws));
    expect(($this->left)())->toBe(0);
});

it('doesn\'t lose the others when one listener fails', function (): void {
    Exceptions::fake();
    // before all others, on the tap itself and on a second message of the batch
    app('events')->listen(MessageReceived::class, fn () => throw new RuntimeException('broken listener'));
    $listeners = (new ReflectionProperty(app('events'), 'listeners'));
    $all = $listeners->getValue(app('events'));
    array_unshift($all[MessageReceived::class], array_pop($all[MessageReceived::class]));
    $listeners->setValue(app('events'), $all);

    ($this->taps)(ReplyAction::Confirm, time() - 5);
    ($this->taps)(ReplyAction::Confirm, time() - 4);
    inWs($this->ws, fn () => ProcessWebhookEvents::dispatchSync($this->ws));
    queueWork();
    expect(($this->status)())->toBe('confirmed')
        ->and(inWs($this->ws, fn () => WebhookEvent::query()->whereNull('processed_at')->count()))->toBe(0);
    Exceptions::assertReportedCount(2);
});

it('is done again whole when the worker died before the commit', function (string $what): void {
    config(['trik.features.confirmation_ladder' => 'all', 'trik.features.call_queue' => 'all']);
    $sent = inWs($this->ws, fn () => Message::query()->where('direction', 'out')->firstOrFail());
    $payload = $what === 'a text' ? CloudApi::inboundText('PNID-1', 'wamid.TEXT', text: 'when does it come?') : CloudApi::wrap('PNID-1', ['statuses' => [['id' => $sent->provider_message_id,
        'status' => 'failed', 'timestamp' => (string) time(), 'recipient_id' => '201012345678', 'errors' => [['code' => 131026, 'title' => 'undeliverable']]]]]);
    $event = inWs($this->ws, fn () => WebhookEvent::query()->create(['number_id' => $this->number->id, 'provider' => Provider::Fake, 'payload' => $payload, 'only_statuses' => DeliveryKind::statusesOnly($payload)]));
    // PostgreSQL forgets what a killed worker did, and Laravel never hears of it: whatever it wrote elsewhere (a unique job's lock) stays
    inWs($this->ws, function () use ($event): void {
        DB::unprepared('savepoint killed');
        expect(app(Reactions::class)->of($this->number->id, fn (): array => app(WebhookBatchProcessor::class)->process([$event], $this->ws))['jobs'])->not->toBe([]);
        DB::unprepared('rollback to savepoint killed');
    });
    inWs($this->ws, fn () => ProcessWebhookEvents::dispatchSync($this->ws));
    queueWork();
    expect(inWs($this->ws, fn () => DB::table('confirmation_runs')->value('status')))->toBe('escalated');
})->with(['a text', 'a failed message']);

it('stores nothing and sets nothing off when the batch itself fails', function (): void {
    Exceptions::fake();
    Event::listen(MessagesLogged::class, fn () => throw new RuntimeException('not stored'));
    ($this->taps)(ReplyAction::Confirm, time() - 5);
    inWs($this->ws, fn () => ProcessWebhookEvents::dispatchSync($this->ws));
    queueWork();
    expect(($this->status)())->not->toBe('confirmed')->and(($this->left)())->toBe(0)
        ->and(inWs($this->ws, fn () => Message::query()->where('direction', 'in')->count()))->toBe(0);
});
