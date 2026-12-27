<?php

declare(strict_types=1);

use App\Support\Http\Problem;
use App\Support\Privacy\DataSubject;
use App\Support\Queue\CampaignQueue;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\BroadcastStats;
use Modules\WhatsApp\Application\CancelBroadcast;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\ResumeBroadcastDrain;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\RecountBroadcast;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Application\WhatsAppPersonalData;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Application\WorkspaceSuspensions;

/** A customer's job beside a campaign: how much of the campaign had been sent when it ran. */
final class MarkDone implements ShouldQueue
{
    use Dispatchable;

    public static ?int $sentBefore = null;

    public function __construct(public ?string $queue = null)
    {
        $this->queue = config('whatsapp.queue');
    }

    public function handle(): void
    {
        self::$sentBefore = count(app(FakeWhatsApp::class)->sent);
    }
}

/*
 * The broadcast drain (Campaigns v1): sends are claimed with leases, a cancelled send never goes out, and the counters
 * per broadcast (#354) always agree with the sends.
 */
beforeEach(function (): void {
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    $this->broadcast = (string) Str::uuid7();
    $this->template = new TemplateMessage('summer_sale', 'ar');
});

function drainQueue(int $count): int
{
    return inWs(test()->ws, fn (): int => app(SendBroadcast::class)->handle(test()->number, test()->broadcast, test()->template,
        array_map(fn (int $i) => PhoneNumber::fromString('2010000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)), range(1, $count))));
}

function drainRun(): void
{
    inWs(test()->ws, function (): void {
        (new DrainBroadcast(test()->number->id, test()->broadcast, test()->template))->handle(app(ProviderRegistry::class)); // Queue::fake holds dispatches
    });
}

/** @return list<string> */
function campaignDrainSentTo(): array
{
    return array_map(fn (array $s): string => $s['to']->digits, app(FakeWhatsApp::class)->sent);
}

/** @return array<string, int> */
function drainCounts(): array
{
    $c = inWs(test()->ws, fn () => app(BroadcastStats::class)->of(test()->broadcast));
    $actual = inWs(test()->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', test()->broadcast)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all());
    $counted = array_filter(['queued' => $c->queued, 'sent' => $c->sent, 'delivered' => $c->delivered, 'read' => $c->read, 'failed' => $c->failed, 'cancelled' => $c->cancelled]);
    expect($counted)->toEqual($actual); // the counters agree with the sends

    return $counted;
}

it('starts one drain for every two thousand messages, and one run sends them all', function (): void {
    config(['whatsapp.default_messages_per_second' => 1000]);
    Queue::fake([DrainBroadcast::class]);
    inWs($this->ws, fn (): int => app(SendBroadcast::class)->handle($this->number, $this->broadcast, $this->template, array_map(fn (int $i): PhoneNumber => PhoneNumber::fromString((string) (201000000000 + $i)), range(1, 2001))));
    Queue::assertPushed(DrainBroadcast::class, 2);

    $this->broadcast = (string) Str::uuid7();
    drainQueue(99);
    Queue::assertPushed(DrainBroadcast::class, 3);
    drainRun();
    drainRun(); // nothing left: sends nothing, queues nothing
    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(99)->and(drainCounts())->toBe(['sent' => 99]);
    Queue::assertPushed(DrainBroadcast::class, 3);
});

it('never takes a send another drain holds, and takes it back once its lease ends', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(3);
    $held = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->orderBy('id')->value('id'));
    inWs($this->ws, fn () => DB::update("update whatsapp_broadcast_sends set lease_until = now() + interval '5 minutes' where id = ?", [$held]));

    drainRun();
    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(2);

    inWs($this->ws, fn () => DB::update("update whatsapp_broadcast_sends set lease_until = now() - interval '1 second' where id = ?", [$held]));
    drainRun();
    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(3)->and(drainCounts())->toBe(['sent' => 3]);
});

it('never sends again a send whose worker died at the provider: it fails as send-outcome-unknown', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(3);
    $phones = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->orderBy('id')->pluck('contact_phone', 'id')->all());
    $ids = array_keys($phones);
    // [0]: attempted, the worker died before the outcome was written (attempts, no error), lease over
    // [1]: waiting for a retry after a retryable error, lease over: still to be sent
    inWs($this->ws, function () use ($ids): void {
        DB::update("update whatsapp_broadcast_sends set attempts = 1, lease_until = now() - interval '1 second' where id = ?", [$ids[0]]);
        DB::update("update whatsapp_broadcast_sends set attempts = 1, error = ?::jsonb, lease_until = now() - interval '1 second' where id = ?", [json_encode(['code' => '130429']), $ids[1]]);
    });

    drainRun();
    drainRun();

    expect(campaignDrainSentTo())->toBe([$phones[$ids[1]], $phones[$ids[2]]])->and(drainCounts())->toBe(['sent' => 2, 'failed' => 1]);
    $doubt = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('id', $ids[0])->first(['status', 'error']));
    expect($doubt->status)->toBe('failed')->and(json_decode((string) $doubt->error, true)['code'])->toBe('send-outcome-unknown');
});

it('stops taking sends when its time is up, hands the rest back and queues a fresh run', function (): void {
    config(['whatsapp.broadcast_run_seconds' => 0]); // one send per run
    Queue::fake([DrainBroadcast::class]);
    drainQueue(3);
    Queue::assertPushed(DrainBroadcast::class, 1);

    drainRun();
    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(1);
    Queue::assertPushed(DrainBroadcast::class, 2);
    $leased = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->where('status', 'queued')->whereNotNull('lease_until')->count());
    expect($leased)->toBe(0); // the rest is free for the next run at once

    drainRun();
    drainRun();
    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(3)->and(drainCounts())->toBe(['sent' => 3]);
});

it('leaves a suspended workspace\'s sends queued and unclaimed, without failing or retrying the job', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(2);
    app(WorkspaceSuspensions::class)->suspend($this->ws, 'Meta spam complaints');

    $job = new DrainBroadcast($this->number->id, $this->broadcast, $this->template);
    inWs($this->ws, fn () => $job->handle(app(ProviderRegistry::class)));

    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(0)->and(drainCounts())->toBe(['queued' => 2])
        ->and(inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->whereNotNull('lease_until')->count()))->toBe(0);

    app(WorkspaceSuspensions::class)->reactivate($this->ws);
    drainRun();
    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(2)->and(drainCounts())->toBe(['sent' => 2]);
});

it('sends nothing to a customer blocked after the campaign was queued (#72), and counts it as failed', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(3);
    inWs($this->ws, fn () => DB::table('contacts_contacts')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => '201000000002', 'blocked_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
    drainRun();

    expect(campaignDrainSentTo())->toBe(['201000000001', '201000000003'])
        ->and(drainCounts())->toBe(['sent' => 2, 'failed' => 1])
        ->and(json_decode((string) inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('contact_phone', '201000000002')->value('error')), true)['code'] ?? null)->toBe('contact-blocked');
});

it('sends nothing after a cancel, and counts what was cancelled', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(4);

    expect(inWs($this->ws, fn () => app(CancelBroadcast::class)->handle($this->broadcast)))->toBe(4);
    drainRun();

    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(0)->and(drainCounts())->toBe(['cancelled' => 4])
        ->and(inWs($this->ws, fn () => app(CancelBroadcast::class)->handle($this->broadcast)))->toBe(0);
});

it('fails a send for good on a permanent provider error, and waits on a retryable one', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(3);
    $fake = app(FakeWhatsApp::class);
    $fake->failNext(new ProviderRequestFailed('Not a WhatsApp user', false, 400, '131026'));

    drainRun();
    expect($fake->sent)->toHaveCount(2)->and(drainCounts())->toBe(['sent' => 2, 'failed' => 1]);

    $this->broadcast = (string) Str::uuid7();
    drainQueue(2);
    $fake->failNext(new ProviderRequestFailed('Throttled', true, 429, '130429'));
    drainRun();
    // the first send waits for its backoff (leased), the rest of the batch is handed back
    $rows = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->orderBy('id')->get(['status', 'attempts', 'lease_until']));
    expect($rows[0]->status)->toBe('queued')->and($rows[0]->attempts)->toBe(1)->and($rows[0]->lease_until)->not->toBeNull()
        ->and($rows[1]->lease_until)->toBeNull()->and(drainCounts())->toBe(['queued' => 2]);
});

it('refuses a disconnected number before queuing anything', function (): void {
    inWs($this->ws, fn () => $this->number->forceFill(['status' => 'disconnected'])->save());

    expect(fn () => drainQueue(2))->toThrow(Problem::class);
    expect(inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->count()))->toBe(0);
    app(TenantContext::class)->forget();
});

it('pauses the whole number for the provider\'s Retry-After on a 429, and sends nothing until it passes (#330)', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(3);
    $fake = app(FakeWhatsApp::class);
    $fake->failNext(new ProviderRequestFailed('Throttled', true, 429, '130429', retryAfter: 20));

    drainRun();
    expect($fake->sent)->toBeEmpty()->and(SendRate::coolingFor($this->number->id))->toBeGreaterThan(15);
    $send = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->whereNotNull('error')->first());
    expect(json_decode($send->error, true)['code'])->toBe('130429');

    // another drain run during the pause asks the provider nothing
    drainRun();
    expect($fake->sent)->toBeEmpty();

    $this->travel(21)->seconds();
    inWs($this->ws, fn () => DB::update('update whatsapp_broadcast_sends set lease_until = null where broadcast_id = ?', [$this->broadcast]));
    drainRun();
    expect($fake->sent)->toHaveCount(3)->and(drainCounts())->toBe(['sent' => 3]);
});

it('backs off one send on a 5xx without pausing the number, then sends it', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(2);
    $fake = app(FakeWhatsApp::class);
    $fake->failNext(new ProviderRequestFailed('Bad gateway', true, 502));

    drainRun();
    expect(SendRate::coolingFor($this->number->id))->toBe(0);
    $leased = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->whereNotNull('lease_until')->count());
    expect($leased)->toBe(1); // only the failed send waits (the database's clock: its backoff lease)
    inWs($this->ws, fn () => DB::update('update whatsapp_broadcast_sends set lease_until = null where broadcast_id = ?', [$this->broadcast]));
    drainRun();
    expect(drainCounts())->toBe(['sent' => 2]);
});

it('keeps to the number\'s throughput: high throughput numbers send faster', function (): void {
    inWs($this->ws, fn () => $this->number->forceFill(['throughput_level' => 'HIGH'])->save());
    expect(SendRate::messagesPerSecond($this->number))->toBe(1000);
    inWs($this->ws, fn () => $this->number->forceFill(['throughput_level' => 'STANDARD'])->save());
    expect(SendRate::messagesPerSecond($this->number))->toBe(80);
});

it('wakes a stalled broadcast with one unique drain per slot, which sends like any drain and hands off to a plain one', function (): void {
    config(['whatsapp.broadcast_run_seconds' => 0, 'whatsapp.broadcast_drains' => 2]); // one send per run
    Queue::fake([DrainBroadcast::class, ResumeBroadcastDrain::class]);
    drainQueue(3);
    Queue::assertPushed(DrainBroadcast::class, 1);

    config(['queue.default' => 'database']); // a real queue: the wake's drains are unique there (not on sync)
    // woken twice (the tick, a minute apart, during an outage): the slots' drains are still queued, nothing piles up
    inWs($this->ws, fn () => app(SendBroadcast::class)->resume($this->number->id, $this->broadcast, $this->template));
    inWs($this->ws, fn () => app(SendBroadcast::class)->resume($this->number->id, $this->broadcast, $this->template));
    Queue::assertPushed(ResumeBroadcastDrain::class, 2);

    inWs($this->ws, fn () => (new ResumeBroadcastDrain($this->number->id, $this->broadcast, $this->template, 1))->handle(app(ProviderRegistry::class)));
    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(1);
    Queue::assertPushed(DrainBroadcast::class, 2); // out of time: the rest goes to a plain drain
    $leased = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->where('status', 'queued')->whereNotNull('lease_until')->count());
    expect($leased)->toBe(0) // handed back (the lease cleared within the sends' partition range)
        ->and(drainCounts())->toBe(['queued' => 2, 'sent' => 1]);
});

it('writes each send with its counter: a worker killed at any moment leaves the campaign\'s numbers right', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(4);
    $fake = app(FakeWhatsApp::class);
    $fake->failNext(new ProviderRequestFailed('Not a WhatsApp user', false, 400, '131026'));
    $seen = [];
    $fake->whileSending = function () use (&$seen): void {
        $seen[] = drainCounts(); // what the database has if the worker dies now
    };

    drainRun();
    expect($seen)->toBe([['queued' => 4], ['queued' => 3, 'failed' => 1], ['queued' => 2, 'sent' => 1, 'failed' => 1], ['queued' => 1, 'sent' => 2, 'failed' => 1]]);
});

it('holds a tenth of a second\'s sends at a time, so a killed worker keeps no more than those from the others', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(35);
    $leased = [];
    app(FakeWhatsApp::class)->whileSending = function () use (&$leased): void {
        $leased[] = inWs(test()->ws, fn () => DB::table('whatsapp_broadcast_sends')->whereNotNull('lease_until')->count());
    };

    drainRun();
    expect(max($leased))->toBeLessThanOrEqual(12)->and(drainCounts())->toBe(['sent' => 35]);
    Queue::assertPushed(DrainBroadcast::class, 1); // only the first: this run sent all of it
});

it('makes way for a customer\'s message within about a second, and carries on after it', function (): void {
    $queue = useRedisQueue();
    drainQueue(12);
    $fake = app(FakeWhatsApp::class);
    $fake->whileSending = function () use ($fake): void {
        if (count($fake->sent) === 1) {
            MarkDone::dispatch(); // a customer writes while the campaign has the worker
        }
        usleep(150_000);
    };
    $worker = app('queue.worker')->setName('default'); // as `queue:work --queue=default`

    $worker->runNextJob('redis', $queue, new WorkerOptions(sleep: 0));
    $sent = count($fake->sent);
    expect($sent)->toBeGreaterThan(3)->toBeLessThan(10)->and(drainCounts())->toBe(['queued' => 12 - $sent, 'sent' => $sent])
        ->and(inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->whereNotNull('lease_until')->count()))->toBe(0);

    MarkDone::$sentBefore = null;
    $worker->runNextJob('redis', $queue, new WorkerOptions(sleep: 0));
    expect(MarkDone::$sentBefore)->toBe($sent); // the customer's was next
    $worker->runNextJob('redis', $queue, new WorkerOptions(sleep: 0));
    expect(drainCounts())->toBe(['sent' => 12]); // nobody waits any more: all the rest in one run
});

it('comes back for a message WhatsApp put off once it may be sent again, never in the second before', function (ProviderRequestFailed $later): void {
    $queue = useRedisQueue();
    drainQueue(1);
    app(FakeWhatsApp::class)->failNext($later);
    app('queue.worker')->setName('default')->runNextJob('redis', $queue, new WorkerOptions(sleep: 0));

    // the campaign's last message: a job that finds it still leased ends, and nobody looks for it before the tick does, 5 minutes later
    $lease = (float) inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('status', 'queued')->value(DB::raw('extract(epoch from lease_until)')));
    $back = Queue::connection('redis')->getConnection()->zrange('queues:'.CampaignQueue::PREFIX.$this->ws.':'.$this->broadcast.':delayed', 0, -1, ['withscores' => true]);
    expect($back)->toHaveCount(1)->and((float) array_values($back)[0])->toBeGreaterThan($lease)->toBeLessThan($lease + 2);
})->with([
    'a 502' => fn (): ProviderRequestFailed => new ProviderRequestFailed('Bad gateway', true, 502),
    'a throttle' => fn (): ProviderRequestFailed => new ProviderRequestFailed('Throttled', true, 429, '130429', retryAfter: 2),
]);

it('carries on with a drain that the release before queued, in the campaign\'s own queue', function (): void {
    $queue = useRedisQueue();
    config(['whatsapp.broadcast_run_seconds' => 0]); // one send a run
    Queue::fake([DrainBroadcast::class]);
    drainQueue(2);
    $old = (new DrainBroadcast($this->number->id, $this->broadcast, $this->template))->onQueue($queue);
    inWs($this->ws, fn () => $old->handle(app(ProviderRegistry::class)));

    Queue::assertPushedOn(CampaignQueue::PREFIX.$this->ws.':'.$this->broadcast, DrainBroadcast::class);
    expect(drainCounts())->toBe(['queued' => 1, 'sent' => 1]);
});

/** Breaks the counters as a worker of v1.11.0 did that was killed after `$lost` sends. */
function loseMoves(int $lost, string $to = 'sent'): void
{
    inWs(test()->ws, fn () => DB::update("update whatsapp_broadcast_stats set queued = queued + ?, \"{$to}\" = \"{$to}\" - ? where broadcast_id = ?", [$lost, $lost, test()->broadcast]));
}

function recountRun(): bool
{
    return inWs(test()->ws, fn (): bool => app(RecountBroadcast::class)->handle(test()->broadcast));
}

it('counts a broadcast again whose killed worker took its counters with it', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(5);
    app(FakeWhatsApp::class)->failNext(new ProviderRequestFailed('Not a WhatsApp user', false, 400, '131026'));
    expect(recountRun())->toBeFalse(); // sends are waiting: nothing is wrong

    drainRun();
    expect(recountRun())->toBeFalse();
    inWs($this->ws, fn () => DB::update("update whatsapp_broadcast_sends set status = 'read' where contact_phone = '201000000005'"));
    loseMoves(3);
    expect(recountRun())->toBeTrue()->and(drainCounts())->toBe(['sent' => 3, 'read' => 1, 'failed' => 1])
        ->and(recountRun())->toBeFalse();
});

it('keeps the total when some of the sends are gone (a customer erased), and never counts another workspace\'s', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(5);
    drainRun();
    loseMoves(2);
    inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('contact_phone', '201000000001')->delete());

    $other = ownerWithWorkspace()['workspace'];
    expect(inWs($other, fn (): bool => app(RecountBroadcast::class)->handle($this->broadcast)))->toBeFalse()
        ->and(recountRun())->toBeTrue();
    $c = inWs($this->ws, fn () => app(BroadcastStats::class)->of($this->broadcast));
    expect([$c->queued, $c->sent, $c->total()])->toBe([0, 5, 5]);
});

it('never leaves a campaign waiting for the message of a customer who was erased meanwhile', function (): void {
    Queue::fake([DrainBroadcast::class]);
    drainQueue(3);
    $erased = fn () => app(WhatsAppPersonalData::class)->redact(new DataSubject(phones: ['201000000002'], erase: true));
    expect(inWs($this->ws, $erased))->toBe(1);
    drainRun();

    $c = inWs($this->ws, fn () => app(BroadcastStats::class)->of($this->broadcast));
    expect([$c->queued, $c->sent, $c->cancelled, $c->total()])->toBe([0, 2, 1, 3]);
});
