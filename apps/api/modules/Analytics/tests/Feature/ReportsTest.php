<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Domain\WorkspaceRole;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A COD order placed $minutesAgo minutes ago (500.00 EGP), optionally from a phone. */
function rpOrder(string $ws, int $minutesAgo, OrderSource $source = OrderSource::Shopify, ?string $phone = null): string
{
    return inWs($ws, function () use ($minutesAgo, $source, $phone): string {
        $id = Str::random(8);

        return app(RecordOrder::class)->handle(new OrderInput($source, $id, '#'.$id, $phone ?? '0101'.random_int(1000000, 9999999), 'C',
            new Address(raw: 'x'), [new OrderItemInput('x', 1, 50000)], Carbon::now()->subMinutes($minutesAgo), paymentMethod: 'cod'))->id;
    });
}

function rpStatus(string $ws, string $orderId, string $status): void
{
    inWs($ws, fn () => DB::table('orders_orders')->where('id', $orderId)->update(['status' => $status]));
}

/** Costs as the meter keeps them, for a day. */
function rpCost(string $ws, string $day, string $category, int $billable, int $micros, string $number = '00000000-0000-0000-0000-000000000001'): void
{
    inWs($ws, fn () => DB::table('message_costs_daily')->insert([
        'workspace_id' => $ws, 'day' => $day, 'number_id' => $number, 'category' => $category, 'source' => 'campaign', 'market' => 'egypt',
        'billable' => $billable, 'free' => 0, 'free_tier' => 0, 'cost_micros' => $micros,
    ]));
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    config(['trik.features.orders' => 'all', 'trik.features.reports' => 'all']);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Africa/Cairo'));
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
});

it('shows the owner dashboard for today, 7 and 30 days', function (): void {
    $ws = $this->ws;
    $today = rpOrder($ws, 60);
    $week = rpOrder($ws, 60 * 24 * 3);
    $month = rpOrder($ws, 60 * 24 * 20);
    $old = rpOrder($ws, 60 * 24 * 40);
    inWs($ws, fn () => app(ManageOrder::class)->moveById($today, OrderStatus::Confirmed, $this->owner['user']->id, 'agent'));
    rpStatus($ws, $week, 'delivered');
    rpStatus($ws, $month, 'returned');
    rpStatus($ws, $old, 'delivered');
    rpCost($ws, '2026-12-15', 'utility', 2, 7200);
    rpCost($ws, '2026-12-01', 'marketing', 1, 64400);

    $d = inboxAs($this->owner['headers'])->getJson('/v1/analytics/dashboard')->assertOk()->json('data');
    $p = collect($d['periods'])->keyBy('key');
    expect($d['timezone'])->toBe('Africa/Cairo')
        ->and($p['today']['orders'])->toMatchArray(['placed' => 1, 'confirmed' => 1])
        ->and($p['today']['confirmation_rate'])->toEqual(1)
        ->and($p['today']['revenue'])->toBe(['currency' => 'EGP', 'confirmed_minor' => 50000, 'delivered_minor' => 0])
        ->and($p['today']['message_costs'])->toBe(['messages' => 2, 'billable' => 2, 'free' => 0, 'cost_micros' => 7200])
        ->and($p['7d']['orders'])->toMatchArray(['placed' => 2, 'delivered' => 1])
        ->and($p['7d']['revenue']['delivered_minor'])->toBe(50000)
        ->and($p['30d']['orders'])->toMatchArray(['placed' => 3, 'refused' => 1, 'delivered' => 1])
        ->and($p['30d']['refusal_rate'])->toEqual(0.5)
        ->and($p['30d']['message_costs']['cost_micros'])->toBe(71600)
        ->and($d['now'])->toBe(['open_conversations' => 0, 'unread_conversations' => 0, 'overdue_conversations' => 0]);

    inboxAs($this->owner['headers'])->getJson('/v1/analytics/dashboard?source=easyorders')->assertOk()->assertJsonPath('data.periods.2.orders.placed', 0);
});

it('shows the order funnel, split by source', function (): void {
    $ws = $this->ws;
    $a = rpOrder($ws, 60);
    $b = rpOrder($ws, 60);
    $c = rpOrder($ws, 60, OrderSource::Chat);
    $d = rpOrder($ws, 60);
    rpOrder($ws, 60);
    inWs($ws, fn () => app(ManageOrder::class)->moveById($a, OrderStatus::Confirming, null, 'whatsapp'));
    inWs($ws, fn () => app(ManageOrder::class)->moveById($a, OrderStatus::Cancelled, null, 'whatsapp'));
    rpStatus($ws, $b, 'delivered');
    rpStatus($ws, $c, 'returned');
    inWs($ws, fn () => app(ManageOrder::class)->moveById($d, OrderStatus::Cancelled, null, 'agent')); // never contacted

    $f = inboxAs($this->owner['headers'])->getJson('/v1/analytics/funnel?by=source')->assertOk()->json('data');
    expect($f['stages'])->toBe(['placed' => 5, 'contacted' => 3, 'confirmed' => 2, 'shipped' => 2, 'delivered' => 1, 'refused' => 1, 'cancelled' => 2])
        ->and($f['rates'])->toEqual(['contacted' => 0.6, 'confirmed' => 0.5, 'delivered' => 0.5, 'refused' => 0.5])
        ->and(collect($f['groups'])->pluck('stages.placed', 'key')->all())->toBe(['shopify' => 4, 'chat' => 1]);
    inboxAs($this->owner['headers'])->getJson('/v1/analytics/funnel?by=product')->assertStatus(422);
    inboxAs($this->owner['headers'])->getJson('/v1/analytics/funnel?from=2026-12-20&to=2026-12-01')->assertStatus(422);
    inboxAs($this->owner['headers'])->getJson('/v1/analytics/funnel?from=2024-01-01&to=2026-12-01')->assertStatus(422);
});

it('shows agents everyone\'s performance to supervisors and only their own row to agents', function (): void {
    $ws = $this->ws;
    $agent = teammate($ws, WorkspaceRole::Agent);
    $other = teammate($ws, WorkspaceRole::Agent);
    $supervisor = teammate($ws, WorkspaceRole::Supervisor);
    $marketer = teammate($ws, WorkspaceRole::Marketer);
    $o1 = rpOrder($ws, 60);
    $o2 = rpOrder($ws, 60);
    inWs($ws, fn () => app(ManageOrder::class)->moveById($o1, OrderStatus::Confirmed, $agent['user']->id, 'agent'));
    inWs($ws, fn () => app(ManageOrder::class)->moveById($o2, OrderStatus::Confirmed, $other['user']->id, 'agent'));

    $all = inboxAs($supervisor['headers'])->getJson('/v1/analytics/agents')->assertOk()->json('data');
    expect($all['scope'])->toBe('all')->and(collect($all['agents'])->pluck('confirmations', 'user_id')->all())
        ->toEqual([$agent['user']->id => 1, $other['user']->id => 1]);
    $own = inboxAs($agent['headers'])->getJson('/v1/analytics/agents')->assertOk()->json('data');
    expect($own['scope'])->toBe('own')->and($own['agents'])->toHaveCount(1)
        ->and($own['agents'][0])->toMatchArray(['user_id' => $agent['user']->id, 'confirmations' => 1, 'confirmed_revenue_minor' => 50000, 'satisfaction' => null]);
    inboxAs($marketer['headers'])->getJson('/v1/analytics/agents')->assertForbidden();
    // agents can't export everyone's rows
    inboxAs($agent['headers'])->get('/v1/analytics/exports/agents')->assertForbidden();
    inboxAs($agent['headers'])->getJson('/v1/analytics/dashboard')->assertForbidden();
});

it('hides other agents\' confirmed revenue from roles without team.commission.view_all, in the report and its export', function (): void {
    $ws = $this->ws;
    $agent = teammate($ws, WorkspaceRole::Agent);
    $other = teammate($ws, WorkspaceRole::Agent);
    $supervisor = teammate($ws, WorkspaceRole::Supervisor);
    $readOnly = teammate($ws, WorkspaceRole::ReadOnly);
    $o1 = rpOrder($ws, 60);
    $o2 = rpOrder($ws, 60);
    inWs($ws, fn () => app(ManageOrder::class)->moveById($o1, OrderStatus::Confirmed, $agent['user']->id, 'agent'));
    inWs($ws, fn () => app(ManageOrder::class)->moveById($o2, OrderStatus::Confirmed, $other['user']->id, 'agent'));

    // owners and supervisors (team.commission.view_all): everyone's money
    foreach ([$this->owner, $supervisor] as $member) {
        $rows = collect(inboxAs($member['headers'])->getJson('/v1/analytics/agents')->assertOk()->json('data.agents'));
        expect($rows->pluck('confirmed_revenue_minor', 'user_id')->all())->toEqual([$agent['user']->id => 50000, $other['user']->id => 50000]);
    }
    // read-only sees every agent's counts (analytics.reports.view), never their revenue
    $data = inboxAs($readOnly['headers'])->getJson('/v1/analytics/agents')->assertOk()->json('data');
    expect($data['scope'])->toBe('all')
        ->and(collect($data['agents'])->pluck('confirmations', 'user_id')->all())->toEqual([$agent['user']->id => 1, $other['user']->id => 1])
        ->and(collect($data['agents'])->pluck('confirmed_revenue_minor')->unique()->all())->toBe([null]);
    $csv = inboxAs($readOnly['headers'])->get('/v1/analytics/exports/agents')->assertOk()->getContent();
    expect((string) $csv)->not->toContain('500.00');
    $csv = inboxAs($this->owner['headers'])->get('/v1/analytics/exports/agents')->assertOk()->getContent();
    expect((string) $csv)->toContain('500.00');
    // an agent keeps their own
    inboxAs($agent['headers'])->getJson('/v1/analytics/agents')->assertOk()->assertJsonPath('data.agents.0.confirmed_revenue_minor', 50000);
});

it('exports reports as CSV with a BOM, formula-looking text neutralised', function (): void {
    $ws = $this->ws;
    $agent = teammate($ws, WorkspaceRole::Agent);
    inWs($ws, fn () => DB::connection('pgsql')->table('users')->where('id', $agent['user']->id)->update(['name' => '=HYPERLINK("http://x")']));
    $o = rpOrder($ws, 60);
    inWs($ws, fn () => app(ManageOrder::class)->moveById($o, OrderStatus::Confirmed, $agent['user']->id, 'agent'));
    rpCost($ws, '2026-12-15', 'utility', 1, 3600);

    $csv = inboxAs($this->owner['headers'])->get('/v1/analytics/exports/agents')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8')->getContent();
    expect(str_starts_with((string) $csv, "\xEF\xBB\xBF"))->toBeTrue()
        ->and($csv)->toContain('"\'=HYPERLINK(""http://x"")"')->and($csv)->toContain('confirmed_revenue');
    $costs = (string) inboxAs($this->owner['headers'])->get('/v1/analytics/exports/costs')->assertOk()->getContent();
    expect($costs)->toContain('total,all,1,1,0,0.003600')->and($costs)->toContain('day,2026-12-15');
    foreach (['dashboard', 'funnel', 'campaigns'] as $report) {
        inboxAs($this->owner['headers'])->get("/v1/analytics/exports/{$report}")->assertOk();
    }
    inboxAs($this->owner['headers'])->getJson('/v1/analytics/exports/users')->assertNotFound();
});

it('reports message costs by category, number, source, market and day', function (): void {
    rpCost($this->ws, '2026-12-14', 'marketing', 2, 128800);
    rpCost($this->ws, '2026-12-15', 'utility', 1, 3600);
    $r = inboxAs($this->owner['headers'])->getJson('/v1/analytics/costs?from=2026-12-01&to=2026-12-15')->assertOk()->json('data');
    expect($r['totals'])->toBe(['messages' => 3, 'billable' => 3, 'free' => 0, 'cost_micros' => 132400])
        ->and(array_column($r['by_category'], 'key'))->toBe(['marketing', 'utility'])
        ->and(array_column($r['daily'], 'date'))->toBe(['2026-12-14', '2026-12-15'])
        ->and($r['by_market'][0]['key'])->toBe('egypt')
        ->and($r['local_estimate']['currency'])->toBe('EGP');
});

it('keeps reports to the workspace (IDOR), its permission and its feature', function (): void {
    rpOrder($this->ws, 60);
    rpCost($this->ws, '2026-12-15', 'utility', 1, 3600);
    $other = ownerWithWorkspace('Other');
    $d = inboxAs($other['headers'])->getJson('/v1/analytics/dashboard')->assertOk()->json('data');
    expect($d['periods'][2]['orders']['placed'])->toBe(0)->and($d['periods'][2]['message_costs']['cost_micros'])->toBe(0);
    expect(inboxAs($other['headers'])->getJson('/v1/analytics/costs')->json('data.totals.cost_micros'))->toBe(0);
    inboxAs([...$this->owner['headers'], ResolveWorkspace::HEADER => $other['workspace']])->getJson('/v1/analytics/funnel')->assertForbidden();

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    foreach (['dashboard', 'funnel', 'campaigns', 'costs', 'exports/costs', 'schedules', 'digest'] as $path) {
        inboxAs($agent['headers'])->getJson("/v1/analytics/{$path}")->assertForbidden();
    }
    config(['trik.features.reports' => 'none']);
    inboxAs($this->owner['headers'])->getJson('/v1/analytics/dashboard')->assertNotFound();
});

it('writes a dinar shop\'s revenue with its three decimals in the CSV', function (): void {
    app(WorkspaceLocale::class)->update($this->ws, ['currency' => 'KWD'], null);
    $id = rpOrder($this->ws, 5); // 50,000 fils
    inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $id)->update(['currency' => 'KWD', 'status' => 'confirmed', 'confirmed_at' => now()]));

    expect((string) inboxAs($this->owner['headers'])->get('/v1/analytics/exports/dashboard')->assertOk()->getContent())->toContain('KWD,50.000')->not->toContain('500.00');
});

it('pages the campaigns report, and the CSV has every campaign', function (): void {
    $number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-CP', ['api_key' => 'k']))->id;
    $rows = array_map(fn (int $i): array => ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'name' => "C{$i}", 'number_id' => $number, 'template_name' => 't',
        'template_language' => 'ar', 'template_category' => 'marketing', 'status' => 'completed', 'started_at' => now()->subDays(2)->subMinutes(intdiv($i, 2))], range(1, 130));
    inWs($this->ws, fn () => DB::table('campaigns_campaigns')->insert($rows));
    // numbers on the newest and on the oldest campaign: the first page and the second one
    foreach ([[$rows[0]['id'], 5, 1_000], [$rows[129]['id'], 7, 20_000]] as [$id, $read, $micros]) {
        inWs($this->ws, function () use ($id, $number, $read, $micros): void {
            DB::table('whatsapp_broadcast_stats')->insert(['broadcast_id' => $id, 'workspace_id' => $this->ws, 'number_id' => $number, 'sent' => 1, 'delivered' => 2, 'read' => $read, 'failed' => 1, 'updated_at' => now()]);
            DB::table('message_costs_broadcasts')->insert(['broadcast_id' => $id, 'workspace_id' => $this->ws, 'billable' => 2, 'free' => 1, 'cost_micros' => $micros, 'updated_at' => now()]);
        });
    }
    $h = $this->owner['headers'];

    $first = inboxAs($h)->getJson('/v1/analytics/campaigns')->assertOk()->assertJsonCount(100, 'data')->assertJsonPath('meta.per_page', 100)
        ->assertJsonPath('meta.totals', ['campaigns' => 130, 'sent' => 18, 'delivered' => 16, 'read' => 12, 'failed' => 2, 'cost_micros' => 21_000, 'billable' => 4, 'free' => 2]);
    $next = (string) $first->json('meta.next_cursor');
    $second = inboxAs($h)->getJson('/v1/analytics/campaigns?cursor='.urlencode($next))->assertOk()->assertJsonCount(30, 'data')->assertJsonPath('meta.next_cursor', null)->assertJsonMissingPath('meta.totals');
    expect(collect([...$first->json('data'), ...$second->json('data')])->pluck('name')->unique())->toHaveCount(130);
    inboxAs($h)->getJson('/v1/analytics/campaigns?per_page=10')->assertOk()->assertJsonCount(10, 'data');
    inboxAs($h)->getJson('/v1/analytics/campaigns?cursor=nope')->assertStatus(400)->assertJsonPath('code', 'invalid-cursor');
    $csv = inboxAs($h)->get('/v1/analytics/exports/campaigns')->assertOk();
    expect(substr_count((string) ($csv->baseResponse instanceof StreamedResponse ? $csv->streamedContent() : $csv->getContent()), 'completed'))->toBe(130);
});

it('counts the same day as SQL when the clocks go forward, in Cairo and in Riyadh', function (string $tz, int $expected): void {
    app(WorkspaceLocale::class)->update($this->ws, ['timezone' => $tz], null);
    // Cairo's 24 April 2026 starts at 01:00 (+03); Riyadh is +03 all year
    foreach (['2026-04-23 20:59:59', '2026-04-23 21:59:59', '2026-04-23 22:00:00', '2026-04-24 20:59:59', '2026-04-24 21:00:00', '2026-04-24 21:30:00'] as $at) {
        $id = rpOrder($this->ws, 1);
        inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $id)->update(['placed_at' => $at.'+00']));
    }
    $sql = (int) inWs($this->ws, fn () => DB::table('orders_orders')->whereRaw("(placed_at at time zone ?)::date = '2026-04-24'", [$tz])->count());
    $h = $this->owner['headers'];
    $q = 'from=2026-04-24&to=2026-04-24';
    expect($sql)->toBe($expected)
        ->and(inboxAs($h)->getJson('/v1/analytics/confirmation?'.$q)->assertOk()->json('data.totals.placed'))->toBe($sql)
        ->and(inboxAs($h)->getJson('/v1/analytics/funnel?by=source&'.$q)->assertOk()->json('data.stages.placed'))->toBe($sql)
        ->and(inboxAs($h)->getJson('/v1/orders?placed_from=2026-04-24&placed_to=2026-04-24')->assertOk()->json('data'))->toHaveCount($sql)
        ->and((int) array_sum(inboxAs($h)->getJson('/v1/orders/board?placed_from=2026-04-24&placed_to=2026-04-24')->assertOk()->json('counts')))->toBe($sql);
})->with([['Africa/Cairo', 2], ['Asia/Riyadh', 3]]);
