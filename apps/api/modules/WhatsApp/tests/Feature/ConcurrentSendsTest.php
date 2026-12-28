<?php

declare(strict_types=1);

use App\Support\Queue\CampaignQueue;
use App\Support\Queue\LongQueue;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\BroadcastStats;
use Modules\WhatsApp\Application\CampaignHold;
use Modules\WhatsApp\Application\CancelBroadcast;
use Modules\WhatsApp\Application\Dispatcher\NumberPace;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\Sending\BroadcastSends;
use Modules\WhatsApp\Application\Sending\OpenCalls;
use Modules\WhatsApp\Application\Sending\SettleOpenCalls;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\SendTag;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\GraphApi;
use Modules\Workspaces\Application\WorkspaceSuspensions;

/** A customer's job beside a campaign: when it ran, and how many calls the worker had open then. */
final class CustomersJob implements ShouldQueue
{
    use Dispatchable;

    public static float $queuedAt = 0.0;

    public static ?float $ranAt = null;

    public static ?int $open = null;

    public function __construct(public ?string $queue = null)
    {
        $this->queue = config('whatsapp.queue');
        self::$queuedAt = microtime(true);
    }

    public function handle(): void
    {
        self::$ranAt = microtime(true);
        self::$open = app(OpenCalls::class)->open();
    }
}

/*
 * One worker with many calls to WhatsApp on their way at once (BroadcastRun), against a server on this machine that answers
 * as slowly as WhatsApp does, over real connections.
 */
beforeEach(function (): void {
    // the clock and the pauses as in production: in Redis, not in this process
    config(['cache.default' => 'redis']);
    app()->forgetInstance('cache.store');
    app()->forgetInstance(Repository::class);
    Http::allowStrayRequests(['http://127.0.0.1:*']); // csGraph(), and never WhatsApp: another address is refused,
    $this->elsewhere = [];                             // and fails the test
    Event::listen(RequestSending::class, function (RequestSending $e): void {
        $host = (string) parse_url($e->request->url(), PHP_URL_HOST);
        $host === '127.0.0.1' || $this->elsewhere[] = $host;
        $this->calledAt[] = microtime(true); // on a busy machine the server hears of some late, and of the next ones on time
    });
    $this->graph = null;
    $this->calledAt = [];
});
afterEach(function (): void {
    $this->graph?->stop();
    expect($this->elsewhere)->toBe([]);
});

/** @param array<string, mixed> $plan see graph-api.php */
function csGraph(array $plan = ['ms' => 150]): GraphApi
{
    $graph = new GraphApi($plan);
    config(['whatsapp.providers.meta_cloud.graph_url' => $graph->url, 'whatsapp.providers.360dialog.base_url' => $graph->url]);

    return test()->graph = $graph;
}

function csPhone(int $i): string
{
    return (string) (201000000000 + $i);
}

/** A shop with a number and a campaign of $count messages; nobody sends it yet. @return array{ws: string, number: WhatsAppNumber, broadcast: string} */
function csCampaign(int $count, Provider $provider = Provider::MetaCloud): array
{
    $ws = ownerWithWorkspace()['workspace'];
    $number = inWs($ws, fn (): WhatsAppNumber => WhatsAppNumber::query()->forceCreate(['id' => (string) Str::uuid7(), 'provider' => $provider, 'external_id' => 'PNID-'.Str::random(8), 'waba_id' => '1',
        'credentials' => $provider === Provider::MetaCloud ? ['access_token' => 'meta-token', 'appsecret_proof' => 'the-proof'] : ['api_key' => 'd360-key'], 'status' => 'active']));
    $campaign = ['ws' => $ws, 'number' => $number, 'broadcast' => (string) Str::uuid7()];
    inWs($ws, fn (): int => app(SendBroadcast::class)->handle($number, $campaign['broadcast'], new TemplateMessage('summer_sale', 'ar'), array_map(fn (int $i): PhoneNumber => PhoneNumber::fromString(csPhone($i)), range(1, $count))));

    return $campaign;
}

/** One drain job, not in a worker. @param array{ws: string, number: WhatsAppNumber, broadcast: string} $campaign */
function csRun(array $campaign): DrainBroadcast
{
    $job = (new DrainBroadcast($campaign['number']->id, $campaign['broadcast'], new TemplateMessage('summer_sale', 'ar')))->withFakeQueueInteractions();
    inWs($campaign['ws'], fn () => $job->handle(app(ProviderRegistry::class)));

    return $job;
}

/** The counters, which must be what the sends say. @return array<string, int> */
function csCounts(array $campaign): array
{
    return inWs($campaign['ws'], function () use ($campaign): array {
        $c = app(BroadcastStats::class)->of($campaign['broadcast']);
        $counted = array_filter(['queued' => $c->queued, 'sent' => $c->sent, 'failed' => $c->failed, 'cancelled' => $c->cancelled]);
        expect($counted)->toEqual(DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $campaign['broadcast'])->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all());

        return $counted;
    });
}

function csSend(array $campaign, int $i): object
{
    return inWs($campaign['ws'], fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $campaign['broadcast'])->where('contact_phone', csPhone($i))->first());
}

/** The most requests there were in any second. @param list<float> $times */
function csMostInASecond(array $times): int
{
    $most = 0;
    foreach ($times as $i => $time) {
        $most = max($most, count(array_filter(array_slice($times, $i), fn (float $t): bool => $t < $time + 1.0)));
    }

    return $most;
}

/** Sends that are begun and not called yet at most: a tenth of a second's worth, and half of the one before. */
const CS_BEGUN = 12;

/** How many were called after that moment: a number, not a time, so a busy machine changes nothing. */
function csCalledAfter(float $moment): int
{
    return count(array_filter(test()->calledAt, fn (float $at): bool => $at > $moment));
}

describe('one run', function (): void {
    beforeEach(fn () => Queue::fake([DrainBroadcast::class]));

    it('can\'t reach WhatsApp from here, should a test forget its server', function (): void {
        $campaign = csCampaign(1);
        csRun($campaign);
        expect($this->elsewhere)->toBe(['graph.facebook.com'])->and(csSend($campaign, 1)->status)->toBe('queued')
            ->and(json_decode(csSend($campaign, 1)->error, true)['message'])->toBe('The message could not be sent.'); // refused before it went out
        $this->elsewhere = [];
    });

    it('reaches the number\'s own rate, never passes it, and asks the database a few times for many messages', function (Provider $provider): void {
        $graph = csGraph(['ms' => 150]);
        $campaign = csCampaign(200, $provider);
        [$statements, $commits] = [0, 0];
        DB::listen(function () use (&$statements): void {
            $statements++;
        });
        Event::listen(TransactionCommitted::class, function () use (&$commits): void {
            $commits++;
        });
        $began = microtime(true);
        csRun($campaign);
        $took = microtime(true) - $began;

        $asked = $graph->asked();
        // one after the other they took 30 seconds; at 76 a second it is 2.6 and the last answer
        expect($took)->toBeLessThan(6.0)
            ->and(csCounts($campaign))->toBe(['sent' => 200])->and(max($graph->times()))->toBe(1)
            ->and(csMostInASecond($this->calledAt))->toBeLessThanOrEqual(80)
            ->and(max(array_column($asked, 'open')))->toBeGreaterThan(5)->toBeLessThanOrEqual(25)
            // on kept connections, with the number's own key
            ->and(count(array_filter($asked, fn (array $a): bool => $a['kept'] > 0)))->toBeGreaterThan(150)
            ->and($asked[199]['head'])->toContain($provider === Provider::MetaCloud ? 'Bearer meta-token' : 'd360-key')
            // Meta gives the row's id back with each receipt: also for a message whose answer never comes (LateReceiptsTest)
            ->and($asked[199]['tag'])->toBe($provider === Provider::MetaCloud ? SendTag::of(csSend($campaign, (int) $asked[199]['to'] - (int) csPhone(0))->id) : null)
            ->and(count(array_unique(array_column($asked, 'tag'))))->toBe($provider === Provider::MetaCloud ? 200 : 1)
            ->and($statements / 200)->toBeLessThan(1.2)->and($commits / 200)->toBeLessThan(0.5) // it was 3.2 and 1, and as many begins on their own
            ->and(csSend($campaign, 7))->provider_message_id->toBe('wamid.'.csPhone(7))->attempts->toBe(1)->lease_until->toBeNull()->sent_at->not->toBeNull();
    })->with([Provider::MetaCloud, Provider::Dialog360]);

    it('opens as many calls as the answers take time, and no more than a hundred', function (): void {
        $graph = csGraph(['ms' => 700]);
        $campaign = csCampaign(150);
        csRun($campaign);
        expect(max(array_column($graph->asked(), 'open')))->toBeGreaterThan(40)->toBeLessThanOrEqual(OpenCalls::MOST)->and(csCounts($campaign))->toBe(['sent' => 150]);

        $graph->plan(['ms' => 700]);
        config(['whatsapp.default_messages_per_second' => 1000]);
        $fast = csCampaign(300);
        csRun($fast);
        expect(max(array_column($graph->asked(), 'open')))->toBeGreaterThan(80)->toBeLessThanOrEqual(OpenCalls::MOST)->and(csCounts($fast))->toBe(['sent' => 300]);
    });

    it('never sends a message twice when a kept connection closes without an answer', function (): void {
        // curl would send the request again by itself on a new connection, and the customer would have the message twice
        // Answered at once and far apart, so each finds an open connection that waits for work. One right after another didn't always: the one before
        // had just closed its connection, and with the others busy the next one opened a new one, where there is nothing to try.
        $closed = [15, 25, 35];
        $graph = csGraph(['ms' => 0, 'to' => array_fill_keys(array_map(csPhone(...), $closed), [['do' => 'close'], []])]);
        $campaign = csCampaign(40);
        csRun($campaign);

        $asked = collect($graph->asked())->keyBy('to');
        expect(max(array_map(fn (int $i): int => $asked[csPhone($i)]['kept'], $closed)))->toBeGreaterThan(0)
            ->and(max($graph->times()))->toBe(1)
            ->and(csCounts($campaign))->toBe(['sent' => 37, 'failed' => 3]);
        foreach ($closed as $i) {
            expect(json_decode(csSend($campaign, $i)->error, true))->toEqual(DrainBroadcast::IN_DOUBT);
        }
    });

    it('reads what comes back as one message at a time does', function (): void {
        $said = fn (int $code): string => json_encode(['error' => ['message' => "said Meta\0", 'code' => $code]]);
        csGraph(['ms' => 20, 'to' => [
            csPhone(2) => [['status' => 400, 'body' => $said(131026)]],
            csPhone(3) => [['status' => 502, 'base64' => base64_encode("<html>\xff Bad Gateway</html>")]],
            csPhone(4) => [['status' => 500, 'body' => $said(131016)], []],
            csPhone(5) => [['do' => 'cut']],
            csPhone(6) => [['status' => 400, 'body' => $said(131026), 'do' => 'cut']],
            csPhone(7) => [['body' => '{}']],
        ]]);
        $campaign = csCampaign(8);
        $job = csRun($campaign);

        $code = fn (int $i): ?string => json_decode((string) csSend($campaign, $i)->error, true)['code'] ?? null;
        expect(csCounts($campaign))->toBe(['queued' => 2, 'sent' => 2, 'failed' => 4])
            ->and([$code(2), $code(3), $code(4), $code(5), $code(6), $code(7)])->toBe(['131026', 'send-outcome-unknown', '131016', 'send-outcome-unknown', null, null])
            ->and(csSend($campaign, 4))->attempts->toBe(1)->lease_until->not->toBeNull();
        $job->assertReleased(3); // when the one WhatsApp put off may go again: 2 seconds, and never in the second before
    });

    it('stops at once when WhatsApp throttles, and nobody else calls until it is over', function (): void {
        $graph = csGraph(['ms' => 100, 'to' => [csPhone(20) => [['ms' => 10, 'status' => 429, 'headers' => "Retry-After: 30\r\n", 'body' => '{"error":{"code":130429,"message":"slow down"}}']]]]);
        $campaign = csCampaign(100);
        $job = csRun($campaign);

        $asked = $graph->asked();
        $refused = collect($asked)->firstWhere('to', csPhone(20))['at'];
        expect(csCalledAfter($refused + 0.01))->toBeLessThanOrEqual(CS_BEGUN) // the answer took 10 ms
            ->and(csCounts($campaign))->toEqual(['queued' => 101 - count($asked), 'sent' => count($asked) - 1])
            ->and(SendRate::coolingFor($campaign['number']->id))->toBeGreaterThan(27);
        // what was begun and not sent yet is free, and counts no attempt
        expect(inWs($campaign['ws'], fn () => DB::table('whatsapp_broadcast_sends')->where('status', 'queued')->where(fn ($q) => $q->where('attempts', '>', 0)->orWhereNotNull('lease_until'))->pluck('contact_phone')->all()))->toBe([csPhone(20)]);
        $job->assertReleased();
        csRun($campaign);
        expect($graph->asked())->toHaveCount(count($asked));
    });

    it('gives up nobody because the number was throttled again and again', function (): void {
        $slower = ['status' => 429, 'headers' => "Retry-After: 1\r\n", 'body' => '{"error":{"code":130429,"message":"slow down"}}'];
        csGraph(['ms' => 5, 'to' => [csPhone(1) => [...array_fill(0, 7, $slower), []]]]);
        $campaign = csCampaign(1);
        foreach (range(1, 8) as $_) {
            csRun($campaign);
            $this->travel(3)->seconds();
            inWs($campaign['ws'], fn () => DB::update("update whatsapp_broadcast_sends set lease_until = null where status = 'queued'"));
        }
        expect(csCounts($campaign))->toBe(['sent' => 1])->and(csSend($campaign, 1)->attempts)->toBe(8);
    });

    it('loses no more customers to an outage than were being called when it began', function (): void {
        $graph = csGraph(['ms' => 100]);
        $campaign = csCampaign(200);
        // after the thirtieth message every answer is a gateway's
        $graph->plan(['ms' => 100, 'to' => array_fill_keys(array_map(csPhone(...), range(1, 30)), [[]]), 'all' => ['status' => 502, 'body' => '<html>']]);
        csRun($campaign);

        $counts = csCounts($campaign);
        expect($counts['sent'])->toBe(30)->and($counts['failed'])->toBeGreaterThanOrEqual(8)->toBeLessThan(20)
            ->and(CampaignHold::secondsFor($campaign['number']->id))->toBeGreaterThan(0);
        // then one call at a time asks whether it is over
        $before = count($graph->asked());
        $this->travel(3)->seconds();
        csRun($campaign);
        expect($graph->asked())->toHaveCount($before + 1)->and(CampaignHold::callsAfter(CampaignHold::failures($campaign['number']->id)))->toBe(1);
        $graph->plan(['ms' => 20]);
        $this->travel(10)->seconds();
        csRun($campaign);
        expect(csCounts($campaign)['sent'])->toBe(200 - $before - 1 + 30)->and(max($graph->times()))->toBe(1);
    });

    it('begins nobody after a cancel, and what was on its way counts as what became of it', function (): void {
        $graph = csGraph(['ms' => 200]);
        $campaign = csCampaign(200);
        $cancelled = null;
        // as the seller does it, from another process: between two of the run's transactions
        Event::listen(TransactionCommitted::class, function () use ($campaign, $graph, &$cancelled): void {
            if ($cancelled === null && count($graph->asked()) >= 40) {
                $cancelled = microtime(true);
                app(CancelBroadcast::class)->handle($campaign['broadcast']);
            }
        });
        csRun($campaign);

        $asked = $graph->asked();
        expect($cancelled)->not->toBeNull()->and(csCalledAfter($cancelled))->toBeLessThanOrEqual(CS_BEGUN)
            ->and(csCounts($campaign))->toEqual(['sent' => count($asked), 'cancelled' => 200 - count($asked)]);
    });

    it('stops for a suspended workspace and a disconnected number within a moment, not at the next run', function (Closure $stop): void {
        $graph = csGraph(['ms' => 100]);
        $campaign = csCampaign(150);
        $stopped = null;
        Event::listen(TransactionCommitted::class, function () use ($campaign, $graph, $stop, &$stopped): void {
            if ($stopped === null && count($graph->asked()) >= 30) {
                $stopped = microtime(true);
                $stop($campaign);
            }
        });
        csRun($campaign);
        $asked = $graph->asked();
        expect($stopped)->not->toBeNull()->and(csCalledAfter($stopped))->toBeLessThanOrEqual(CS_BEGUN)
            ->and(csCounts($campaign))->toEqual(['sent' => count($asked), 'queued' => 150 - count($asked)])
            ->and(inWs($campaign['ws'], fn () => DB::table('whatsapp_broadcast_sends')->whereNotNull('lease_until')->count()))->toBe(0);
    })->with([
        'suspended' => fn (array $c) => app(WorkspaceSuspensions::class)->suspend($c['ws'], 'spam'),
        'disconnected' => fn (array $c) => WhatsAppNumber::query()->whereKey($c['number']->id)->update(['status' => 'disconnected']),
    ]);

    it('keeps the outcomes while PostgreSQL is away for a moment, and while it starts again', function (string $says): void {
        csGraph(['ms' => 20]);
        $campaign = csCampaign(3);
        $sends = inWs($campaign['ws'], fn (): array => app(BroadcastSends::class)->begin($campaign['broadcast'], $campaign['number']->id, 3));
        $away = 2;
        DB::beforeExecuting(function (string $sql) use (&$away, $says): void {
            if ((str_starts_with($sql, 'with o as') || str_contains($sql, 's.attempts - 1')) && $away-- > 0) {
                throw new RuntimeException($says);
            }
        });
        // and a value it doesn't take costs only its own message
        $outcomes = array_map(fn (object $s): array => ['send' => $s, 'result' => 'sent', 'message_id' => 'wamid.'.$s->contact_phone], $sends);
        $outcomes[1]['message_id'] = str_repeat('x', 300);
        inWs($campaign['ws'], fn () => app(BroadcastSends::class)->finish($campaign['broadcast'], $outcomes));
        expect(csCounts($campaign))->toBe(['queued' => 1, 'sent' => 2])->and(csSend($campaign, 2)->attempts)->toBe(1);
        inWs($campaign['ws'], fn () => app(BroadcastSends::class)->finish($campaign['broadcast'], $outcomes)); // written twice: counted once
        expect(csCounts($campaign))->toBe(['queued' => 1, 'sent' => 2]);

        // nor is a customer lost who was never called
        $away = 2;
        inWs($campaign['ws'], fn () => app(BroadcastSends::class)->release([$sends[1]]));
        expect(csSend($campaign, 2))->attempts->toBe(0)->lease_until->toBeNull();
    })->with([
        'lost' => 'SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly',
        'starting' => 'SQLSTATE[08006] [7] connection to server at "postgres" (172.18.0.3), port 5432 failed: FATAL:  the database system is starting up',
    ]);

    it('hands back only what is still its own: said twice, it never frees what another worker is calling', function (): void {
        $campaign = csCampaign(1);
        $sends = app(BroadcastSends::class);
        inWs($campaign['ws'], function () use ($campaign, $sends): void {
            $begin = fn (): array => $sends->begin($campaign['broadcast'], $campaign['number']->id, 1);
            $mine = $begin();
            $sends->release($mine);
            [$theirs] = $begin(); // another worker, with the same number of attempts, and its call is open
            $sends->release($mine); // PostgreSQL did it the first time and went away before it said so
            expect($theirs->attempts)->toBe($mine[0]->attempts)->and($begin())->toBe([])
                ->and(DB::table('whatsapp_broadcast_sends')->where('id', $theirs->id)->first())->attempts->toBe(1)->lease_until->not->toBeNull();
        });
    });

    it('says so when an outcome finds no send to be written to', function (): void {
        Exceptions::fake();
        [$campaign, $other] = [csCampaign(1), csCampaign(1)];
        $sends = app(BroadcastSends::class);
        $outcomes = array_map(fn (object $s): array => ['send' => $s, 'result' => 'sent', 'message_id' => 'wamid.x'], inWs($campaign['ws'], fn (): array => $sends->begin($campaign['broadcast'], $campaign['number']->id, 1)));
        inWs($other['ws'], fn () => $sends->finish($campaign['broadcast'], $outcomes)); // row-level security hides it
        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'found no send'));
        foreach ([1, 2] as $_) {
            inWs($campaign['ws'], fn () => $sends->finish($campaign['broadcast'], $outcomes)); // written before: nothing to say
        }
        Exceptions::assertReportedCount(1);
        expect(csCounts($campaign))->toBe(['sent' => 1]);
    });

    it('never lets an old outcome touch a newer attempt, and corrects one given up as unknown', function (): void {
        $campaign = csCampaign(2);
        $sends = app(BroadcastSends::class);
        inWs($campaign['ws'], function () use ($campaign, $sends): void {
            [$a, $b] = $sends->begin($campaign['broadcast'], $campaign['number']->id, 10);
            expect($sends->begin($campaign['broadcast'], $campaign['number']->id, 10))->toBe([]);
            $again = ['send' => $a, 'result' => 'retry', 'error' => ['code' => '131016'], 'wait' => 0];
            $sends->finish($campaign['broadcast'], [$again]);
            DB::update('update whatsapp_broadcast_sends set lease_until = null where id = ?', [$a->id]);
            [$second] = $sends->begin($campaign['broadcast'], $campaign['number']->id, 10);
            expect($second)->id->toBe($a->id)->attempts->toBe(2)->and(json_decode($second->error, true))->toBe(['code' => '131016']);
            $sends->finish($campaign['broadcast'], [$again]);
            $sends->release([$a]);
            expect(DB::table('whatsapp_broadcast_sends')->where('id', $a->id)->first())->attempts->toBe(2)->error->toBeNull()->lease_until->not->toBeNull();

            // handed back it is as before: it waits for its next try, not in doubt
            $sends->release([$second]);
            expect(DB::table('whatsapp_broadcast_sends')->where('id', $a->id)->first())->attempts->toBe(1)->error->not->toBeNull()->lease_until->toBeNull();

            // the worker was away for so long that another run gave its send up
            DB::update("update whatsapp_broadcast_sends set lease_until = now() - interval '1 second' where id = ?", [$b->id]);
            $sends->failInDoubt($campaign['broadcast']);
            expect(DB::table('whatsapp_broadcast_sends')->where('id', $b->id)->value('status'))->toBe('failed');
            $sends->finish($campaign['broadcast'], [['send' => $b, 'result' => 'sent', 'message_id' => 'wamid.late']]);
        });
        expect(csCounts($campaign))->toBe(['queued' => 1, 'sent' => 1])->and(csSend($campaign, 2))->error->toBeNull()->failed_at->toBeNull();
    });
});

describe('the number\'s clock', function (): void {
    beforeEach(function (): void {
        Queue::fake([DrainBroadcast::class]);
        $this->campaign = csCampaign(1);
        $this->number = $this->campaign['number'];
        $this->moments = fn (int $count = 1, float $within = 3600.0): array => inWs($this->campaign['ws'], fn (): array => SendRate::moments($this->number, $count, $within));
    });

    it('gives everybody moments one after the other, and none that is far away', function (): void {
        expect(($this->moments)(38))->toEqual(['wait' => 0.0, 'gap' => 1 / 76, 'cooling' => 0]);
        // half a second is taken: a reply comes after it, a campaign that looks a quarter of a second ahead takes nothing
        expect(($this->moments)(8, 0.25)['wait'])->toBeGreaterThan(0.3)
            ->and(($this->moments)()['wait'])->toEqualWithDelta(0.5, 0.1);
        $before = microtime(true);
        inWs($this->campaign['ws'], fn (): int => SendRate::turn($this->number));
        expect(microtime(true) - $before)->toBeGreaterThan(0.2)->toBeLessThan(0.6);
    });

    it('is the database\'s for a number that was handed to the Go dispatcher', function (): void {
        inWs($this->campaign['ws'], fn () => NumberPace::share($this->number)); // its first moment is a second away
        expect(($this->moments)(8, 0.25)['wait'])->toBeGreaterThan(0.25);
        $first = ($this->moments)(38)['wait'];
        expect($first)->toBeGreaterThan(0.5)->and(($this->moments)()['wait'])->toEqualWithDelta($first + 0.5, 0.1);
        inWs($this->campaign['ws'], fn () => NumberPace::pause($this->number->id, 20));
        expect(($this->moments)(8, 0.25)['cooling'])->toBeGreaterThan(17);
    });

    it('keeps two workers and the replies beside them within the number\'s rate', function (): void {
        $graph = csGraph(['ms' => 100]);
        $campaign = csCampaign(150);
        $replies = [];
        // a second worker and a team that answers, as the clock sees them
        Event::listen(TransactionCommitted::class, function () use ($campaign, &$replies): void {
            $given = SendRate::moments($campaign['number'], 4);
            array_push($replies, ...array_map(fn (int $i): float => microtime(true) + $given['wait'] + $i * $given['gap'], range(0, 3)));
        });
        csRun($campaign);
        $all = [...$this->calledAt, ...$replies];
        sort($all);
        expect(count($replies))->toBeGreaterThan(40)->and(csMostInASecond($all))->toBeLessThanOrEqual(80);
    });
});

describe('in a worker', function (): void {
    beforeEach(function (): void {
        $this->queue = useRedisQueue();
        $this->worker = app('queue.worker')->setName('default'); // as `queue:work --queue=default`
        $this->work = fn () => $this->worker->runNextJob('redis', $this->queue, new WorkerOptions(sleep: 0));
        $this->lane = fn (array $c): string => CampaignQueue::PREFIX.$c['ws'].':'.$c['broadcast'];
        [CustomersJob::$ranAt, CustomersJob::$open] = [null, null];
    });

    it('makes way for a customer within about a second while WhatsApp hangs, and loses no answer', function (): void {
        // every call from the tenth on takes 3 seconds: longer than anybody may wait
        $graph = csGraph(['ms' => 3000, 'to' => array_fill_keys(array_map(csPhone(...), range(1, 9)), [['ms' => 50]])]);
        $campaign = csCampaign(100);
        Event::listen(TransactionCommitted::class, function () use ($graph): void {
            if (CustomersJob::$queuedAt === 0.0 && count($graph->asked()) >= 9) {
                CustomersJob::dispatch();
            }
        });
        CustomersJob::$queuedAt = 0.0;
        ($this->work)();
        ($this->work)();

        expect(CustomersJob::$ranAt - CustomersJob::$queuedAt)->toBeLessThan(1.6)
            ->and(CustomersJob::$open)->toBeGreaterThan(5); // still waiting for WhatsApp, while the worker isn't
        $open = CustomersJob::$open;
        $done = csCounts($campaign)['sent'];
        expect(Queue::connection('redis')->size(($this->lane)($campaign)))->toBe(1); // somebody goes on

        // the answers come while the worker does other things, and are written between two jobs
        for ($until = microtime(true) + 6; app(OpenCalls::class)->open() > 0 && microtime(true) < $until; usleep(20_000)) {
            event(new Looping('redis', $this->queue, new WorkerOptions));
        }
        expect(csCounts($campaign))->toEqual(['queued' => 100 - $done - $open, 'sent' => $done + $open])->and(max($graph->times()))->toBe(1);
    });

    it('has no call open when a job that takes minutes begins', function (): void {
        csGraph(['ms' => 600]);
        $campaign = csCampaign(20);
        config(['whatsapp.broadcast_run_seconds' => 0]); // one message a run: the call stays open
        ($this->work)();
        expect(app(OpenCalls::class)->open())->toBe(1);
        $long = new CustomersJob;
        $long->queue = LongQueue::NAME;
        dispatch($long);
        config(['whatsapp.queue' => 'nothing-of-the-campaign']);
        $this->worker->runNextJob('redis', LongQueue::NAME, new WorkerOptions(sleep: 0));
        expect(CustomersJob::$ranAt)->not->toBeNull()->and(CustomersJob::$open)->toBe(0)->and(csCounts($campaign))->toBe(['queued' => 19, 'sent' => 1]);
    });

    it('reads the answers that came while it did something long, before it gives up any', function (): void {
        $graph = csGraph(['ms' => 400]);
        $campaign = csCampaign(20);
        config(['whatsapp.broadcast_run_seconds' => 0]); // one message a run: the call stays open
        ($this->work)();
        expect(app(OpenCalls::class)->open())->toBe(1)->and($graph->asked())->toHaveCount(1);
        $call = array_values((new ReflectionProperty(OpenCalls::class, 'open'))->getValue(app(OpenCalls::class)))[0];
        usleep(700_000);
        (new ReflectionProperty($call, 'started'))->setValue($call, hrtime(true) / 1e9 - 600); // ten minutes of an export
        event(new Looping('redis', $this->queue, new WorkerOptions));
        expect(csCounts($campaign))->toBe(['queued' => 19, 'sent' => 1]);

        // one that has no answer by then is given up, and its customer never asked for again
        $graph->plan(['all' => ['do' => 'hang']]);
        ($this->work)();
        [$call] = array_values((new ReflectionProperty(OpenCalls::class, 'open'))->getValue(app(OpenCalls::class)));
        (new ReflectionProperty($call, 'started'))->setValue($call, hrtime(true) / 1e9 - 16);
        event(new Looping('redis', $this->queue, new WorkerOptions));
        expect(csCounts($campaign))->toBe(['queued' => 18, 'sent' => 1, 'failed' => 1])->and(json_decode(csSend($campaign, 2)->error, true))->toEqual(DrainBroadcast::IN_DOUBT);
    });

    it('writes each seller\'s answers in their own workspace, and comes back for what WhatsApp put off', function (): void {
        $later = ['ms' => 600, 'status' => 500, 'body' => '{"error":{"code":131016,"message":"later"}}'];
        csGraph(['ms' => 600, 'to' => [csPhone(1) => [[], $later]]]); // both sellers write to the same customers
        config(['whatsapp.broadcast_run_seconds' => 0]);
        [$one, $two] = [csCampaign(1), csCampaign(1)];
        ($this->work)();
        ($this->work)();
        expect(app(OpenCalls::class)->open())->toBe(2);
        $away = 3; // PostgreSQL starts again just then
        DB::beforeExecuting(function (string $sql) use (&$away): void {
            if (str_contains($sql, 'set_config') && $away-- > 0) {
                throw new RuntimeException('SQLSTATE[08006] [7] connection to server failed: FATAL:  the database system is starting up');
            }
        });
        for ($until = microtime(true) + 3; ! app(OpenCalls::class)->none() && microtime(true) < $until; usleep(20_000)) {
            event(new Looping('redis', $this->queue, new WorkerOptions));
        }
        $counts = [csCounts($one), csCounts($two)];
        sort($counts);
        expect($counts)->toEqualCanonicalizing([['sent' => 1], ['queued' => 1]]);
        $waits = csCounts($one) === ['queued' => 1] ? $one : $two;
        expect(Queue::connection('redis')->delayedSize(($this->lane)($waits)))->toBeGreaterThan(0);
    });

    it('stays in its own workspace when PostgreSQL blinks while it writes another seller\'s answer', function (): void {
        csGraph(['ms' => 150]);
        config(['whatsapp.broadcast_run_seconds' => 0]);
        [$one, $two] = [csCampaign(1), csCampaign(60)];
        ($this->work)(); // leaves its call open
        expect(app(OpenCalls::class)->open())->toBe(1);
        config(['whatsapp.broadcast_run_seconds' => 30]);
        $away = null;
        foreach (array_unique([DB::getDefaultConnection(), app(Shards::class)->app(config('shards.placement') ?? app(Shards::class)->ids()[0])]) as $name) {
            DB::connection($name)->beforeExecuting(function (string $sql, array $bindings) use ($one, &$away): void {
                if (str_contains($sql, 'set_config') && in_array($one['ws'], $bindings, true) && ($away ??= true)) {
                    $away = false;
                    throw new RuntimeException('SQLSTATE[08006] [7] connection to server failed: FATAL:  the database system is starting up');
                }
            });
        }
        ($this->work)(); // the other seller's run settles it on the way
        expect($away)->toBeFalse()->and(csCounts($one))->toBe(['sent' => 1])->and(csCounts($two))->toBe(['sent' => 60])
            ->and(app(TenantContext::class)->id())->toBeNull();
    });

    it('gives two sellers the same share, also with their calls open side by side', function (): void {
        $graph = csGraph(['ms' => 150]);
        [$one, $two] = [csCampaign(300), csCampaign(300)];
        foreach (range(1, 6) as $_) { // turns of a second, three for each
            event(new Looping('redis', $this->queue, new WorkerOptions));
            ($this->work)();
        }
        app(SettleOpenCalls::class)->settle(3.0);
        [$first, $second] = [csCounts($one)['sent'], csCounts($two)['sent']];
        expect($first + $second)->toBeGreaterThan(300)->toBe(count($graph->asked()))
            ->and(min($first, $second) / max($first, $second))->toBeGreaterThan(0.6);
    });
});

/*
 * Workers as in production: processes of their own, so the rows are committed through the owner's connection and removed afterwards, as in
 * StatusLockOrderTest.
 */
describe('a worker that is killed', function (): void {
    beforeEach(function (): void {
        [$this->org, $this->ws, $this->number, $this->broadcast] = array_map(fn (): string => (string) Str::uuid7(), range(1, 4));
        $shard = config('shards.placement') ?? app(Shards::class)->ids()[0];
        $this->owner = fn (): Connection => DB::connection(app(Shards::class)->owner($shard));
        $this->databases = array_unique(['owner', app(Shards::class)->owner($shard)]);
        foreach ($this->databases as $name) {
            DB::connection($name)->table('workspaces_organizations')->insert(['id' => $this->org, 'name' => 'Killed', 'created_at' => now(), 'updated_at' => now()]);
            DB::connection($name)->table('workspaces')->insert(['id' => $this->ws, 'organization_id' => $this->org, 'name' => 'Killed', 'slug' => 'killed-'.$this->ws, 'shard' => $shard, 'created_at' => now(), 'updated_at' => now()]);
        }
        ($this->owner)()->table('whatsapp_numbers')->insert(['id' => $this->number, 'workspace_id' => $this->ws, 'provider' => 'meta_cloud', 'external_id' => 'killed', 'credentials' => encrypt(json_encode(['access_token' => 't']), false), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->queue = useRedisQueue();
        $this->workers = collect();
        $this->graph = csGraph(['ms' => 400]);
        foreach (array_chunk(range(1, 150), 100) as $some) {
            ($this->owner)()->table('whatsapp_broadcast_sends')->insert(array_map(fn (int $i): array => ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'number_id' => $this->number,
                'broadcast_id' => $this->broadcast, 'contact_phone' => csPhone($i), 'template' => 'summer_sale', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()], $some));
        }
        ($this->owner)()->table('whatsapp_broadcast_stats')->insert(['broadcast_id' => $this->broadcast, 'workspace_id' => $this->ws, 'number_id' => $this->number, 'queued' => 150, 'created_at' => now(), 'updated_at' => now()]);
        $this->status = fn (): array => ($this->owner)()->table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
    });
    afterEach(function (): void {
        foreach ($this->workers as $process) {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
        $redis = Queue::connection('redis')->getConnection();
        foreach (['', ':notify', ':delayed', ':reserved'] as $part) {
            $redis->del('queues:'.$this->queue.$part, 'queues:'.CampaignQueue::PREFIX."{$this->ws}:{$this->broadcast}{$part}");
        }
        foreach ($this->databases as $name) {
            DB::connection($name)->table('workspaces')->where('id', $this->ws)->delete(); // cascades
            DB::connection($name)->table('workspaces_organizations')->where('id', $this->org)->delete();
        }
    });

    /** @return resource `queue:work`, as production starts it */
    function csWorker(array $env = []): mixed
    {
        $process = proc_open([PHP_BINARY, 'artisan', 'queue:work', 'redis', '--queue='.test()->queue, '--name=default', '--sleep=0.1', '--tries=3', '--max-time=60'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, base_path(), [
            ...getenv(), 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'QUEUE_CONNECTION' => 'redis', 'CACHE_STORE' => 'redis', 'WHATSAPP_QUEUE' => test()->queue,
            'META_GRAPH_URL' => test()->graph->url, 'D360_BASE_URL' => test()->graph->url, ...$env,
        ]);
        expect($process)->not->toBeFalse();
        test()->workers->push($process);

        return $process;
    }

    it('with many calls on their way: nobody gets a second message, each of them is given up, the rest is sent, and the counters are right', function (): void {
        $drain = fn () => inWs($this->ws, function (): void {
            DrainBroadcast::dispatch($this->number, $this->broadcast, new TemplateMessage('summer_sale', 'ar'));
        });
        $worker = csWorker();
        $drain();
        for ($until = microtime(true) + 20; count($this->graph->asked()) < 60 && microtime(true) < $until; usleep(10_000));
        posix_kill(proc_get_status($worker)['pid'], SIGKILL);
        usleep(700_000); // WhatsApp took them all the same
        $asked = $this->graph->asked();
        $open = 150 - (($this->status)()['sent'] ?? 0);
        $unknown = ($this->owner)()->table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->where('status', 'queued')->where('attempts', '>', 0)->whereNull('error')->pluck('contact_phone')->all();
        // everything that was called is known or in doubt, and few are in doubt that never were
        expect(count($unknown))->toBeGreaterThan(10)->toBeLessThan(80)
            ->and(array_diff(array_column($asked, 'to'), $unknown, ($this->owner)()->table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->where('status', 'sent')->pluck('contact_phone')->all()))->toBe([])
            ->and(count($unknown) - (count($asked) - (150 - $open)))->toBeLessThanOrEqual(8);

        csWorker();
        $drain();
        for ($until = microtime(true) + 20; (($this->status)()['queued'] ?? 0) > count($unknown) && microtime(true) < $until; usleep(20_000));
        // their time is over: the job that waits for it looks again
        ($this->owner)()->update("update whatsapp_broadcast_sends set lease_until = now() - interval '1 second' where broadcast_id = ? and status = 'queued'", [$this->broadcast]);
        $drain();
        for ($until = microtime(true) + 10; isset(($this->status)()['queued']) && microtime(true) < $until; usleep(20_000));

        expect(($this->status)())->toEqual(['sent' => 150 - count($unknown), 'failed' => count($unknown)])
            ->and(max($this->graph->times()))->toBe(1)
            ->and((array) ($this->owner)()->table('whatsapp_broadcast_stats')->where('broadcast_id', $this->broadcast)->first(['queued', 'sent', 'failed']))->toBe(['queued' => 0, 'sent' => 150 - count($unknown), 'failed' => count($unknown)])
            ->and(($this->owner)()->table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->where('status', 'failed')->distinct()->pluck(DB::raw("error->>'code' as code"))->all())->toBe(['send-outcome-unknown']);

        // and when WhatsApp reports on those it has, they count as delivered (LateReceipts); who was begun and never called stays failed
        $tags = array_filter(array_column($this->graph->asked(), 'tag', 'to'), fn (string $to): bool => in_array($to, $unknown, false), ARRAY_FILTER_USE_KEY);
        $statuses = array_map(fn (int|string $to, string $tag): array => ['id' => 'wamid.'.$to, 'status' => 'delivered', 'timestamp' => (string) time(), 'recipient_id' => (string) $to, 'biz_opaque_callback_data' => $tag], array_keys($tags), $tags);
        ($this->owner)()->table('whatsapp_webhook_events')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'number_id' => $this->number, 'provider' => 'meta_cloud', 'only_statuses' => true, 'created_at' => now(),
            'payload' => json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => 'killed'], 'statuses' => $statuses]]]]]])]);
        inWs($this->ws, fn () => ProcessWebhookEvents::wake($this->ws));
        for ($until = microtime(true) + 20; (($this->status)()['delivered'] ?? 0) < count($tags) && microtime(true) < $until; usleep(50_000));
        expect($tags)->not->toBe([])->and(($this->status)())->toEqual(array_filter(['sent' => 150 - count($unknown), 'delivered' => count($tags), 'failed' => count($unknown) - count($tags)]))
            ->and((array) ($this->owner)()->table('whatsapp_broadcast_stats')->where('broadcast_id', $this->broadcast)->first(['sent', 'delivered', 'failed']))->toBe(['sent' => 150 - count($unknown), 'delivered' => count($tags), 'failed' => count($unknown) - count($tags)]);
    });

    it('and one whose PostgreSQL or Redis is away for two seconds loses no answer', function (string $server, string $variable): void {
        $proxy = function (string $port = '0') use ($server): string {
            $process = proc_open([PHP_BINARY, base_path('tests/Fixtures/db-proxy.php'), config($server.'.host').':'.config($server.'.port'), $port], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            expect($process)->not->toBeFalse();
            $this->workers->push($this->proxy = $process);

            return trim((string) strrchr(trim((string) fgets($pipes[1])), ':'), ':');
        };
        $env = [$variable.'_HOST' => '127.0.0.1', $variable.'_PORT' => $proxy()];
        $worker = csWorker($env);
        inWs($this->ws, function (): void {
            DrainBroadcast::dispatch($this->number, $this->broadcast, new TemplateMessage('summer_sale', 'ar'));
        });
        for ($until = microtime(true) + 20; count($this->graph->asked()) < 60 && microtime(true) < $until; usleep(10_000));
        $sent = count($this->graph->asked());
        proc_terminate($this->proxy, SIGKILL);
        proc_get_status($this->proxy);
        sleep(2);
        $proxy($env[$variable.'_PORT']); // without Redis the worker ends; what it had on its way it has written down before
        for ($until = microtime(true) + 25; proc_get_status($worker)['running'] && count($this->graph->asked()) < 150 && microtime(true) < $until; usleep(20_000));
        usleep(1_500_000);

        $unknown = ($this->owner)()->table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->where('status', 'queued')->where('attempts', '>', 0)->whereNull('error')->pluck('contact_phone')->all();
        expect($sent)->toBeGreaterThanOrEqual(60)->and(max($this->graph->times()))->toBe(1)
            ->and($unknown)->toBe([])->and(($this->status)()['sent'])->toBe(count($this->graph->asked()));
    })->with(['PostgreSQL' => ['database.connections.pgsql', 'DB'], 'Redis' => ['database.redis.default', 'REDIS']]);

    it('and one that is told to stop writes its last answers down first', function (int $ms, bool $waits, int $after): void {
        $this->graph->plan(['ms' => $ms]);
        $worker = csWorker();
        inWs($this->ws, function (): void {
            DrainBroadcast::dispatch($this->number, $this->broadcast, new TemplateMessage('summer_sale', 'ar'));
        });
        for ($until = microtime(true) + 20; count($this->graph->asked()) < $after && microtime(true) < $until; usleep(10_000));
        $waits && CustomersJob::dispatch($this->queue); // it makes way, with its calls open
        proc_terminate($worker, SIGTERM);
        for ($until = microtime(true) + 45; proc_get_status($worker)['running'] && microtime(true) < $until; usleep(50_000));

        expect(proc_get_status($worker)['running'])->toBeFalse()
            ->and(($this->status)()['sent'])->toBe(count($this->graph->asked()))
            ->and(($this->owner)()->table('whatsapp_broadcast_sends')->where('broadcast_id', $this->broadcast)->where('status', 'queued')->where('attempts', '>', 0)->count())->toBe(0);
    })->with(['between two jobs' => [400, true, 40], 'while WhatsApp takes seconds' => [4000, true, 10], 'alone' => [150, false, 3]]);
});
