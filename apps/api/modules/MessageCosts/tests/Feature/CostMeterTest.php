<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use App\Support\Events\EventPublisher;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\MessageCosts\Application\BudgetAlerts;
use Modules\MessageCosts\Application\Jobs\BudgetAlertsJob;
use Modules\MessageCosts\Infrastructure\Notifications\BudgetAlertNotice;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Application\WebhookBatchProcessor;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Domain\WorkspaceRole;

/** A delivered status with Meta's pricing object (null pricing: none, like the Lab). */
function mcStatus(string $wamid, string $status, ?array $pricing, string $pnid = 'PNID-MC', ?int $at = null): array
{
    return CloudApi::wrap($pnid, ['statuses' => [array_filter([
        'id' => $wamid, 'status' => $status, 'timestamp' => (string) ($at ?? now()->getTimestamp()), 'recipient_id' => '201012345678', 'pricing' => $pricing,
    ])]]);
}

/** Sends texts (or templates) to the phones through the Fake provider; returns their provider ids. @return list<string> */
function mcSend(WhatsAppNumber $number, array $phones, bool $template = false): array
{
    $before = count(app(FakeWhatsApp::class)->sent);
    inWs($number->workspace_id, function () use ($number, $phones, $template): void {
        foreach ($phones as $phone) {
            app(SendMessage::class)->handle($number, PhoneNumber::fromString($phone), $template ? new TemplateMessage('order_update', 'ar') : new TextMessage('hi'));
        }
    });

    return array_column(array_slice(app(FakeWhatsApp::class)->sent, $before), 'id');
}

function mcMeter(array $headers): array
{
    return inboxAs($headers)->getJson('/v1/message-costs/meter')->assertOk()->json('data');
}

beforeEach(function (): void {
    config(['trik.features.reports' => 'all', 'message_costs.egp_per_usd' => 50.0]);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Africa/Cairo'));
    $this->owner = ownerWithWorkspace('Costs Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-MC', ['api_key' => 'k']));
});

it('prices each delivered message once from Meta\'s pricing, by market and category', function (): void {
    [$eg, $sa, $free] = mcSend($this->number, ['201011111111', '966501111111', '201022222222'], template: true);
    deliver($this->number, mcStatus($eg, 'delivered', ['billable' => true, 'category' => 'utility', 'type' => 'regular']));
    deliver($this->number, mcStatus($sa, 'delivered', ['billable' => true, 'category' => 'marketing', 'type' => 'regular']));
    deliver($this->number, mcStatus($free, 'delivered', ['billable' => false, 'category' => 'utility', 'type' => 'free_entry_point']));
    // read after delivered, a redelivery, and a sent after delivered: never priced again
    deliver($this->number, mcStatus($eg, 'read', ['billable' => true, 'category' => 'utility']));
    deliver($this->number, mcStatus($sa, 'delivered', ['billable' => true, 'category' => 'marketing']));

    $m = mcMeter($this->owner['headers']);
    expect($m['currency'])->toBe('USD')
        ->and($m['month'])->toMatchArray(['month' => '2026-12', 'messages' => 3, 'billable' => 2, 'free' => 1, 'cost_micros' => 3600 + 57600])
        ->and($m['today'])->toMatchArray(['date' => '2026-12-15', 'cost_micros' => 61200])
        ->and($m['local_estimate']['month'])->toEqual(['currency' => 'EGP', 'amount_minor' => 306, 'rate_per_usd' => 50, 'estimate' => true])
        ->and(collect($m['by_category'])->keyBy('key')->map(fn ($r) => $r['month']['cost_micros'])->all())->toBe(['marketing' => 57600, 'utility' => 3600])
        ->and($m['by_number'][0]['key'])->toBe($this->number->id)
        ->and($m['by_source'][0])->toMatchArray(['key' => 'api'])
        ->and($m['budget'])->toBeNull();

    $daily = inWs($this->ws, fn () => DB::table('message_costs_daily')->orderBy('market')->get(['market', 'category', 'billable', 'free', 'cost_micros'])->map(fn ($r) => (array) $r)->all());
    expect($daily)->toBe([
        ['market' => 'egypt', 'category' => 'utility', 'billable' => 1, 'free' => 1, 'cost_micros' => 3600],
        ['market' => 'saudi_arabia', 'category' => 'marketing', 'billable' => 1, 'free' => 0, 'cost_micros' => 57600],
    ]);
});

it('counts service messages without pricing in the free tier, and shows the tier per number', function (): void {
    config(['message_costs.free_service_per_number' => 2]);
    $ids = mcSend($this->number, ['201011111111', '201011111112', '201011111113']);
    foreach ($ids as $id) {
        deliver($this->number, mcStatus($id, 'delivered', null));
    }

    $m = mcMeter($this->owner['headers']);
    expect($m['month'])->toMatchArray(['messages' => 3, 'billable' => 0, 'free' => 3, 'cost_micros' => 0])
        ->and($m['free_tier'])->toBe([['number_id' => $this->number->id, 'allowance' => 2, 'service_messages' => 3, 'used' => 2, 'remaining' => 0]]);
});

it('keeps each campaign\'s cost, and a batch of statuses costs one more statement', function (): void {
    $broadcast = (string) Str::uuid();
    $phones = array_map(fn (int $i): string => (string) (201100000000 + $i), range(1, 50));
    inWs($this->ws, function () use ($broadcast, $phones): void {
        app(SendBroadcast::class)->handle($this->number, $broadcast, new TemplateMessage('summer_sale', 'ar'), array_map(PhoneNumber::fromString(...), $phones));
        DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $broadcast)->update(['status' => 'sent', 'provider_message_id' => DB::raw("'wamid.B' || contact_phone"), 'sent_at' => now()]);
    });
    app(TenantContext::class)->run($this->ws, function () use ($phones): void {
        foreach ($phones as $p) {
            WebhookEvent::query()->create(['number_id' => $this->number->id, 'provider' => Provider::Fake,
                'payload' => mcStatus('wamid.B'.$p, 'delivered', ['billable' => true, 'category' => 'marketing', 'type' => 'regular'])]);
        }
    });

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    (new ProcessWebhookEvents($this->ws))->handle(app(WebhookBatchProcessor::class), app(EventPublisher::class), app(TenantContext::class));
    // statuses: the two status updates, the broadcast counters, the cost counters (one statement) and the batch's own
    // claim and mark-processed statements, the question what still waits, and the number's lock and unlock (message
    // order): a fixed number whatever the batch size
    expect($queries)->toBeLessThan(17);

    $cost = inWs($this->ws, fn () => DB::table('message_costs_broadcasts')->where('broadcast_id', $broadcast)->first());
    expect((int) $cost->billable)->toBe(50)->and((int) $cost->cost_micros)->toBe(50 * 64400);
    expect(mcMeter($this->owner['headers'])['by_source'][0])->toMatchArray(['key' => 'campaign']);
});

it('never costs the webhook batch its messages when the cost statement fails', function (): void {
    [$id] = mcSend($this->number, ['201011111111'], template: true);
    app(TenantContext::class)->run($this->ws, fn () => WebhookEvent::query()->create(['number_id' => $this->number->id, 'provider' => Provider::Fake,
        'payload' => mcStatus($id, 'delivered', ['billable' => true, 'category' => 'utility', 'type' => 'regular'])]));
    // a counters row at the integer limit: adding this delivery overflows, so the cost statement errors inside the
    // batch's transaction
    inWs($this->ws, fn () => DB::table('message_costs_daily')->insert(['workspace_id' => $this->ws, 'day' => '2026-12-15', 'number_id' => $this->number->id,
        'category' => 'utility', 'source' => 'api', 'market' => 'egypt', 'billable' => 2_147_483_647, 'cost_micros' => 0]));
    Exceptions::fake();

    (new ProcessWebhookEvents($this->ws))->handle(app(WebhookBatchProcessor::class), app(EventPublisher::class), app(TenantContext::class));

    Exceptions::assertReported(QueryException::class);
    expect(inWs($this->ws, fn () => DB::table('whatsapp_messages')->where('provider_message_id', $id)->value('status')))->toBe('delivered')
        ->and(inWs($this->ws, fn () => WebhookEvent::query()->whereNull('processed_at')->count()))->toBe(0)
        ->and(inWs($this->ws, fn () => (int) DB::table('message_costs_daily')->value('billable')))->toBe(2_147_483_647);
});

it('pushes a change ping without amounts after a delivery', function (): void {
    $published = [];
    app()->instance(Realtime::class, new class($published) implements Realtime
    {
        public function __construct(private array &$sink) {}

        public function publish(array $messages): void
        {
            array_push($this->sink, ...$messages);
        }
    });
    [$id] = mcSend($this->number, ['201011111111'], template: true);
    deliver($this->number, mcStatus($id, 'delivered', ['billable' => true, 'category' => 'utility']));

    expect(collect($published)->where('data.type', 'message_costs.changed')->values()->all())
        ->toBe([['channel' => 'inbox:'.$this->ws, 'data' => ['type' => 'message_costs.changed']]]);
});

describe('budget', function (): void {
    it('is set by owners and admins, audited, and read by report viewers', function (): void {
        inboxAs($this->owner['headers'])->putJson('/v1/message-costs/budget', ['monthly_micros' => 10_000_000, 'categories' => ['marketing' => 5_000_000], 'hard_stop_marketing' => true])
            ->assertOk()->assertJsonPath('data.monthly_micros', 10_000_000)->assertJsonPath('data.categories.marketing', 5_000_000)
            ->assertJsonPath('data.categories.utility', null)->assertJsonPath('data.hard_stop_marketing', true)->assertJsonPath('data.percent', 0);
        inboxAs($this->owner['headers'])->putJson('/v1/message-costs/budget', ['categories' => ['marketing' => null]])->assertOk()->assertJsonPath('data.categories.marketing', null)
            ->assertJsonPath('data.monthly_micros', 10_000_000);

        $admin = teammate($this->ws, WorkspaceRole::Admin);
        $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
        $agent = teammate($this->ws, WorkspaceRole::Agent);
        inboxAs($admin['headers'])->putJson('/v1/message-costs/budget', ['monthly_micros' => 20_000_000])->assertOk();
        inboxAs($supervisor['headers'])->getJson('/v1/message-costs/budget')->assertOk()->assertJsonPath('data.monthly_micros', 20_000_000);
        inboxAs($supervisor['headers'])->putJson('/v1/message-costs/budget', ['monthly_micros' => 1])->assertForbidden();
        inboxAs($agent['headers'])->getJson('/v1/message-costs/meter')->assertForbidden();
        inboxAs($agent['headers'])->getJson('/v1/message-costs/budget')->assertForbidden();

        // forged fields: unknown categories, negatives, strings
        inboxAs($this->owner['headers'])->putJson('/v1/message-costs/budget', ['categories' => ['sms' => 1]])->assertStatus(422);
        inboxAs($this->owner['headers'])->putJson('/v1/message-costs/budget', ['monthly_micros' => -1])->assertStatus(422);
        inboxAs($this->owner['headers'])->putJson('/v1/message-costs/budget', ['monthly_micros' => 'lots'])->assertStatus(422);
        inboxAs($this->owner['headers'])->putJson('/v1/message-costs/budget', ['workspace_id' => (string) Str::uuid(), 'alerted' => ['x' => 1]])->assertOk();

        $actions = inWs($this->ws, fn () => DB::connection('pgsql')->table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'message_costs.budget_updated')->count());
        expect($actions)->toBe(3);
    });

    it('alerts at 50, 80 and 100% once each, in the app and by email to owners and admins', function (): void {
        Notification::fake();
        teammate($this->ws, WorkspaceRole::Admin);
        inboxAs($this->owner['headers'])->putJson('/v1/message-costs/budget', ['monthly_micros' => 100_000])->assertOk(); // $0.10

        $ids = mcSend($this->number, ['966501111111', '966501111112', '966501111113'], template: true);
        deliver($this->number, mcStatus($ids[0], 'delivered', ['billable' => true, 'category' => 'marketing'])); // 57.6%
        deliver($this->number, mcStatus($ids[1], 'delivered', ['billable' => true, 'category' => 'marketing'])); // 115%
        deliver($this->number, mcStatus($ids[2], 'delivered', ['billable' => true, 'category' => 'marketing']));
        inWs($this->ws, fn () => app(BudgetAlerts::class)->check($this->ws)); // a retry sends nothing new

        $b = inboxAs($this->owner['headers'])->getJson('/v1/message-costs/budget')->assertOk()->json('data');
        expect(array_column($b['alerts'], 'level'))->toBe([50, 100])->and($b['percent'])->toBe(172);
        Notification::assertSentOnDemandTimes(BudgetAlertNotice::class, 4); // two levels × owner and admin
    });

    it('queues the alert job only when a level is crossed', function (): void {
        Queue::fake([BudgetAlertsJob::class]);
        [$a, $b] = mcSend($this->number, ['201011111111', '201011111112'], template: true);
        deliver($this->number, mcStatus($a, 'delivered', ['billable' => true, 'category' => 'utility']));
        Queue::assertNothingPushed(); // no budget

        inboxAs($this->owner['headers'])->putJson('/v1/message-costs/budget', ['monthly_micros' => 5000])->assertOk();
        deliver($this->number, mcStatus($b, 'delivered', ['billable' => true, 'category' => 'utility']));
        Queue::assertPushed(BudgetAlertsJob::class, fn (BudgetAlertsJob $j): bool => $j->workspaceId === $this->ws);
    });
});

it('keeps every workspace\'s costs to itself (IDOR) and is off with the feature', function (): void {
    [$id] = mcSend($this->number, ['201011111111'], template: true);
    deliver($this->number, mcStatus($id, 'delivered', ['billable' => true, 'category' => 'utility']));
    $other = ownerWithWorkspace('Other');

    expect(mcMeter($other['headers'])['month']['cost_micros'])->toBe(0);
    inboxAs($other['headers'])->putJson('/v1/message-costs/budget', ['monthly_micros' => 1])->assertOk();
    expect(inboxAs($this->owner['headers'])->getJson('/v1/message-costs/budget')->json('data.monthly_micros'))->toBeNull();
    // the owner's token with another workspace's header: not a member
    inboxAs([...$this->owner['headers'], ResolveWorkspace::HEADER => $other['workspace']])->getJson('/v1/message-costs/meter')->assertForbidden();

    config(['trik.features.reports' => 'none']);
    inboxAs($this->owner['headers'])->getJson('/v1/message-costs/meter')->assertNotFound();
});

it('lists the rates in effect and takes new ones on every database', function (): void {
    $rates = inboxAs($this->owner['headers'])->getJson('/v1/message-costs/rates')->assertOk()->json('data');
    expect(collect($rates)->firstWhere(fn ($r) => $r['market'] === 'egypt' && $r['category'] === 'marketing'))
        ->toMatchArray(['rate_micros' => 64400, 'currency' => 'USD', 'effective_from' => '2026-10-01']);
    inboxAs($this->owner['headers'])->getJson('/v1/message-costs/rates?as_of=2026-01-01')->assertOk()->assertJsonCount(0, 'data');
    inboxAs($this->owner['headers'])->getJson('/v1/message-costs/rates?as_of=nope')->assertStatus(422);

    // the command writes on every database's owner connection (outside the test's transaction): only its refusals here
    $this->artisan('message-costs:rate', ['market' => 'mars', 'category' => 'marketing', 'micros' => 1])->assertExitCode(2);
    $this->artisan('message-costs:rate', ['market' => 'egypt', 'category' => 'sms', 'micros' => 1])->assertExitCode(2);
    $this->artisan('message-costs:rate', ['market' => 'egypt', 'category' => 'marketing', 'micros' => -5])->assertExitCode(2);
});

it('audits each rate it sets, with the rate it replaced', function (): void {
    $where = ['market' => 'uae', 'category' => 'utility', 'effective_from' => '2099-01-01'];
    try {
        $this->artisan('message-costs:rate', ['market' => 'uae', 'category' => 'utility', 'micros' => 1234, '--from' => '2099-01-01', '--source' => 'test card'])->assertExitCode(0);
        $this->artisan('message-costs:rate', ['market' => 'uae', 'category' => 'utility', 'micros' => 2345, '--from' => '2099-01-01', '--source' => 'test card'])->assertExitCode(0);

        $events = DB::table('platform_audit_events')->where('action', 'message_costs.rate_set')->where('target_id', 'uae/utility/2099-01-01')
            ->pluck('data')->map(fn ($d) => json_decode((string) $d, true))->sortBy('to')->values()->all(); // the clock is frozen: same `at`
        expect($events)->toHaveCount(2)
            ->and($events[0])->toMatchArray(['from' => null, 'to' => '1234', 'source' => 'test card'])
            ->and($events[1])->toMatchArray(['from' => '1234', 'to' => '2345']);
    } finally {
        // the command wrote on the owner connections, outside the test's transaction
        foreach (app(Shards::class)->ownerConnections() as $connection) {
            DB::connection($connection)->table('message_costs_rates')->where($where)->delete();
        }
    }
});
