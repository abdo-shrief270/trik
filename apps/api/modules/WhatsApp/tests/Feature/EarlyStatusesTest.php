<?php

declare(strict_types=1);

use App\Support\Features\Features;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\BroadcastStats;
use Modules\WhatsApp\Application\Events\BroadcastProgressed;
use Modules\WhatsApp\Application\Events\MessagesDelivered;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
use Modules\WhatsApp\Application\Jobs\ApplyEarlyStatuses;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * WhatsApp can report on a message before Trik has written down its id (`provider_message_id`): the answer to the send
 * and the status take different roads. Here the statuses come while the provider's answer is still on its way.
 */
beforeEach(function (): void {
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => WhatsAppNumber::query()->forceCreate([
        'id' => (string) Str::uuid7(), 'provider' => Provider::MetaCloud, 'external_id' => (string) random_int(10 ** 12, 10 ** 13), 'waba_id' => '1',
        'credentials' => ['access_token' => 'EAA-test-token'], 'status' => 'active',
    ]));
    $this->broadcast = (string) Str::uuid7();
    $this->template = new TemplateMessage('summer_sale', 'ar');
    $this->records = [];
    $this->sent = 0;
    $this->early = []; // the statuses that come before the provider's answer
    Http::preventStrayRequests();
    Http::fake(function (Request $r) {
        if (str_starts_with($r->url(), 'http://redpanda.test:8082/topics/')) {
            array_push($this->records, ...$r->data()['records']);

            return Http::response(['offsets' => [['partition' => 0, 'offset' => 1]]]);
        }
        $wamid = 'wamid.'.$this->sent++;
        esStatuses($wamid, ...$this->early);

        return Http::response(['messages' => [['id' => $wamid]]]);
    });
    Queue::fake([DrainBroadcast::class]);
    Event::fake([MessageStatusChanged::class, BroadcastProgressed::class]);
});

/** Statuses arrive, one delivery each, and are applied. */
function esStatuses(string $wamid, string ...$statuses): void
{
    inWs(test()->ws, function () use ($wamid, $statuses): void {
        foreach ($statuses as $status) {
            WebhookEvent::query()->create(['number_id' => test()->number->id, 'provider' => Provider::MetaCloud, 'only_statuses' => true, 'payload' => CloudApi::status($wamid, $status, timestamp: now()->getTimestamp())]);
        }
        ProcessWebhookEvents::dispatchSync(test()->ws);
    });
}

function esMessage(): Message
{
    return inWs(test()->ws, fn (): Message => app(SendMessage::class)->handle(test()->number, PhoneNumber::fromString('201012345678'), new TextMessage('hi'))->refresh());
}

function esCampaign(int $count): void
{
    inWs(test()->ws, fn (): int => app(SendBroadcast::class)->handle(test()->number->id, test()->broadcast, test()->template,
        array_map(fn (int $i) => PhoneNumber::fromString('2010000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT)), range(1, $count))));
    inWs(test()->ws, fn () => (new DrainBroadcast(test()->number->id, test()->broadcast, test()->template))->withFakeQueueInteractions()->handle(app(ProviderRegistry::class)));
}

/** The dispatcher (its database functions, as its own role) begins what was handed over. @return array<string, mixed> */
function esBegin(): array
{
    $record = array_last(test()->records)['value'];
    $d = $record['data'];

    return json_decode(esAs('select whatsapp_dispatch_begin(?, ?::jsonb) as r', ['one', json_encode([['workspace' => $record['workspace_id'], 'number' => $d['number_id'], 'broadcast' => $d['broadcast_id'],
        'lease' => $d['lease'], 'from' => $d['created_from'], 'to' => $d['created_to'], 'ids' => array_column($d['sends'], 'id')]])]), true)[0];
}

/** Every begun send went out: WhatsApp's ids are wamid.0, wamid.1… @param array<string, mixed> $grant */
function esFinish(array $grant, string $ids = 'wamid.'): void
{
    $outcomes = array_map(fn (array $s, int $i): array => ['workspace' => test()->ws, 'number' => test()->number->id, 'broadcast' => test()->broadcast, 'id' => $s[0], 'at' => $s[1],
        'lease' => $grant['lease'], 'attempt' => $s[2], 'result' => 'sent', 'message_id' => $ids.$i], $grant['sends'], array_keys($grant['sends']));
    expect(esAs('select whatsapp_dispatch_finish(?::jsonb) as r', [json_encode($outcomes)]))->toBe('[]');
}

function esAs(string $sql, array $bindings): string
{
    return inWs(test()->ws, function () use ($sql, $bindings): string {
        DB::statement('set role trik_dispatch');
        try {
            return DB::selectOne($sql, $bindings, false)->r;
        } finally {
            DB::statement('set role trik_app');
        }
    });
}

/** The job that comes some seconds after an early status, or (all) the minute's. */
function esLater(bool $all = false): void
{
    ApplyEarlyStatuses::dispatchSync(test()->ws, $all);
}

function esKept(): int
{
    return (int) inWs(test()->ws, fn () => DB::table('whatsapp_early_statuses')->count());
}

/** A campaign handed to the Go dispatcher, begun. @return array<string, mixed> */
function esGoCampaign(int $count): array
{
    config(['trik.outbox.redpanda.proxy_url' => 'http://redpanda.test:8082', 'trik.features.go_dispatcher' => test()->ws]);
    Features::invalidate(test()->ws);
    esCampaign($count);
    $grant = esBegin();
    expect($grant['sends'])->toHaveCount($count);

    return $grant;
}

/** @return array<string, int> the campaign's counters, checked against its sends */
function esCounts(): array
{
    return inWs(test()->ws, function (): array {
        $c = app(BroadcastStats::class)->of(test()->broadcast);
        $counted = array_filter(['queued' => $c->queued, 'sent' => $c->sent, 'delivered' => $c->delivered, 'read' => $c->read, 'failed' => $c->failed, 'cancelled' => $c->cancelled]);
        expect($counted)->toEqual(DB::table('whatsapp_broadcast_sends')->where('broadcast_id', test()->broadcast)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all());

        return $counted;
    });
}

/** Messages the cost meter has counted. */
function esCosts(): int
{
    return (int) inWs(test()->ws, fn () => DB::table('message_costs_daily')->sum(DB::raw('billable + free')));
}

it('keeps the statuses of a single message that come before its id is stored', function (): void {
    $this->early = ['sent', 'delivered', 'read'];
    $message = esMessage();
    esLater();
    $message = inWs($this->ws, fn () => $message->refresh());

    expect($message->status->value)->toBe('read')->and($message->delivered_at)->not->toBeNull()->and(esCosts())->toBe(1);
    Event::assertDispatched(MessageStatusChanged::class, fn (MessageStatusChanged $e): bool => $e->messageId === $message->id && $e->status->value === 'read');
});

it('keeps those of a campaign that Laravel sends', function (): void {
    $this->early = ['sent', 'delivered'];
    esCampaign(5);
    esLater();

    expect(esCounts())->toBe(['delivered' => 5])->and(esCosts())->toBe(5);
    expect(Event::dispatched(BroadcastProgressed::class)->sum(fn (array $e): int => $e[0]->changes['delivered'] ?? 0))->toBe(5);
});

it('keeps those of a campaign that the Go dispatcher sends', function (): void {
    $grant = esGoCampaign(4);
    esStatuses('wamid.0', 'delivered', 'read');
    esStatuses('wamid.1', 'delivered');
    esStatuses('wamid.2', 'failed');
    esFinish($grant);
    esLater();

    expect(esCounts())->toBe(['sent' => 1, 'delivered' => 1, 'read' => 1, 'failed' => 1])->and(esCosts())->toBe(2)->and(esKept())->toBe(0);
});

it('keeps the time, the price and the error with the status', function (): void {
    $grant = esGoCampaign(2);
    $at = now()->subMinutes(3)->startOfSecond();
    $this->travelTo($at, fn () => esStatuses('wamid.0', 'sent', 'delivered'));
    esStatuses('wamid.1', 'failed');
    esFinish($grant);
    esLater();

    [$sends, $category] = inWs($this->ws, fn (): array => [DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->get()->keyBy('provider_message_id'), DB::table('message_costs_daily')->pluck('category')->all()]);
    expect(Carbon::parse($sends['wamid.0']->delivered_at)->equalTo($at))->toBeTrue()
        ->and($category)->toBe(['utility']) // Meta's; without it a campaign's message is marketing
        ->and(json_decode($sends['wamid.1']->error, true)['provider_errors'][0]['code'])->toBe(131026);
});

it('counts a status once, whatever comes twice and in whichever order', function (): void {
    $grant = esGoCampaign(2);
    esStatuses('wamid.0', 'delivered');
    esStatuses('wamid.0', 'delivered', 'sent'); // Meta's repeat, before the outcome too
    esStatuses('wamid.1', 'sent');
    esFinish($grant);
    esStatuses('wamid.0', 'delivered'); // and one that comes after it, before the kept ones are applied
    esStatuses('wamid.1', 'delivered');
    expect(esCounts())->toBe(['delivered' => 2])->and(esCosts())->toBe(2)->and(esKept())->toBeGreaterThan(0);
    esLater();
    esLater(all: true);
    Queue::fake([ApplyEarlyStatuses::class]); // one that changes nothing is not early: nothing is kept for it
    esStatuses('wamid.0', 'delivered');

    expect(esCounts())->toBe(['delivered' => 2])->and(esCosts())->toBe(2)->and(esKept())->toBe(0);
});

it('misses nothing when the outcome is stored between looking for the message and keeping its status', function (): void {
    $grant = esGoCampaign(1);
    $outcome = function () use ($grant): void {
        esFinish($grant);
    };
    DB::listen(function (QueryExecuted $q) use (&$outcome): void {
        if ($outcome !== null && str_contains($q->sql, 'update whatsapp_broadcast_sends t set')) {
            [$now, $outcome] = [$outcome, null];
            $now();
        }
    });
    Queue::fake([ApplyEarlyStatuses::class]);
    esStatuses('wamid.0', 'delivered');
    expect($outcome)->toBeNull()->and(esCounts())->toBe(['sent' => 1])->and(esKept())->toBe(1);
    Queue::assertPushed(ApplyEarlyStatuses::class, fn (ApplyEarlyStatuses $job): bool => $job->workspaceId === $this->ws && $job->delay === ApplyEarlyStatuses::DELAY_SECONDS);
    app()->call([new ApplyEarlyStatuses($this->ws), 'handle']);

    expect(esCounts())->toBe(['delivered' => 1])->and(esKept())->toBe(0);
});

it('applies a kept status and forgets it together, or neither: a run that dies loses and doubles nothing', function (): void {
    $grant = esGoCampaign(2);
    esStatuses('wamid.0', 'delivered');
    esStatuses('wamid.1', 'read');
    esFinish($grant);
    $dies = true;
    Event::listen(MessagesDelivered::class, function () use (&$dies): void {
        throw_if($dies, new RuntimeException('killed'));
    });
    expect(fn () => esLater())->toThrow(RuntimeException::class, 'killed');
    expect(esCounts())->toBe(['sent' => 2])->and(esCosts())->toBe(0)->and(esKept())->toBe(2);
    $dies = false;
    esLater(all: true);

    expect(esCounts())->toBe(['delivered' => 1, 'read' => 1])->and(esCosts())->toBe(2)->and(esKept())->toBe(0);
});

it('forgets after some minutes what never gets a message, but only once it was looked at again', function (): void {
    $grant = esGoCampaign(2);
    esStatuses('wamid.0', 'delivered');
    esStatuses('wamid.PHONE-APP', 'delivered');
    esLater(all: true);
    expect(esKept())->toBe(2);
    inWs($this->ws, fn () => DB::update("update whatsapp_early_statuses set created_at = now() - interval '9 minutes'"));
    esLater(all: true);
    expect(esKept())->toBe(2);
    esFinish($grant);
    // the queue was away for longer than that
    inWs($this->ws, fn () => DB::update("update whatsapp_early_statuses set created_at = now() - interval '1 hour'"));
    esLater(); // looks at the last minute only
    expect(esKept())->toBe(2);
    esLater(all: true);

    expect(esCounts())->toBe(['sent' => 1, 'delivered' => 1])->and(esKept())->toBe(0);
});

it('keeps nothing for a number Trik is not sending from', function (): void {
    esMessage();
    esStatuses('wamid.PHONE-APP', 'delivered');
    expect(esKept())->toBe(1); // it could be a message of ours
    inWs($this->ws, function (): void {
        DB::delete('delete from whatsapp_early_statuses');
        DB::update("update whatsapp_messages set created_at = created_at - interval '4 hours'");
    });
    esStatuses('wamid.PHONE-APP', 'sent', 'delivered', 'read');
    expect(esKept())->toBe(0);

    esCampaign(1);
    inWs($this->ws, fn () => DB::update("update whatsapp_broadcast_stats set updated_at = now() - interval '11 minutes'"));
    esStatuses('wamid.PHONE-APP', 'sent', 'delivered', 'read');
    expect(esKept())->toBe(0);
});

it('still keeps them hours later: a message that waited for its number, a campaign that stood still', function (): void {
    esMessage();
    $kept = function (string $table, string $ago): int {
        inWs($this->ws, function () use ($table, $ago): void {
            DB::delete('delete from whatsapp_early_statuses');
            DB::update("update {$table} set ".($table === 'whatsapp_messages' ? 'created_at' : 'updated_at').' = now() - ?::interval', [$ago]);
        });
        esStatuses('wamid.X', 'delivered');

        return esKept();
    };
    expect($kept('whatsapp_messages', '2 hours 5 minutes'))->toBe(1)->and($kept('whatsapp_messages', '4 hours'))->toBe(0);

    esGoCampaign(1); // queued until its outcome is stored
    expect($kept('whatsapp_broadcast_stats', '13 hours'))->toBe(1);
});

it('never compares every kept status with every one of the batch', function (): void {
    esMessage();
    $statements = [];
    DB::listen(function (QueryExecuted $q) use (&$statements): void {
        if (str_starts_with($q->sql, 'delete from whatsapp_early_statuses')) {
            $statements[] = [$q->sql, $q->bindings];
        }
    });
    esLater(all: true);
    [$take, $prune] = $statements;

    // the table is analyzed while it is empty: a join planned for one row took minutes with 100,000 (a phone app's, during a campaign)
    foreach ([$take, $prune] as [$sql, $bindings]) {
        $plan = inWs($this->ws, fn (): string => collect(DB::select('explain '.$sql, array_map(fn (mixed $b): mixed => is_bool($b) ? (int) $b : $b, $bindings)))->pluck('QUERY PLAN')->implode("\n"));
        expect($plan)->toContain('Delete on whatsapp_early_statuses')->not->toContain('Join');
    }
});

it('takes a fixed number of statements, however many come early', function (): void {
    $count = function (int $sends): array {
        $this->broadcast = (string) Str::uuid7();
        $grant = esGoCampaign($sends);
        Queue::fake([ApplyEarlyStatuses::class]);
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        inWs($this->ws, function () use ($sends): void {
            foreach (range(0, $sends - 1) as $i) {
                WebhookEvent::query()->create(['number_id' => $this->number->id, 'provider' => Provider::MetaCloud, 'only_statuses' => true, 'payload' => CloudApi::status($this->broadcast.$i, 'delivered')]);
            }
        });
        [$created, $queries] = [$queries, 0];
        ProcessWebhookEvents::dispatchSync($this->ws);
        [$kept, $queries] = [$queries, 0];
        esFinish($grant, $this->broadcast);
        $queries = 0;
        app()->call([new ApplyEarlyStatuses($this->ws), 'handle']);
        expect(esCounts())->toBe(['delivered' => $sends])->and($created)->toBeGreaterThan(0);

        return [$kept, $queries];
    };
    $count(2); // caches

    expect($count(150))->toBe($count(3));
});
