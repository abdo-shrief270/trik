<?php

declare(strict_types=1);

use App\Support\Features\Features;
use App\Support\Queue\CampaignQueue;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\BroadcastStats;
use Modules\WhatsApp\Application\CancelBroadcast;
use Modules\WhatsApp\Application\DisconnectNumber;
use Modules\WhatsApp\Application\Dispatcher\BroadcastHandover;
use Modules\WhatsApp\Application\Dispatcher\NumberPace;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\ResumeBroadcastDrain;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\Sending\BroadcastSends;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\WorkspaceSuspensions;

/*
 * Campaigns through the Go dispatcher (ADR 0017), Laravel's side and the database's: what is handed over, what the
 * dispatcher may begin, how outcomes come back, and the switch turned on and off in the middle. The dispatcher itself is
 * played by its database functions, as its own role; the real one is tested in services/internal/dispatch.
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
    config(['trik.outbox.redpanda.proxy_url' => 'http://redpanda.test:8082', 'trik.features.go_dispatcher' => $this->ws, 'whatsapp.default_messages_per_second' => 80]);
    Features::invalidate($this->ws);
    $this->proxy = 200;
    $this->records = [];
    $this->atMeta = [];
    $this->metaAnswers = [];
    Http::preventStrayRequests();
    Http::fake(function (Request $r) {
        if (str_starts_with($r->url(), 'http://redpanda.test:8082/topics/')) {
            expect($r->url())->toEndWith('/topics/trik.whatsapp.sends');
            array_push($this->records, ...$r->data()['records']); // also when the answer is lost on the way back

            return Http::response(['offsets' => [['partition' => 0, 'offset' => 1]]], $this->proxy);
        }
        $this->atMeta[] = $r->data()['to'];

        return array_shift($this->metaAnswers) ?? Http::response(['messages' => [['id' => 'wamid.'.Str::random(12)]]]);
    });
    Sleep::fake();
    Queue::fake([DrainBroadcast::class, ResumeBroadcastDrain::class]);
});

function goSwitch(bool $on): void
{
    config(['trik.features.go_dispatcher' => $on ? test()->ws : 'none']);
    Features::invalidate(test()->ws);
}

function goQueue(int $count): void
{
    inWs(test()->ws, fn (): int => app(SendBroadcast::class)->handle(test()->number->id, test()->broadcast, test()->template,
        array_map(fn (int $i) => PhoneNumber::fromString('2010000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT)), range(1, $count))));
}

/** One run of a drain job. @return DrainBroadcast to ask whether it comes back */
function goRun(): DrainBroadcast
{
    $job = (new DrainBroadcast(test()->number->id, test()->broadcast, test()->template))->withFakeQueueInteractions();
    inWs(test()->ws, fn () => $job->handle(app(ProviderRegistry::class)));

    return $job;
}

/** Runs $sql as the dispatcher's role, which may do nothing else. */
function goAs(string $sql, array $bindings): mixed
{
    return inWs(test()->ws, function () use ($sql, $bindings): mixed {
        DB::statement('set role trik_dispatch');
        try {
            return DB::selectOne($sql, $bindings, false);
        } finally {
            DB::statement('set role trik_app');
        }
    });
}

/**
 * The dispatcher begins sends of a record (by default all of the last one).
 *
 * @return array<string, mixed>
 */
function goBegin(?array $record = null, ?array $ids = null, string $instance = 'one', array $as = []): array
{
    $record ??= array_last(test()->records);
    $d = $record['value']['data'];
    $request = ['workspace' => $record['value']['workspace_id'], 'number' => $d['number_id'], 'broadcast' => $d['broadcast_id'], 'lease' => $d['lease'],
        'from' => $d['created_from'], 'to' => $d['created_to'], 'ids' => $ids ?? array_column($d['sends'], 'id'), ...$as];

    return json_decode(goAs('select whatsapp_dispatch_begin(?, ?::jsonb) as r', [$instance, json_encode([$request])])->r, true)[0];
}

/** @param array<string, mixed> $grant */
function goOutcome(array $grant, int $i, string $result, array $with = []): array
{
    [$id, $at, $attempt] = $grant['sends'][$i];

    return ['workspace' => test()->ws, 'number' => test()->number->id, 'broadcast' => test()->broadcast, 'id' => $id, 'at' => $at, 'lease' => $grant['lease'], 'attempt' => $attempt, 'result' => $result,
        ...($result === 'sent' ? ['message_id' => 'wamid.'.$i] : ['error' => ['message' => 'x', 'retryable' => $result !== 'failed', 'http_status' => 503, 'code' => null]]), ...$with];
}

function goFinish(array ...$outcomes): array
{
    return json_decode(goAs('select whatsapp_dispatch_finish(?::jsonb) as r', [json_encode($outcomes)])->r, true);
}

function goSql(string $sql, array $bindings = []): void
{
    inWs(test()->ws, fn () => DB::update($sql, $bindings));
}

/** @return array<string, int> the counters, checked against the sends */
function goCounts(): array
{
    return inWs(test()->ws, function (): array {
        $c = app(BroadcastStats::class)->of(test()->broadcast);
        $counted = array_filter(['queued' => $c->queued, 'sent' => $c->sent, 'delivered' => $c->delivered, 'read' => $c->read, 'failed' => $c->failed, 'cancelled' => $c->cancelled]);
        expect($counted)->toEqual(DB::table('whatsapp_broadcast_sends')->where('broadcast_id', test()->broadcast)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all());

        return $counted;
    });
}

function goSend(string $id): object
{
    return inWs(test()->ws, fn (): object => DB::table('whatsapp_broadcast_sends')->where('id', $id)->first());
}

function goErrorCode(string $id): ?string
{
    return json_decode((string) goSend($id)->error, true)['code'] ?? null;
}

describe('the switch', function (): void {
    it('is off by default, and off means today\'s path: nothing is published and no clock is kept', function (): void {
        expect((require config_path('trik.php'))['features']['go_dispatcher'])->toBe('none');
        goSwitch(false);
        goQueue(3);
        goRun();

        expect($this->records)->toBe([])->and($this->atMeta)->toHaveCount(3)->and(goCounts())->toBe(['sent' => 3])
            ->and(inWs($this->ws, fn () => DB::table('whatsapp_number_pace')->count()))->toBe(0);
    });

    it('costs a campaign that stays in PHP no query per message', function (): void {
        goSwitch(false);
        goQueue(20);
        $asked = 0;
        DB::listen(function ($query) use (&$asked): void {
            $asked += (int) str_contains($query->sql, 'whatsapp_number_pace');
        });
        goRun();
        expect(goCounts())->toBe(['sent' => 20])->and($asked)->toBeLessThan(5); // once a second
    });

    it('never takes the fake and lab providers, test numbers, other workspaces, or anything without a Redpanda to write to', function (): void {
        $takes = fn (array $as = []): bool => inWs($this->ws, fn (): bool => BroadcastHandover::takes($this->number->replicate()->forceFill(['workspace_id' => $this->ws, ...$as])));
        expect($takes())->toBeTrue()->and($takes(['provider' => Provider::Dialog360]))->toBeTrue()
            ->and($takes(['provider' => Provider::Fake]))->toBeFalse()->and($takes(['provider' => Provider::Lab]))->toBeFalse()->and($takes(['is_test' => true]))->toBeFalse()
            ->and($takes(['workspace_id' => ownerWithWorkspace()['workspace']]))->toBeFalse();
        config(['trik.outbox.redpanda.proxy_url' => '']);
        expect($takes())->toBeFalse();
    });
});

describe('planning', function (): void {
    it('leases a batch, leaves blocked customers out, and publishes it without a phone number or a token', function (): void {
        goQueue(250);
        Queue::assertPushed(DrainBroadcast::class, 1); // planning needs one job
        inWs($this->ws, fn () => DB::table('contacts_contacts')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => '201000000002', 'blocked_at' => now(), 'created_at' => now(), 'updated_at' => now()]));

        goRun()->assertReleased(5);

        expect(array_map(fn (array $r): int => count($r['value']['data']['sends']), $this->records))->toBe([200, 49])
            ->and($this->records[0]['key'])->toBe($this->number->id)
            ->and((string) json_encode($this->records))->not->toContain('2010000', 'EAA-test-token')
            ->and(goCounts())->toBe(['queued' => 249, 'failed' => 1])->and($this->atMeta)->toBe([]);
        $blocked = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('contact_phone', '201000000002')->value('id'));
        expect(goErrorCode($blocked))->toBe('contact-blocked');

        goRun(); // all of it is with the dispatcher: nothing is published twice
        expect($this->records)->toHaveCount(2);
    });

    it('keeps only the next seconds of a campaign with the dispatcher, and the rest as they are done', function (): void {
        config(['whatsapp.default_messages_per_second' => 2]); // 1 a second at 95%: a window of 20
        goQueue(50);
        goRun();
        goRun();
        expect($this->records)->toHaveCount(1)->and($this->records[0]['value']['data']['sends'])->toHaveCount(20);

        $grant = goBegin();
        expect($grant)->toMatchArray(['state' => 'go', 'per_second' => 1])->and($grant['sends'])->toHaveCount(20);
        goFinish(goOutcome($grant, 0, 'sent'), goOutcome($grant, 1, 'sent'));
        goRun();
        expect($this->records)->toHaveCount(2)->and($this->records[1]['value']['data']['sends'])->toHaveCount(2)->and(goCounts())->toBe(['queued' => 48, 'sent' => 2]);
    });

    it('hands the lease back when publishing fails, and then the record sends nothing if it did arrive', function (): void {
        goQueue(3);
        $this->proxy = 504; // Redpanda has it, the answer got lost
        goRun()->assertReleased(15);

        $free = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->whereNull('lease_until')->count());
        expect($free)->toBe(3)->and($this->records)->toHaveCount(1)->and(goBegin()['sends'])->toBe([]);

        $this->proxy = 200;
        goRun()->assertReleased(5);
        [$lost, $good] = $this->records;
        expect(goBegin($lost)['sends'])->toBe([])->and(goBegin($good)['sends'])->toHaveCount(3)->and(goBegin($lost)['sends'])->toBe([]);
    });

    it('ends when nothing is queued any more, and wakes a stalled campaign with one job', function (): void {
        goQueue(1);
        goRun();
        goFinish(goOutcome(goBegin(), 0, 'sent'));
        goRun()->assertNotReleased();
        expect(goCounts())->toBe(['sent' => 1]);

        inWs($this->ws, fn () => app(SendBroadcast::class)->resume($this->number->id, $this->broadcast, $this->template));
        Queue::assertPushed(ResumeBroadcastDrain::class, 1);
    });

    it('plans among everybody\'s jobs, never behind them, and only sending waits in the campaign\'s own queue', function (): void {
        config(['queue.default' => 'redis']); // faked: only the names
        $own = CampaignQueue::PREFIX.$this->ws.':'.$this->broadcast;
        $wake = fn () => app(SendBroadcast::class)->resume($this->number->id, $this->broadcast, $this->template);
        goQueue(3);
        inWs($this->ws, $wake);
        Queue::assertPushedOn(config('whatsapp.queue'), DrainBroadcast::class);
        Queue::assertPushedOn(config('whatsapp.queue'), ResumeBroadcastDrain::class);
        Queue::assertNotPushed(ResumeBroadcastDrain::class, fn (ResumeBroadcastDrain $j): bool => $j->queue === $own);

        // a job that waited in the campaign's queue when it was switched on leaves it
        $job = new DrainBroadcast($this->number->id, $this->broadcast, $this->template);
        $job->setJob(new class($own) extends FakeJob
        {
            public function __construct(private readonly string $name) {}

            public function getQueue(): string
            {
                return $this->name;
            }
        });
        inWs($this->ws, fn () => $job->handle(app(ProviderRegistry::class)));
        $job->assertNotReleased();
        Queue::assertPushed(DrainBroadcast::class, fn (DrainBroadcast $j): bool => $j->queue === config('whatsapp.queue') && $j->delay === 5);

        goSwitch(false);
        inWs($this->ws, $wake);
        Queue::assertPushedOn($own, ResumeBroadcastDrain::class);
    });

    it('waits while the number is paused, and leaves the sends of a suspended workspace or a disconnected number alone', function (): void {
        goQueue(2);
        inWs($this->ws, fn () => NumberPace::share($this->number));
        goAs('select whatsapp_dispatch_pause(?, ?, 0, 40)', [$this->ws, $this->number->id]);
        goRun()->assertReleased(40);

        goSql('update whatsapp_number_pace set hold_until = null');
        app(WorkspaceSuspensions::class)->suspend($this->ws, 'test');
        goRun()->assertNotReleased();
        app(WorkspaceSuspensions::class)->reactivate($this->ws);
        inWs($this->ws, fn () => app(DisconnectNumber::class)->handle($this->number->id));
        goRun()->assertNotReleased();

        expect($this->records)->toBe([])->and(goCounts())->toBe(['queued' => 2])
            ->and(inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->whereNotNull('lease_until')->count()))->toBe(0);
    });
});

describe('what the dispatcher may begin', function (): void {
    beforeEach(function (): void {
        goQueue(3);
        goRun();
    });

    it('begins a send once, whatever is delivered again', function (): void {
        $first = goBegin();
        expect($first['state'])->toBe('go')->and(array_column($first['sends'], 2))->toBe([1, 1, 1])->and($first['sends'][0][3])->toBe('201000000001')
            ->and(goBegin()['sends'])->toBe([])->and(goBegin(instance: 'two')['state'])->toBe('busy');
    });

    it('begins nothing after a cancel, and only what isn\'t begun yet is stopped by it', function (): void {
        $grant = goBegin(ids: [$this->records[0]['value']['data']['sends'][0]['id']]);
        expect(inWs($this->ws, fn () => app(CancelBroadcast::class)->handle($this->broadcast)))->toBe(3)
            ->and(goBegin()['sends'])->toBe([]);
        // the one at the provider arrived: the counters follow what happened
        expect(goFinish(goOutcome($grant, 0, 'sent')))->toBe([])->and(goCounts())->toBe(['sent' => 1, 'cancelled' => 2]);
    });

    it('leaves out a customer blocked after the planning, who then fails as blocked', function (): void {
        $contact = fn (string $phone, array $with): bool => DB::table('contacts_contacts')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => $phone, 'created_at' => now(), 'updated_at' => now(), ...$with]);
        inWs($this->ws, function () use ($contact): void {
            $contact('201000000002', ['blocked_at' => now()]);
            $contact('201000000009', ['id' => $into = (string) Str::uuid7(), 'blocked_at' => now()]);
            $contact('201000000003', ['merged_into_id' => $into]);
        });
        $grant = goBegin();
        expect(array_column($grant['sends'], 3))->toBe(['201000000001']);

        $d = $this->records[0]['value']['data']; // the dispatcher hands back what wasn't begun
        goAs('select whatsapp_dispatch_release(?, ?, ?, ?, ?, ?, ?::uuid[])', [$this->ws, $d['number_id'], $d['broadcast_id'], $d['lease'], $d['created_from'], $d['created_to'], '{'.implode(',', array_column($d['sends'], 'id')).'}']);
        goRun();
        expect(goCounts())->toBe(['queued' => 1, 'failed' => 2])->and(goErrorCode($d['sends'][1]['id']))->toBe('contact-blocked')->and($this->records)->toHaveCount(1);
    });

    it('begins nothing for a suspended workspace, a disconnected number, a pause or a lease that is over', function (): void {
        app(WorkspaceSuspensions::class)->suspend($this->ws, 'test');
        expect(goBegin()['state'])->toBe('suspended');
        app(WorkspaceSuspensions::class)->reactivate($this->ws);

        goAs('select whatsapp_dispatch_pause(?, ?, 30, 0)', [$this->ws, $this->number->id]);
        expect(goBegin()['state'])->toBe('cooling');
        goSql('update whatsapp_number_pace set cool_until = null');
        goAs('select whatsapp_dispatch_pause(?, ?, 0, 30)', [$this->ws, $this->number->id]);
        expect(goBegin()['state'])->toBe('held');
        goSql('update whatsapp_number_pace set hold_until = null');

        expect(goBegin(as: ['lease' => now()->subMinute()->toIso8601String()])['state'])->toBe('expired');
        inWs($this->ws, fn () => app(DisconnectNumber::class)->handle($this->number->id));
        expect(goBegin()['state'])->toBe('disconnected')->and(goCounts())->toBe(['queued' => 3])
            ->and(inWs($this->ws, fn () => (int) DB::table('whatsapp_broadcast_sends')->sum('attempts')))->toBe(0);
    });

    it('refuses another workspace\'s ids, and its role reads no table', function (): void {
        $other = ownerWithWorkspace()['workspace'];
        expect(goBegin(as: ['workspace' => $other])['state'])->toBe('refused')
            ->and(goBegin(as: ['broadcast' => (string) Str::uuid7()])['sends'])->toBe([])
            ->and(goAs('select count(*) as n from whatsapp_dispatch_number(?, ?)', [$other, $this->number->id])->n)->toBe(0);

        $tables = goAs("select count(*) as n from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relkind in ('r', 'p', 'v', 'm', 'S') and has_table_privilege('trik_dispatch', c.oid, 'select, insert, update, delete, truncate, references, trigger')", []);
        expect($tables->n)->toBe(0);
        // a new function for the dispatcher is added here on purpose, never by accident
        $open = goAs("select string_agg(p.proname, ',' order by p.proname) as names from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and p.prosecdef and has_function_privilege('trik_dispatch', p.oid, 'execute')", []);
        expect($open->names)->toBe('whatsapp_dispatch_begin,whatsapp_dispatch_finish,whatsapp_dispatch_number,whatsapp_dispatch_pause,whatsapp_dispatch_release');
    });

    it('gives the encrypted credentials only of an active number that was handed over', function (): void {
        $read = fn (): ?object => goAs('select * from whatsapp_dispatch_number(?, ?)', [$this->ws, $this->number->id]);
        expect($read()->provider)->toBe('meta_cloud')->and($read()->credentials)->not->toContain('EAA')
            ->and(json_decode(app('encrypter')->decrypt($read()->credentials, false), true))->toBe(['access_token' => 'EAA-test-token']);
        goSql('delete from whatsapp_number_pace');
        expect($read())->toBeNull();
    });
});

describe('outcomes', function (): void {
    beforeEach(function (): void {
        goQueue(4);
        goRun();
        $this->grant = goBegin();
    });

    it('stores them with the counters, once however often they are written', function (): void {
        $outcomes = [goOutcome($this->grant, 0, 'sent'), goOutcome($this->grant, 1, 'failed'), goOutcome($this->grant, 2, 'retry', ['wait' => 30]), goOutcome($this->grant, 3, 'release')];
        expect(goFinish(...$outcomes))->toBe([])->and(goCounts())->toBe(['queued' => 2, 'sent' => 1, 'failed' => 1]);
        goFinish(...$outcomes);
        expect(goCounts())->toBe(['queued' => 2, 'sent' => 1, 'failed' => 1]);

        [$sent, $failed, $retry, $released] = array_map(fn (array $s): object => goSend($s[0]), $this->grant['sends']);
        expect($sent)->provider_message_id->toBe('wamid.0')->sent_at->not->toBeNull()->lease_until->toBeNull()->error->toBeNull()
            ->and($failed)->failed_at->not->toBeNull()->attempts->toBe(1)
            ->and($retry)->status->toBe('queued')->attempts->toBe(1)->lease_until->not->toBeNull()->error->not->toBeNull()
            ->and($released)->status->toBe('queued')->attempts->toBe(0)->lease_until->toBeNull();
    });

    it('does not let an old outcome touch a newer attempt', function (): void {
        $retry = goOutcome($this->grant, 0, 'retry', ['wait' => 0]);
        goFinish($retry);
        goRun();
        $second = goBegin();
        expect($second['sends'])->toHaveCount(1)->and($second['sends'][0][2])->toBe(2);
        goFinish($retry); // the answer to the first write was lost, so it is written again while the second attempt is out
        expect(goSend($retry['id']))->error->toBeNull()->lease_until->not->toBeNull();
        goFinish(goOutcome($second, 0, 'sent'));
        expect(goSend($retry['id'])->status)->toBe('sent');
    });

    it('gives up a send in doubt without sending it again, and corrects it when the outcome comes late', function (): void {
        goSql("update whatsapp_broadcast_sends set lease_until = now() - interval '1 second'"); // the dispatcher died
        goRun();
        expect(goCounts())->toBe(['failed' => 4])->and($this->records)->toHaveCount(1)->and(goErrorCode($this->grant['sends'][0][0]))->toBe('send-outcome-unknown');
        goFinish(goOutcome($this->grant, 0, 'sent'), goOutcome($this->grant, 1, 'retry'));
        expect(goCounts())->toBe(['sent' => 1, 'failed' => 3])->and(goSend($this->grant['sends'][0][0]))->error->toBeNull()->failed_at->toBeNull();
    });

    it('keeps the campaign\'s numbers going: a delivery receipt finds the message the dispatcher sent', function (): void {
        goFinish(goOutcome($this->grant, 0, 'sent'));
        goSql("update whatsapp_broadcast_sends set status = 'delivered' where provider_message_id = 'wamid.0' and number_id = ?", [$this->number->id]);
        expect(goSend($this->grant['sends'][0][0])->status)->toBe('delivered');
    });
});

describe('one rate for everybody', function (): void {
    beforeEach(function (): void {
        goQueue(10);
        goRun();
    });

    it('gives the dispatcher and PHP moments one after the other', function (): void {
        $gap = 1 / NumberPace::perSecond($this->number);
        $first = goBegin(ids: array_column(array_slice($this->records[0]['value']['data']['sends'], 0, 5), 'id'));
        $next = inWs($this->ws, fn () => DB::selectOne('select next_at from whatsapp_number_pace')->next_at);
        inWs($this->ws, fn () => SendRate::turn($this->number));
        $after = inWs($this->ws, fn () => DB::selectOne('select extract(epoch from next_at - ?::timestamptz) as gap from whatsapp_number_pace', [$next])->gap);

        expect($first['wait_us'])->toBeGreaterThan(500_000)->toBeLessThanOrEqual(1_000_000) // the first second belongs to what PHP sent before
            ->and((float) $after)->toEqualWithDelta($gap, 0.0001);
        Sleep::assertSleptTimes(1);
    });

    it('makes a single message take its moment, and pauses it when the dispatcher was throttled', function (): void {
        inWs($this->ws, fn () => app(SendMessage::class)->handle($this->number, PhoneNumber::fromString('201099999999'), new TextMessage('hello')));
        expect($this->atMeta)->toBe(['201099999999']);
        Sleep::assertSleptTimes(1);

        goAs('select whatsapp_dispatch_pause(?, ?, 30, 0)', [$this->ws, $this->number->id]);
        expect(inWs($this->ws, fn (): int => SendRate::coolingFor($this->number->id)))->toBeGreaterThan(25)
            ->and(inWs($this->ws, fn (): int => SendRate::turn($this->number)))->toBeGreaterThan(25);
    });

    it('stops the dispatcher when PHP is throttled', function (): void {
        inWs($this->ws, fn () => SendRate::throttled($this->number->id, new ProviderRequestFailed('slow', true, 429, '130429', retryAfter: 20)));
        expect(goBegin()['state'])->toBe('cooling');
    });
});

describe('the switch turned in the middle of a campaign', function (): void {
    it('off: PHP sends only what the dispatcher does not hold, by the same clock, and nobody twice', function (): void {
        config(['whatsapp.default_messages_per_second' => 2]);
        goQueue(24);
        goRun(); // 20 are with the dispatcher
        $begun = goBegin(ids: array_column(array_slice($this->records[0]['value']['data']['sends'], 0, 3), 'id'));

        goSwitch(false);
        goSql('update whatsapp_number_pace set per_second = 100'); // PHP keeps to this row's rate, too
        goRun();
        expect($this->atMeta)->toHaveCount(4)->and(goCounts())->toBe(['queued' => 20, 'sent' => 4]);

        // what was in Redpanda is still sent by the dispatcher...
        goFinish(goOutcome($begun, 0, 'sent'), goOutcome($begun, 1, 'retry', ['wait' => 0]));
        $rest = goBegin(ids: array_column(array_slice($this->records[0]['value']['data']['sends'], 3, 7), 'id'));
        goFinish(...array_map(fn (int $i): array => goOutcome($rest, $i, 'sent'), range(0, 6)));
        // ...then it dies: one send at the provider ([2]) and ten not begun
        goSql("update whatsapp_broadcast_sends set lease_until = now() - interval '1 second' where status = 'queued' and lease_until is not null");
        goRun();

        expect(goCounts())->toBe(['sent' => 23, 'failed' => 1])->and(goErrorCode($begun['sends'][2][0]))->toBe('send-outcome-unknown')
            ->and($this->atMeta)->toHaveCount(4 + 1 + 10);
        $byGo = [$begun['sends'][0][3], $begun['sends'][2][3], ...array_column($rest['sends'], 3)];
        expect(array_intersect($byGo, $this->atMeta))->toBe([])->and(array_unique($this->atMeta))->toHaveCount(15)
            ->and(goBegin()['sends'])->toBe([]); // the old record is worth nothing now
    });

    it('off: as many drains as ever carry on, not the one job that planned', function (): void {
        goQueue(3);
        goRun();
        goSwitch(false);
        goRun();
        goRun();
        Queue::assertPushed(ResumeBroadcastDrain::class, 8); // whatsapp.broadcast_drains, once
    });

    it('a PHP run that hung takes nothing back: what it had begun is in doubt for the dispatcher too', function (): void {
        goSwitch(false);
        goQueue(3);
        $sends = app(BroadcastSends::class);
        $held = inWs($this->ws, fn (): array => $sends->begin($this->broadcast, $this->number->id, 2));
        goSql("update whatsapp_broadcast_sends set lease_until = now() - interval '1 second' where attempts > 0"); // it hung past its lease
        goSwitch(true);
        goRun();
        $grant = goBegin();
        inWs($this->ws, fn () => $sends->release($held));

        expect($grant['sends'])->toHaveCount(1)->and(goFinish(goOutcome($grant, 0, 'sent')))->toBe([])
            ->and(goCounts())->toBe(['sent' => 1, 'failed' => 2]);
        // and when it did reach WhatsApp, its late word counts, as the dispatcher's does
        inWs($this->ws, fn () => $sends->finish($this->broadcast, [['send' => $held[0], 'result' => 'sent', 'message_id' => 'wamid.late']]));
        expect(goCounts())->toBe(['sent' => 2, 'failed' => 1]);
    });

    it('on: the dispatcher gets what PHP does not hold, and a PHP run that lost its lease sends nothing', function (): void {
        goSwitch(false);
        goQueue(4);
        $held = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->orderBy('id')->first());
        goSql("update whatsapp_broadcast_sends set lease_until = now() + interval '5 minutes' where id = ?", [$held->id]); // a PHP run has it

        goSwitch(true);
        goRun();
        expect(array_column($this->records[0]['value']['data']['sends'], 'id'))->toHaveCount(3)->not->toContain($held->id);
        goFinish(...array_map(fn (int $i): array => goOutcome(goBegin(ids: [$this->records[0]['value']['data']['sends'][$i]['id']]), 0, 'sent'), range(0, 2)));

        // that run is of the release before, which held sends it had not begun, and hung: the dispatcher has the send now, so PHP begins nothing
        goSql("update whatsapp_broadcast_sends set lease_until = now() - interval '1 second' where id = ?", [$held->id]);
        goRun();
        expect(inWs($this->ws, fn (): array => app(BroadcastSends::class)->begin($this->broadcast, $this->number->id, 5)))->toBe([])->and(goBegin()['sends'])->toHaveCount(1);
    });
});

it('never takes back a send in doubt, even when its lease ends between two statements', function (): void {
    goQueue(2);
    goSql("update whatsapp_broadcast_sends set attempts = 1, lease_until = now() - interval '1 second'");
    $claim = new ReflectionMethod(BroadcastHandover::class, 'claim');
    expect(inWs($this->ws, fn () => $claim->invoke(app(BroadcastHandover::class), $this->broadcast, 100))[0])->toBe([]);
    expect(inWs($this->ws, fn (): array => app(BroadcastSends::class)->begin($this->broadcast, $this->number->id, 100)))->toBe([]);
});

it('says how many workspaces send with it, for go-services.sh', function (): void {
    $asked = function (): int {
        Artisan::call('whatsapp:dispatcher');

        return (int) trim(Artisan::output());
    };
    expect($asked())->toBe(1);
    goSwitch(false);
    expect($asked())->toBe(0);
    goSwitch(true);
    config(['trik.outbox.redpanda.proxy_url' => '']);
    expect($asked())->toBe(0); // without Redpanda's address nothing is handed over
});
