<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Privacy\DataSubject;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Orders\Application\Jobs\BuildOrderExport;
use Modules\Orders\Application\OrderExports;
use Modules\Orders\Application\OrdersPersonalData;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderExport;
use Modules\Orders\Infrastructure\Notifications\OrderExportReady;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/*
 * The orders list (W5): its filters, search, counts and net profit; and the CSV exports of the list and the board.
 */
beforeEach(function (): void {
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('List Store');
    $this->ws = $this->owner['workspace'];
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
    $make = fn (string $number, array $state): Order => inWs($this->ws, fn (): Order => Order::factory()->create(['number' => $number, 'placed_at' => now()->subDay(), ...$state]));
    $this->cod = $make('#1', ['status' => OrderStatus::Shipped, 'courier' => 'bosta', 'tracking_number' => 'TRK-1', 'delivery_status' => DeliveryStatus::InTransit, 'customer_name' => 'منى عادل', 'customer_phone' => '201011110001', 'total' => 100000, 'cod_amount' => 100000]);
    $this->prepaid = $make('#2', ['status' => OrderStatus::Delivered, 'courier' => 'jt', 'payment_method' => 'prepaid', 'cod_amount' => 0, 'customer_name' => 'Omar Khaled', 'customer_phone' => '201011110002', 'source' => OrderSource::Chat]);
    $this->deposit = $make('#3', ['status' => OrderStatus::AwaitingDeposit, 'deposit_status' => 'requested', 'deposit_due' => 20000, 'customer_name' => 'Hana', 'customer_phone' => '201011110003']);
    $this->waived = $make('#4', ['status' => OrderStatus::Confirmed, 'deposit_status' => 'waived', 'customer_name' => 'Ziad', 'customer_phone' => '201011110004']);
});

function listedOrders(array $headers, string $query): array
{
    app(PermissionGate::class)->forget();

    return collect(inboxAs($headers)->getJson('/v1/orders?'.$query)->assertOk()->json('data'))->pluck('number')->sort()->values()->all();
}

function listProfit(string $ws, Order $order, int $profit, string $outcome = 'delivered', array $missing = [], int $productCost = 0): void
{
    inWs($ws, fn () => DB::table('profit_orders')->insert(['order_id' => $order->id, 'workspace_id' => $ws, 'day' => now()->toDateString(), 'status' => 'x',
        'outcome' => $outcome, 'currency' => 'EGP', 'profit' => $profit, 'missing' => json_encode($missing), 'product_cost' => $productCost, 'computed_at' => now()]));
}

function requestOrderExport(array $headers, array $body): TestResponse
{
    app(PermissionGate::class)->forget();

    return inboxAs([...$headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/orders/exports', $body);
}

it('filters by payment, courier, store and day', function (): void {
    $h = $this->owner['headers'];
    expect(listedOrders($h, 'payment=cod'))->toBe(['#1', '#4']) // a waived deposit is plain cash on delivery again
        ->and(listedOrders($h, 'payment=deposit'))->toBe(['#3'])
        ->and(listedOrders($h, 'payment=prepaid,deposit'))->toBe(['#2', '#3'])
        ->and(listedOrders($h, 'courier=bosta'))->toBe(['#1'])
        ->and(listedOrders($h, 'courier=bosta,jt'))->toBe(['#1', '#2'])
        ->and(listedOrders($h, 'source=chat'))->toBe(['#2'])
        ->and(listedOrders($h, 'payment=cod&courier=jt'))->toBe([]);

    foreach (['q=%FF%FE', 'placed_from=0001-01-01', 'payment=card', 'source=amazon', 'placed_from=yesterday', 'q=x', 'profit=maybe', 'courier='.str_repeat('x', 61)] as $bad) {
        inboxAs($h)->getJson('/v1/orders?'.$bad)->assertUnprocessable();
    }
});

it('filters by governorate, several and none, in the list, its counts and its export alike', function (): void {
    foreach (['#1' => 'C', '#2' => 'GZ', '#3' => null, '#4' => 'C'] as $number => $code) {
        inWs($this->ws, fn () => Order::query()->where('number', $number)->toBase()->update(['address' => json_encode(['raw' => 'x', 'governorate' => $code])]));
    }
    $h = $this->owner['headers'];
    Storage::fake('local');
    Notification::fake();
    config(['orders.exports.per_day' => 50]);
    foreach (['C' => ['#1', '#4'], 'C,GZ' => ['#1', '#2', '#4'], 'none' => ['#3'], 'GZ,none' => ['#2', '#3'], 'ALX' => []] as $codes => $expected) {
        expect(listedOrders($h, 'governorate='.$codes))->toBe($expected);
        $counts = inboxAs($h)->getJson('/v1/orders/counts?governorate='.$codes)->assertOk()->json('data');
        expect($counts['total'])->toBe(count($expected))->and(array_sum($counts['status']))->toBe(count($expected))
            // its own numbers don't follow it: every region stays there to tick
            ->and($counts['governorate'][0])->toBe(['code' => 'C', 'count' => 2])
            ->and($counts['governorate'])->toHaveCount(3)->toContain(['code' => 'GZ', 'count' => 1])->toContain(['code' => 'none', 'count' => 1]);
        $id = requestOrderExport($h, ['kind' => 'orders', 'governorate' => $codes])->assertStatus(202)->json('data.id');
        $csv = inboxAs($h)->get("/v1/orders/exports/{$id}/download")->assertOk()->streamedContent();
        expect(array_values(array_filter(['#1', '#2', '#3', '#4'], fn (string $n): bool => str_contains($csv, "\n{$n},"))))->toBe($expected);
    }
    // the others follow it, and it follows them
    expect(listedOrders($h, 'governorate=C,none&payment=cod,deposit&status=awaiting_deposit'))->toBe(['#3'])
        ->and(inboxAs($h)->getJson('/v1/orders/counts?courier=jt')->json('data.governorate'))->toBe([['code' => 'GZ', 'count' => 1]]);

    config(['trik.features.gulf' => 'none']);
    foreach (['XX', 'C,XX', 'C,', 'none,none,', 'SA-01', implode(',', array_fill(0, 31, 'C'))] as $bad) {
        inboxAs($h)->getJson('/v1/orders?governorate='.$bad)->assertUnprocessable();
        inboxAs($h)->getJson('/v1/orders/counts?governorate='.$bad)->assertUnprocessable();
        requestOrderExport($h, ['kind' => 'orders', 'governorate' => $bad])->assertUnprocessable();
    }
    config(['trik.features.gulf' => 'all']);
    inboxAs($h)->getJson('/v1/orders?governorate=SA-01,C')->assertOk()->assertJsonCount(2, 'data');
    expect(listedOrders(ownerWithWorkspace('Elsewhere')['headers'], 'governorate=C,GZ,none'))->toBe([]);
});

it('filters by a courier\'s name as the store wrote it, Arabic too', function (): void {
    inWs($this->ws, fn () => Order::query()->whereKey($this->cod->id)->update(['courier' => 'بوسطة (القاهرة)']));
    $h = $this->owner['headers'];
    $name = collect(inboxAs($h)->getJson('/v1/orders/counts')->assertOk()->json('data.courier'))->pluck('courier')->first(fn (string $c): bool => $c !== 'jt');
    expect($name)->toBe('بوسطة (القاهرة)')
        ->and(listedOrders($h, 'courier='.urlencode($name)))->toBe(['#1'])
        ->and(listedOrders($h, 'courier='.urlencode($name).',jt'))->toBe(['#1', '#2'])
        ->and(listedOrders($h, 'courier='.urlencode("a';drop")))->toBe([]); // text, never SQL
    inboxAs($h)->getJson('/v1/orders?courier='.urlencode("a\0b"))->assertUnprocessable();
});

it('reads days in the workspace\'s own time zone, the last one included', function (): void {
    // 23:30 UTC on the 1st is 01:30 on the 2nd in Cairo (winter)
    inWs($this->ws, fn () => Order::query()->whereKey($this->cod->id)->update(['placed_at' => '2026-12-01 23:30:00']));
    $h = $this->owner['headers'];
    expect(listedOrders($h, 'placed_from=2026-12-02&placed_to=2026-12-02'))->toBe(['#1'])
        ->and(listedOrders($h, 'placed_from=2026-12-01&placed_to=2026-12-01'))->toBe([]);
});

it('knows today, yesterday and the last 7 days, in the workspace\'s own time zone, on the list, the board and in exports', function (): void {
    $this->travelTo('2026-12-10 23:30:00'); // 01:30 on the 11th in Cairo
    foreach (['#1' => '2026-12-10 22:30:00', '#2' => '2026-12-10 12:00:00', '#3' => '2026-12-04 22:00:00', '#4' => '2026-12-04 21:59:59'] as $number => $at) {
        inWs($this->ws, fn () => Order::query()->where('number', $number)->update(['placed_at' => $at, 'status' => 'new']));
    }
    $h = $this->owner['headers'];
    Storage::fake('local');
    Notification::fake();
    foreach (['today' => ['#1'], 'yesterday' => ['#2'], 'last_7_days' => ['#1', '#2', '#3']] as $placed => $expected) {
        expect(listedOrders($h, 'placed='.$placed))->toBe($expected)
            ->and(inboxAs($h)->getJson('/v1/orders/counts?placed='.$placed)->json('data.total'))->toBe(count($expected))
            ->and(collect(inboxAs($h)->getJson('/v1/orders/board?placed='.$placed)->assertOk()->json('data'))->pluck('number')->sort()->values()->all())->toBe($expected);
        $id = requestOrderExport($h, ['kind' => 'orders', 'placed' => $placed])->assertStatus(202)->json('data.id');
        expect(inWs($this->ws, fn () => OrderExport::query()->find($id)?->rows))->toBe(count($expected));
    }
    foreach (['placed=tomorrow', 'placed=today&placed_from=2026-12-01', 'placed=today&placed_to=2026-12-01'] as $bad) {
        inboxAs($h)->getJson('/v1/orders?'.$bad)->assertUnprocessable();
        inboxAs($h)->getJson('/v1/orders/board?'.$bad)->assertUnprocessable();
    }
});

it('finds an order by its number, tracking number, name or phone, never by phone for people who see it masked', function (): void {
    $h = $this->owner['headers'];
    expect(listedOrders($h, 'q='.urlencode('#3')))->toBe(['#3'])
        ->and(listedOrders($h, 'q=TRK-1'))->toBe(['#1'])
        ->and(listedOrders($h, 'q='.urlencode('مني')))->toBe(['#1']) // another way to write the same letter
        ->and(listedOrders($h, 'q=01011110002'))->toBe(['#2'])
        ->and(listedOrders($h, 'q=nothing-like-it'))->toBe([]);

    $readOnly = teammate($this->ws, WorkspaceRole::ReadOnly);
    $masked = inboxAs($readOnly['headers'])->getJson('/v1/orders?q=TRK-1')->assertOk()->json('data.0.customer.phone');
    if (str_contains((string) $masked, '•')) {
        expect(listedOrders($readOnly['headers'], 'q=01011110002'))->toBe([]);
    }
});

it('pages through a filtered list without losing or repeating an order placed at the same moment', function (): void {
    $at = now()->subHour();
    inWs($this->ws, fn () => Order::factory()->count(5)->create(['courier' => 'aramex', 'placed_at' => $at]));
    $seen = [];
    $cursor = null;
    do {
        $page = inboxAs($this->owner['headers'])->getJson('/v1/orders?courier=aramex&per_page=2'.($cursor === null ? '' : '&cursor='.$cursor))->assertOk()->json();
        array_push($seen, ...array_column($page['data'], 'id'));
        $cursor = $page['meta']['next_cursor'];
    } while ($cursor !== null);
    expect($seen)->toHaveCount(5)->and(array_unique($seen))->toHaveCount(5);
});

it('counts every filter value under the other filters, in one cached query', function (): void {
    $h = $this->owner['headers'];
    $all = inboxAs($h)->getJson('/v1/orders/counts')->assertOk()->json('data');
    expect($all['total'])->toBe(4)
        ->and($all['status']['awaiting_deposit'])->toBe(1)->and($all['status']['new'])->toBe(0)
        ->and($all['payment'])->toBe(['cod' => 2, 'prepaid' => 1, 'deposit' => 1])
        ->and($all['courier'])->toEqualCanonicalizing([['courier' => 'bosta', 'count' => 1], ['courier' => 'jt', 'count' => 1]])
        ->and($all['source']['chat'])->toBe(1)->and($all['source']['shopify'])->toBe(3)
        ->and($all['profit'])->toBe(['profitable' => 0, 'loss' => 0]);

    // a facet keeps its other values while it is chosen; the rest follow it
    $cod = inboxAs($h)->getJson('/v1/orders/counts?payment=cod')->assertOk()->json('data');
    expect($cod['total'])->toBe(2)->and($cod['payment'])->toBe(['cod' => 2, 'prepaid' => 1, 'deposit' => 1])
        ->and($cod['status']['delivered'])->toBe(0)->and($cod['status']['shipped'])->toBe(1)->and($cod['source']['chat'])->toBe(0);
    $two = inboxAs($h)->getJson('/v1/orders/counts?payment=cod&status=shipped')->assertOk()->json('data');
    expect($two['total'])->toBe(1)->and($two['payment'])->toBe(['cod' => 1, 'prepaid' => 0, 'deposit' => 0])
        ->and($two['status']['confirmed'])->toBe(1);

    $other = ownerWithWorkspace('Other');
    expect(inboxAs($other['headers'])->getJson('/v1/orders/counts')->assertOk()->json('data.total'))->toBe(0);
});

it('never counts an order without any product cost as profitable, and keeps its amount out of the export', function (): void {
    listProfit($this->ws, $this->cod, 90000, 'open', ['product_cost', 'cod_fee']); // nothing known: the whole order amount
    listProfit($this->ws, $this->prepaid, 40000, 'open', ['product_cost'], 5000);  // one of its products has a cost
    $h = $this->owner['headers'];

    $rows = collect(inboxAs($h)->getJson('/v1/orders')->assertOk()->json('data'))->keyBy('number');
    expect($rows['#1']['net_profit'])->toMatchArray(['estimated' => true, 'costed' => false])
        ->and($rows['#2']['net_profit'])->toMatchArray(['amount' => 40000, 'estimated' => true, 'costed' => true]);
    expect(listedOrders($h, 'profit=profitable'))->toBe(['#2'])
        ->and(inboxAs($h)->getJson('/v1/orders/counts')->json('data.profit'))->toBe(['profitable' => 1, 'loss' => 0]);

    Storage::fake('local');
    $export = requestOrderExport($h, ['kind' => 'orders'])->assertStatus(202)->json('data');
    $csv = inboxAs($h)->get("/v1/orders/exports/{$export['id']}/download")->assertOk()->streamedContent();
    expect($csv)->toContain(',400,EGP,true')->toContain(',,,true')->not->toContain(',900,EGP');
});

it('shows and filters by net profit only for people who may see it', function (): void {
    listProfit($this->ws, $this->cod, 31800);
    listProfit($this->ws, $this->prepaid, -9500, 'open');
    $h = $this->owner['headers'];

    $rows = collect(inboxAs($h)->getJson('/v1/orders')->assertOk()->json('data'))->keyBy('number');
    expect($rows['#1']['net_profit'])->toBe(['amount' => 31800, 'currency' => 'EGP', 'estimated' => false, 'costed' => true])
        ->and($rows['#2']['net_profit'])->toBe(['amount' => -9500, 'currency' => 'EGP', 'estimated' => true, 'costed' => true])
        ->and($rows['#3']['net_profit'])->toBeNull(); // not computed yet
    expect(listedOrders($h, 'profit=loss'))->toBe(['#2'])->and(listedOrders($h, 'profit=profitable'))->toBe(['#1']);
    expect(inboxAs($h)->getJson('/v1/orders/counts')->json('data.profit'))->toBe(['profitable' => 1, 'loss' => 1])
        ->and(inboxAs($h)->getJson('/v1/orders/counts?profit=loss')->json('data.total'))->toBe(1);

    app(PermissionGate::class)->forget();
    $agent = inboxAs($this->agent['headers'])->getJson('/v1/orders')->assertOk();
    expect($agent->json('data.0'))->not->toHaveKey('net_profit');
    inboxAs($this->agent['headers'])->getJson('/v1/orders?profit=loss')->assertForbidden()->assertJsonPath('code', 'profit-not-visible');
    expect(inboxAs($this->agent['headers'])->getJson('/v1/orders/counts')->assertOk()->json('data.profit'))->toBeNull();

    config(['trik.features.profit' => 'none']);
    app(PermissionGate::class)->forget();
    expect(inboxAs($h)->getJson('/v1/orders')->json('data.0'))->not->toHaveKey('net_profit');
    inboxAs($h)->getJson('/v1/orders?profit=loss')->assertForbidden();
});

it('reads up to 100 orders by id in one request, in the order asked for', function (): void {
    $h = $this->owner['headers'];
    $ids = inWs($this->ws, fn () => Order::query()->orderBy('number')->pluck('id')->all());
    $other = ownerWithWorkspace('Other Store');
    $theirs = inWs($other['workspace'], fn () => app(RecordOrder::class)->handle(powerupOrder('OT-1'))->id);
    $res = inboxAs($h)->getJson("/v1/orders/by-ids?ids={$ids[2]},{$ids[0]},{$theirs},{$ids[2]}")->assertOk()->assertJsonPath('meta.missing', [$theirs]);
    expect(array_column($res->json('data'), 'id'))->toBe([$ids[2], $ids[0]])->and($res->json('data.0'))->toHaveKeys(['items', 'address', 'delivery', 'cod_amount']);

    $agent = teammate($this->ws, WorkspaceRole::Agent); // phones as in the list: masked without contacts.pii.view
    expect(inboxAs($agent['headers'])->getJson("/v1/orders/by-ids?ids={$ids[0]}")->assertOk()->json('data.0.customer.phone'))
        ->toBe(inboxAs($agent['headers'])->getJson("/v1/orders/{$ids[0]}")->json('data.customer.phone'));

    $many = implode(',', array_map(fn (): string => (string) Str::uuid(), range(1, 101)));
    foreach (['', '?ids=', '?ids=,', '?ids=nope', '?ids[]='.$ids[0], "?ids={$many}"] as $bad) {
        inboxAs($h)->getJson('/v1/orders/by-ids'.$bad)->assertUnprocessable();
    }
    $none = teammate($this->ws, WorkspaceRole::Custom);
    inboxAs($none['headers'])->getJson("/v1/orders/by-ids?ids={$ids[0]}")->assertForbidden();
});

describe('exports', function (): void {
    beforeEach(function (): void {
        Storage::fake('local');
        Notification::fake();
    });

    it('exports the filtered list as CSV, quoted against formulas, and emails a sign-in link', function (): void {
        inWs($this->ws, fn () => Order::query()->whereKey($this->cod->id)->update(['customer_name' => '=HYPERLINK("https://evil.example")']));
        listProfit($this->ws, $this->cod, -9500);

        $export = requestOrderExport($this->owner['headers'], ['kind' => 'orders', 'courier' => 'bosta'])->assertStatus(202)->json('data');
        $ready = inboxAs($this->owner['headers'])->getJson('/v1/orders/exports')->assertOk()->json('data.0');
        expect($ready['id'])->toBe($export['id'])->and($ready['status'])->toBe('ready')->and($ready['rows'])->toBe(1);

        $csv = inboxAs($this->owner['headers'])->get("/v1/orders/exports/{$export['id']}/download")->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8')->streamedContent();
        expect($csv)->toStartWith("\xEF\xBB\xBF")->toContain('#1')->toContain("'=HYPERLINK")->toContain('201011110001')->toContain('net_profit')->toContain(',-95,EGP,')
            ->not->toContain('#2');
        Notification::assertSentOnDemand(OrderExportReady::class, fn (OrderExportReady $n): bool => str_ends_with($n->url, '/orders?export='.$export['id']));
        $audit = inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'like', 'orders.export_%')->orderBy('id')->pluck('action')->all());
        expect($audit)->toBe(['orders.export_requested', 'orders.export_downloaded']);
    });

    it('exports the board\'s open columns, or one of them', function (): void {
        requestOrderExport($this->owner['headers'], ['kind' => 'board'])->assertStatus(202);
        expect(inWs($this->ws, fn () => OrderExport::query()->latest('created_at')->first()?->rows))->toBe(1); // only #3 still waits
        requestOrderExport($this->owner['headers'], ['kind' => 'board', 'stage' => 'confirmed', 'min_total' => 0])->assertStatus(202);
        expect(inWs($this->ws, fn () => OrderExport::query()->orderByDesc('id')->first()?->rows))->toBe(3);
        requestOrderExport($this->owner['headers'], ['kind' => 'everything'])->assertUnprocessable();
        requestOrderExport($this->owner['headers'], ['kind' => 'board', 'stage' => 'nope'])->assertUnprocessable();
    });

    it('is for owners and admins, inside their workspace, behind its flag, a few times a day', function (): void {
        foreach ([WorkspaceRole::Agent, WorkspaceRole::Supervisor, WorkspaceRole::ReadOnly] as $role) {
            $who = teammate($this->ws, $role);
            requestOrderExport($who['headers'], ['kind' => 'orders'])->assertForbidden();
            inboxAs($who['headers'])->getJson('/v1/orders/exports')->assertForbidden();
        }
        $id = requestOrderExport($this->owner['headers'], ['kind' => 'orders'])->assertStatus(202)->json('data.id');
        $other = ownerWithWorkspace('Other');
        inboxAs($other['headers'])->getJson("/v1/orders/exports/{$id}/download")->assertNotFound();
        inboxAs($other['headers'])->getJson('/v1/orders/exports')->assertOk()->assertJsonCount(0, 'data');
        inboxAs($this->owner['headers'])->postJson('/v1/orders/exports', ['kind' => 'orders'])->assertStatus(400); // no Idempotency-Key

        config(['orders.exports.per_day' => 1]);
        requestOrderExport($this->owner['headers'], ['kind' => 'orders'])->assertStatus(429)->assertJsonPath('code', 'export-limit');
        config(['trik.features.order_exports' => 'none']);
        requestOrderExport($this->owner['headers'], ['kind' => 'orders'])->assertNotFound();
    });

    it('checks again what the requester may see when the file is built', function (): void {
        Queue::fake([BuildOrderExport::class]);
        $second = teammate($this->ws, WorkspaceRole::Admin);
        $id = requestOrderExport($second['headers'], ['kind' => 'orders'])->assertStatus(202)->json('data.id');
        WorkspaceMember::query()->where('workspace_id', $this->ws)->where('user_id', $second['user']->id)->first()?->update(['role' => WorkspaceRole::Agent]);
        app(PermissionGate::class)->forget();

        expect(fn () => inWs($this->ws, fn () => app(OrderExports::class)->build($id)))->toThrow(RuntimeException::class);
        expect(inWs($this->ws, fn () => OrderExport::query()->find($id)?->status))->toBe('failed')
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('hands a file with phones or profit only to people who may see them, today', function (): void {
        config(['trik.features.profit' => 'all']);
        $id = requestOrderExport($this->owner['headers'], ['kind' => 'orders', 'q' => 'Hana'])->assertStatus(202)->json('data.id');
        $export = inWs($this->ws, fn () => OrderExport::query()->find($id));
        expect($export->with_phones)->toBeTrue()->and($export->with_profit)->toBeTrue()->and($export->filters)->toBe([]); // the searched name isn't kept

        $as = function (array $permissions): array {
            $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Exports '.count($permissions), 'permissions' => $permissions]));
            $who = teammate($this->ws, WorkspaceRole::Agent);
            WorkspaceMember::query()->where('workspace_id', $this->ws)->where('user_id', $who['user']->id)->first()?->update(['role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);
            app(PermissionGate::class)->forget();

            return $who['headers'];
        };
        $masked = $as(['orders.orders.view', 'orders.orders.export']);
        inboxAs($masked)->getJson("/v1/orders/exports/{$id}/download")->assertForbidden()->assertJsonPath('code', 'export-not-visible');
        $noProfit = $as(['orders.orders.view', 'orders.orders.export', 'contacts.pii.view']);
        inboxAs($noProfit)->getJson("/v1/orders/exports/{$id}/download")->assertForbidden();

        // their own file: phones masked, no profit, and anyone who may export may have it
        $own = requestOrderExport($masked, ['kind' => 'orders'])->assertStatus(202)->json('data.id');
        $csv = inboxAs($masked)->get("/v1/orders/exports/{$own}/download")->assertOk()->streamedContent();
        expect($csv)->toContain('#1')->not->toContain('201011110001')->not->toContain('net_profit');
        inboxAs($noProfit)->get("/v1/orders/exports/{$own}/download")->assertOk();
    });

    it('leaves no file behind when the build fails, is killed or never runs', function (): void {
        Queue::fake([BuildOrderExport::class]);
        $status = fn (string $id): ?string => inWs($this->ws, fn () => OrderExport::query()->find($id)?->status);
        $request = fn (): string => requestOrderExport($this->owner['headers'], ['kind' => 'orders', 'q' => 'Hana'])->assertStatus(202)->json('data.id');

        // killed half way: the queue calls the job's failed()
        $killed = $request();
        inWs($this->ws, fn () => OrderExport::query()->whereKey($killed)->update(['status' => 'running']));
        Storage::disk('local')->put("order-exports/{$this->ws}/{$killed}.csv", 'half');
        inWs($this->ws, fn () => (new BuildOrderExport($killed))->failed(new RuntimeException('timed out')));
        expect($status($killed))->toBe('failed')->and(Storage::disk('local')->allFiles())->toBe([])
            ->and(inWs($this->ws, fn () => OrderExport::query()->find($killed)?->filters))->toBe([]);

        // a lost worker says nothing: the hourly command closes it after a day
        $lost = $request();
        expect(inWs($this->ws, fn () => app(OrderExports::class)->expire()))->toBe(0)->and($status($lost))->toBe('queued');
        $this->travel(25)->hours();
        inWs($this->ws, fn () => app(OrderExports::class)->expire());
        expect($status($lost))->toBe('failed');

        // a ready one is not touched by a late failure
        $ready = $request();
        inWs($this->ws, fn () => app(OrderExports::class)->build($ready));
        inWs($this->ws, fn () => (new BuildOrderExport($ready))->failed(new RuntimeException('late')));
        expect($status($ready))->toBe('ready')->and(Storage::disk('local')->allFiles())->toHaveCount(1)
            ->and(glob(sys_get_temp_dir().'/trik-orders-*'))->toBe([]);
    });

    it('deletes the files of a deleted workspace, which no row leads to', function (): void {
        $disk = Storage::disk('local');
        $disk->put('order-exports/gone/old.csv', 'x');
        $disk->put('order-exports/gone/new.csv', 'x');
        $disk->put('contact-exports/other/old.csv', 'x');
        touch($disk->path('order-exports/gone/old.csv'), now()->subHours(97)->getTimestamp());
        touch($disk->path('contact-exports/other/old.csv'), now()->subHours(97)->getTimestamp());
        expect(OrderExports::sweep())->toBe(1)->and($disk->allFiles())->toEqualCanonicalizing(['order-exports/gone/new.csv', 'contact-exports/other/old.csv']);
    });

    it('deletes the file when it expires, and at once when a customer is erased', function (): void {
        $id = requestOrderExport($this->owner['headers'], ['kind' => 'orders', 'q' => 'Hana'])->assertStatus(202)->json('data.id');
        expect(Storage::disk('local')->allFiles())->toHaveCount(1);
        $this->travel(73)->hours();
        inboxAs($this->owner['headers'])->getJson("/v1/orders/exports/{$id}/download")->assertStatus(410);
        expect(inWs($this->ws, fn () => app(OrderExports::class)->expire()))->toBe(1)
            ->and(Storage::disk('local')->allFiles())->toBe([])
            ->and(inWs($this->ws, fn () => OrderExport::query()->find($id)?->filters))->toBe([]); // the searched name is gone too

        requestOrderExport($this->owner['headers'], ['kind' => 'orders'])->assertStatus(202);
        expect(Storage::disk('local')->allFiles())->toHaveCount(1);
        $redacted = inWs($this->ws, fn () => app(OrdersPersonalData::class)->redact(new DataSubject(phones: ['201011110001'], erase: true)));
        expect($redacted)->toBe(1)->and(Storage::disk('local')->allFiles())->toBe([]);
    });
});
