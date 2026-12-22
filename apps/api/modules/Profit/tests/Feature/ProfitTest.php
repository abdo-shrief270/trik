<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Queue\UniqueWhenQueued;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Profit\Application\Jobs\RecomputeProfitDay;
use Modules\Profit\Application\Jobs\RecomputeProfitSince;
use Modules\Profit\Application\ProfitDays;
use Modules\Profit\Application\Recompute;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../../../Couriers/tests/CouriersHelpers.php';

/** A Cairo day, $daysAgo days before today, as Y-m-d. */
function profitDay(int $daysAgo): string
{
    return CarbonImmutable::now('Africa/Cairo')->subDays($daysAgo)->toDateString();
}

/** @param list<array{0: string|null, 1: int, 2: int}> $items [sku, quantity, unit price] */
function profitOrder(string $ws, string $phone, array $items, OrderStatus $status = OrderStatus::Delivered, int $daysAgo = 0, string $payment = 'cod', int $shipping = 0, ?string $courier = 'bosta', ?Governorate $governorate = Governorate::Cairo): string
{
    return inWs($ws, fn (): string => app(RecordOrder::class)->handle(new OrderInput(
        source: OrderSource::Shopify, externalId: (string) random_int(1, PHP_INT_MAX), number: '#'.random_int(1000, 9999),
        customerPhone: $phone, customerName: 'Mona', address: new Address(raw: '12 شارع التحرير', governorate: $governorate),
        items: array_map(fn (array $i): OrderItemInput => new OrderItemInput('فستان '.($i[0] ?? ''), $i[1], $i[2], $i[0]), $items),
        placedAt: CarbonImmutable::parse(profitDay($daysAgo).' 12:00', 'Africa/Cairo'), shipping: $shipping,
        paymentMethod: $payment, status: $status, courier: $courier,
    ))->id);
}

function profitPost(array $headers, string $path, array $body = []): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson($path, $body);
}

function profitUpload(array $headers, string $path, string $csv, array $fields = []): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post($path, [...$fields, 'file' => UploadedFile::fake()->createWithContent('data.csv', $csv)], ['Accept' => 'application/json']);
}

function profitOf(array $headers, string $orderId): array
{
    return inboxAs($headers)->getJson("/v1/profit/orders/{$orderId}")->assertOk()->json('data');
}

function profitRole(string $ws, WorkspaceRole $role): array
{
    $member = teammate($ws, $role);
    app(PermissionGate::class)->forget();

    return $member['headers'];
}

beforeEach(function (): void {
    config(['trik.features.profit' => 'all', 'trik.features.ad_spend' => 'all', 'trik.features.reports' => 'all', 'profit.ad_spend_driver' => 'fake']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Profit Store');
    $this->ws = $this->owner['workspace'];
    $this->h = $this->owner['headers'];
});

describe('true profit per order', function (): void {
    it('computes each order from its costs, and past orders keep the cost of their time', function (): void {
        inboxAs($this->h)->putJson('/v1/profit/settings', ['shipping_cost' => 5000, 'cod_fee_bps' => 100, 'cod_fee_fixed' => 0])->assertOk()
            ->assertJsonPath('data.shipping_cost', 5000)->assertJsonPath('data.currency', 'EGP');
        profitPost($this->h, '/v1/profit/product-costs', ['sku' => 'D1', 'cost' => 30000, 'effective_from' => profitDay(30)])->assertCreated()
            ->assertJsonPath('data.currency', 'EGP')->assertJsonPath('data.effective_from', profitDay(30));
        $old = profitOrder($this->ws, '01011111111', [['D1', 2, 50000]], daysAgo: 10, shipping: 3000);

        // a new cost from 5 days ago: the old order keeps 300 a piece, the new one pays 400
        profitPost($this->h, '/v1/profit/product-costs', ['sku' => 'D1', 'cost' => 40000, 'effective_from' => profitDay(5)])->assertCreated();
        $new = profitOrder($this->ws, '01022222222', [['D1', 2, 50000]], daysAgo: 2, shipping: 3000);

        $a = profitOf($this->h, $old);
        expect($a)->toMatchArray([
            'outcome' => 'delivered', 'currency' => 'EGP', 'revenue' => 103000, 'product_cost' => 60000, 'shipping_cost' => 5000,
            'cod_fee' => 1030, 'return_cost' => 0, 'message_cost' => 0, 'ad_cost' => 0, 'profit' => 103000 - 60000 - 5000 - 1030,
            'estimated' => false, 'missing' => [], 'day' => profitDay(10),
        ])->and(profitOf($this->h, $new)['product_cost'])->toBe(80000);
    });

    it('shows refusals, cancellations and missing costs honestly', function (): void {
        inboxAs($this->h)->putJson('/v1/profit/settings', ['shipping_cost' => 5000, 'return_cost' => 4000, 'cod_fee_bps' => 0])->assertOk();
        $refused = profitOrder($this->ws, '01011111111', [['D1', 1, 50000]], OrderStatus::Returned, daysAgo: 1);
        $cancelled = profitOrder($this->ws, '01022222222', [['D1', 1, 50000]], OrderStatus::Cancelled, daysAgo: 1);
        $open = profitOrder($this->ws, '01033333333', [[null, 1, 50000]], OrderStatus::Confirmed, daysAgo: 1);

        expect(profitOf($this->h, $refused))->toMatchArray(['outcome' => 'refused', 'revenue' => 0, 'shipping_cost' => 5000, 'return_cost' => 4000, 'profit' => -9000, 'estimated' => false])
            ->and(profitOf($this->h, $cancelled))->toMatchArray(['outcome' => 'cancelled', 'profit' => 0, 'missing' => []])
            ->and(profitOf($this->h, $open))->toMatchArray(['outcome' => 'open', 'estimated' => true, 'missing' => ['product_cost']]);
    });

    it('recomputes when an order changes, and when costs or settings change', function (): void {
        $id = profitOrder($this->ws, '01011111111', [['D1', 1, 50000]], OrderStatus::Shipped, daysAgo: 3);
        expect(profitOf($this->h, $id))->toMatchArray(['outcome' => 'open', 'missing' => ['product_cost', 'shipping_cost', 'cod_fee']]);

        profitPost($this->h, '/v1/profit/product-costs', ['sku' => 'D1', 'cost' => 20000, 'effective_from' => profitDay(40)])->assertCreated();
        inboxAs($this->h)->putJson('/v1/profit/settings', ['shipping_cost' => 4500, 'cod_fee_fixed' => 500])->assertOk();
        inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $id)->update(['status' => 'delivered']));
        inWs($this->ws, fn () => app(ProfitDays::class)->compute($this->ws, profitDay(3)));

        expect(profitOf($this->h, $id))->toMatchArray(['outcome' => 'delivered', 'product_cost' => 20000, 'shipping_cost' => 4500, 'cod_fee' => 500, 'profit' => 25000, 'estimated' => false]);
    });

    it('fills in days never computed when a cost dated back is saved (orders from before profit was turned on)', function (): void {
        config(['trik.features.profit' => 'none']);
        $id = profitOrder($this->ws, '01011111111', [['D1', 1, 50000]], daysAgo: 12);
        $count = fn (): int => inWs($this->ws, fn (): int => DB::table('profit_orders')->count());
        expect($count())->toBe(0);

        config(['trik.features.profit' => 'all']);
        profitPost($this->h, '/v1/profit/product-costs', ['sku' => 'D1', 'cost' => 20000, 'effective_from' => profitDay(30)])->assertCreated();

        // computed by the queued range recompute, not by a read of the order
        expect($count())->toBe(1)
            ->and(inWs($this->ws, fn (): int => (int) DB::table('profit_orders')->where('order_id', $id)->value('product_cost')))->toBe(20000);
        $report = inboxAs($this->h)->getJson('/v1/analytics/profit?from='.profitDay(20).'&to='.profitDay(0))->assertOk();
        expect($report->json('data.totals.orders'))->toBe(1);
    });

    it('imports product costs from a spreadsheet and lists them a page at a time', function (): void {
        $csv = "sku,cost,effective_from,currency\nD1,120.50,".profitDay(20).",\nD2,5,".profitDay(20).",USD\nD3,oops,,\n";
        profitUpload($this->h, '/v1/profit/product-costs/import', $csv)->assertOk()
            ->assertJsonPath('data.saved', 2)->assertJsonPath('data.rejected', 1)->assertJsonPath('data.errors.0.reason', 'invalid_amount');
        $page = inboxAs($this->h)->getJson('/v1/profit/product-costs?per_page=1')->assertOk();
        expect($page->json('data'))->toHaveCount(1)->and($page->json('meta.next_cursor'))->toBeString();
        inboxAs($this->h)->getJson('/v1/profit/product-costs?sku=D2')->assertOk()->assertJsonPath('data.0.currency', 'USD')->assertJsonPath('data.0.cost', 500);

        // a cost in USD needs a rate: missing until one is stored, then converted
        $id = profitOrder($this->ws, '01011111111', [['D2', 2, 50000]], daysAgo: 1);
        expect(profitOf($this->h, $id)['missing'])->toContain('fx_rate');
        inboxAs($this->h)->putJson('/v1/profit/fx-rates', ['currency' => 'USD', 'effective_from' => profitDay(60), 'rate' => '50.5'])->assertOk()
            ->assertJsonPath('data.rate', '50.5');
        expect(profitOf($this->h, $id)['product_cost'])->toBe(2 * 25250);
        inboxAs($this->h)->getJson('/v1/profit/fx-rates')->assertOk()->assertJsonPath('data.0.rate_micros', 50_500_000)->assertJsonPath('meta.currency', 'EGP');
        inboxAs($this->h)->putJson('/v1/profit/fx-rates', ['currency' => 'EGP', 'effective_from' => profitDay(1), 'rate' => '1'])->assertUnprocessable();
        inboxAs($this->h)->deleteJson('/v1/profit/fx-rates/USD/'.profitDay(60))->assertNoContent();
    });

    it('refuses bad input and asks for an idempotency key on creation', function (): void {
        inboxAs($this->h)->postJson('/v1/profit/product-costs', ['sku' => 'D1', 'cost' => 1])->assertStatus(400);
        profitPost($this->h, '/v1/profit/product-costs', ['sku' => 'D1', 'cost' => -1])->assertUnprocessable();
        profitPost($this->h, '/v1/profit/product-costs', ['sku' => ' ', 'cost' => 1])->assertUnprocessable();
        profitPost($this->h, '/v1/profit/product-costs', ['sku' => 'D1', 'cost' => 1, 'currency' => 'egp'])->assertUnprocessable();
        inboxAs($this->h)->putJson('/v1/profit/settings', ['cod_fee_bps' => 10001])->assertUnprocessable();
        inboxAs($this->h)->putJson('/v1/profit/fx-rates', ['currency' => 'USD', 'effective_from' => profitDay(1), 'rate' => '-3'])->assertUnprocessable();
        inboxAs($this->h)->getJson('/v1/profit/orders/'.Str::uuid())->assertNotFound();
        inboxAs($this->h)->getJson('/v1/profit/product-costs?cursor=nonsense')->assertStatus(400);
    });
});

describe('courier fees', function (): void {
    it('uses the courier\'s settled fee instead of the shipping setting once a settlement is imported', function (): void {
        config(['trik.couriers.fake.enabled' => true, 'trik.couriers.fake.secret' => 'courier-secret', 'trik.features.couriers' => 'all']);
        inboxAs($this->h)->putJson('/v1/profit/settings', ['shipping_cost' => 5000, 'cod_fee_bps' => 100])->assertOk();
        $account = cpConnect($this->h)->assertCreated()->json('data.id');
        $order = cpOrder($this->ws, 'PF-1');
        $tracking = cpBook($this->h, $order->id)->assertSuccessful()->json('data.tracking_number');
        $before = profitOf($this->h, $order->id);
        expect($before['shipping_cost'])->toBe(5000)->and($before['cod_fee'])->toBeGreaterThan(0);

        inboxAs($this->h)->post('/v1/couriers/settlements', [
            'account_id' => $account, 'file' => UploadedFile::fake()->createWithContent('s.csv', "tracking_number,cod_collected,fees\n{$tracking},100,45.50\n"),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.matched', 1);

        // the fee includes collection: no COD fee on top
        expect(profitOf($this->h, $order->id))->toMatchArray(['shipping_cost' => 4550, 'cod_fee' => 0]);
    });
});

describe('profit reports', function (): void {
    it('rolls up by day, product, governorate, courier and campaign, adding up to the orders', function (): void {
        inboxAs($this->h)->putJson('/v1/profit/settings', ['shipping_cost' => 5000, 'cod_fee_bps' => 0])->assertOk();
        profitPost($this->h, '/v1/profit/product-costs', ['sku' => 'D1', 'cost' => 20000, 'effective_from' => profitDay(30)])->assertCreated();
        profitPost($this->h, '/v1/profit/product-costs', ['sku' => 'D2', 'cost' => 10000, 'effective_from' => profitDay(30)])->assertCreated();
        $a = profitOrder($this->ws, '01011111111', [['D1', 1, 60000], ['D2', 2, 20000]], daysAgo: 2);
        $b = profitOrder($this->ws, '01022222222', [['D1', 1, 60000]], daysAgo: 1, courier: 'aramex', governorate: Governorate::Giza);
        $c = profitOrder($this->ws, '01033333333', [['D2', 1, 20000]], OrderStatus::Returned, daysAgo: 1);
        $sum = array_sum(array_map(fn (string $id): int => profitOf($this->h, $id)['profit'], [$a, $b, $c]));

        $q = '/v1/analytics/profit?from='.profitDay(7).'&to='.profitDay(0);
        $days = inboxAs($this->h)->getJson($q)->assertOk()->assertJsonPath('data.by', 'day')->assertJsonPath('data.currency', 'EGP');
        expect($days->json('data.totals.profit'))->toBe($sum)
            ->and($days->json('data.totals.orders'))->toBe(3)
            ->and($days->json('data.totals.refused'))->toBe(1)
            ->and($days->json('data.totals.units'))->toBe(5)
            ->and(collect($days->json('data.groups'))->pluck('key')->all())->toBe([profitDay(2), profitDay(1)]);

        $products = collect(inboxAs($this->h)->getJson($q.'&by=product')->assertOk()->json('data.groups'))->keyBy('key');
        expect($products['D1']['units'])->toBe(2)->and($products['D2']['units'])->toBe(3)
            ->and($products['D1']['product_cost'])->toBe(40000)
            ->and($products['D1']['profit'] + $products['D2']['profit'])->toBe($sum)
            ->and($products['D1']['label'])->toBe('فستان D1');

        $governorates = collect(inboxAs($this->h)->getJson($q.'&by=governorate')->json('data.groups'))->keyBy('key');
        expect($governorates['GZ']['orders'])->toBe(1)->and($governorates['C']['orders'])->toBe(2);
        $couriers = collect(inboxAs($this->h)->getJson($q.'&by=courier')->json('data.groups'))->keyBy('key');
        expect($couriers['aramex']['revenue'])->toBe(60000);
        expect(inboxAs($this->h)->getJson($q.'&by=campaign')->json('data.groups.0.key'))->toBe('none');
        inboxAs($this->h)->getJson($q.'&by=nonsense')->assertUnprocessable();
        inboxAs($this->h)->getJson('/v1/analytics/profit?from=2026-13-01')->assertUnprocessable();
    });
});

describe('ad spend and results per ad', function (): void {
    it('imports spend, converts it at the stored rate, gives it to the ad\'s orders and reports ROAS', function (): void {
        $number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-PROFIT', ['api_key' => 'k']));
        deliver($number, CloudApi::wrap('PNID-PROFIT', [
            'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => '201011111111']],
            // before the order (profitOrder places it at 12:00 Cairo today): after noon, "now" came after the order and
            // the ad no longer explained it, so the test failed from 10:00 UTC on
            'messages' => [['from' => '201011111111', 'id' => 'wamid.PAD1', 'timestamp' => (string) min(now()->getTimestamp(), CarbonImmutable::parse(profitDay(0).' 11:00', 'Africa/Cairo')->getTimestamp()), 'type' => 'text', 'text' => ['body' => 'متاح؟'],
                'referral' => ['source_type' => 'ad', 'source_id' => '120200000', 'source_url' => 'https://fb.me/x', 'headline' => 'Winter dresses', 'ctwa_clid' => 'abc']]],
        ]));
        $fromAd = profitOrder($this->ws, '01011111111', [['D1', 1, 100000]]);
        $organic = profitOrder($this->ws, '01022222222', [['D1', 1, 50000]], OrderStatus::Confirmed);

        $today = profitDay(0);
        $csv = "Day,Campaign name,Ad name,Ad ID,Amount spent (USD),Impressions,Link clicks\n{$today},Winter,Dress,120200000,10.00,1000,30\n{$today},Brand,,,4.00,500,10\n";
        profitUpload($this->h, '/v1/profit/ad-spend/import', $csv, ['platform' => 'meta'])->assertOk()
            ->assertJsonPath('data.saved', 2)->assertJsonPath('data.days', [$today]);
        // no USD rate yet: not converted, the orders say so
        expect(profitOf($this->h, $fromAd)['missing'])->toContain('fx_rate');

        inboxAs($this->h)->putJson('/v1/profit/fx-rates', ['currency' => 'USD', 'effective_from' => profitDay(10), 'rate' => '50'])->assertOk();
        inboxAs($this->h)->getJson('/v1/profit/ad-spend?platform=meta')->assertOk()->assertJsonPath('data.0.spend_converted', fn ($v): bool => in_array($v, [50000, 20000], true));
        // the ad's 500 EGP to its order; the unmatched 200 EGP blended over both
        expect(profitOf($this->h, $fromAd)['ad_cost'])->toBe(50000 + 10000)
            ->and(profitOf($this->h, $fromAd)['attribution'])->toBe('ad:120200000')
            ->and(profitOf($this->h, $organic)['ad_cost'])->toBe(10000);

        $ads = collect(inboxAs($this->h)->getJson('/v1/analytics/ads?from='.profitDay(1).'&to='.$today)->assertOk()->json('data.ads'))->keyBy('ad_id');
        expect($ads['120200000'])->toMatchArray([
            'platform' => 'meta', 'source_type' => 'ad', 'headline' => 'Winter dresses', 'ad_name' => 'Dress', 'campaign_name' => 'Winter',
            'conversations' => 1, 'orders' => 1, 'delivered_orders' => 1, 'delivered_revenue' => 100000, 'spend' => 50000, 'roas' => 2.0,
            'cost_per_delivered' => 50000, 'spend_complete' => true,
        ]);

        $campaigns = collect(inboxAs($this->h)->getJson('/v1/analytics/profit?by=campaign&from='.$today.'&to='.$today)->json('data.groups'))->keyBy('key');
        expect($campaigns['ad:120200000']['label'])->toBe('Dress')->and($campaigns['ad:120200000']['ad_cost'])->toBe(60000);

        // importing the same day again replaces it, never adds
        profitUpload($this->h, '/v1/profit/ad-spend/import', $csv, ['platform' => 'meta'])->assertOk();
        expect(inWs($this->ws, fn (): int => DB::table('profit_ad_spend')->count()))->toBe(2);
    });

    it('keeps a day\'s spend without orders unallocated and still in the day\'s profit', function (): void {
        inboxAs($this->h)->putJson('/v1/profit/fx-rates', ['currency' => 'USD', 'effective_from' => profitDay(10), 'rate' => '50'])->assertOk();
        profitUpload($this->h, '/v1/profit/ad-spend/import', "date,spend,currency\n".profitDay(3).",2,USD\n", ['platform' => 'tiktok'])->assertOk();
        $day = inboxAs($this->h)->getJson('/v1/analytics/profit?from='.profitDay(3).'&to='.profitDay(3))->assertOk();
        expect($day->json('data.totals.unallocated_cost'))->toBe(10000)->and($day->json('data.totals.profit'))->toBe(-10000);
    });

    it('connects an ad account without returning its token, syncs it, and keeps a token failure on it', function (): void {
        $created = profitPost($this->h, '/v1/profit/ad-accounts', ['platform' => 'meta', 'external_id' => 'act_1234567', 'name' => 'Main', 'currency' => 'USD', 'access_token' => 'EAAB-secret-token']);
        $created
            ->assertCreated()->assertJsonPath('data.external_id', '1234567')->assertJsonPath('data.status', 'active');
        expect($created->getContent())->not->toContain('EAAB-secret-token')->not->toContain('access_token');
        $raw = inWs($this->ws, fn () => DB::table('profit_ad_accounts')->value('access_token'));
        expect($raw)->not->toContain('EAAB')->and(decrypt($raw, false))->toBe('EAAB-secret-token');

        // the Fake: 4 ads a day, the last 3 days
        expect(inWs($this->ws, fn (): int => DB::table('profit_ad_spend')->where('source', 'api')->count()))->toBe(12);
        inboxAs($this->h)->getJson('/v1/profit/ad-accounts')->assertOk()->assertJsonPath('data.0.last_error', null)
            ->assertJsonPath('data.0.last_synced_at', fn ($v): bool => is_string($v));

        $bad = profitPost($this->h, '/v1/profit/ad-accounts', ['platform' => 'tiktok', 'external_id' => '70000001', 'name' => 'TT', 'currency' => 'USD', 'access_token' => 'invalid-token'])->assertCreated();
        inboxAs($this->h)->getJson('/v1/profit/ad-accounts')->assertOk()->assertJsonPath('data.1.status', 'error')->assertJsonPath('data.1.last_error', 'token-invalid');

        inboxAs($this->h)->postJson('/v1/profit/ad-accounts/'.$bad->json('data.id').'/sync', ['from' => profitDay(100), 'to' => profitDay(0)])->assertUnprocessable();
        inboxAs($this->h)->postJson('/v1/profit/ad-accounts/'.$created->json('data.id').'/sync', ['from' => profitDay(5), 'to' => profitDay(4)])->assertStatus(202);
        expect(inWs($this->ws, fn (): int => DB::table('profit_ad_spend')->where('source', 'api')->count()))->toBe(20);

        profitPost($this->h, '/v1/profit/ad-accounts', ['platform' => 'google', 'external_id' => 'not-an-id', 'name' => 'G', 'currency' => 'USD', 'access_token' => 'ya29.xxxxxx'])->assertUnprocessable();
        inboxAs($this->h)->deleteJson('/v1/profit/ad-accounts/'.$created->json('data.id'))->assertNoContent();
        expect(inWs($this->ws, fn (): int => DB::table('profit_ad_spend')->whereNull('account_id')->count()))->toBe(20);
    });
});

describe('access', function (): void {
    it('shows finance data to owners and admins only', function (string $method, string $path): void {
        foreach ([WorkspaceRole::Admin->value => true, WorkspaceRole::Supervisor->value => false, WorkspaceRole::Agent->value => false,
            WorkspaceRole::Marketer->value => false, WorkspaceRole::ReadOnly->value => false, WorkspaceRole::ConfirmationAgent->value => false] as $role => $may) {
            $status = inboxAs(profitRole($this->ws, WorkspaceRole::from($role)))->withHeader('Idempotency-Key', (string) Str::uuid())->json($method, $path)->status();
            expect($status === 403)->toBe(! $may, "{$role} {$method} {$path}: {$status}");
        }
    })->with([
        ['GET', '/v1/analytics/profit'],
        ['GET', '/v1/analytics/ads'],
        ['GET', '/v1/profit/settings'],
        ['PUT', '/v1/profit/settings'],
        ['GET', '/v1/profit/product-costs'],
        ['POST', '/v1/profit/product-costs'],
        ['GET', '/v1/profit/ad-accounts'],
        ['POST', '/v1/profit/ad-accounts'],
        ['GET', '/v1/profit/ad-spend'],
    ]);

    it('keeps every workspace\'s costs, spend, accounts and orders to itself', function (): void {
        $cost = profitPost($this->h, '/v1/profit/product-costs', ['sku' => 'D1', 'cost' => 100])->json('data.id');
        $account = profitPost($this->h, '/v1/profit/ad-accounts', ['platform' => 'meta', 'external_id' => '1234567', 'name' => 'Main', 'currency' => 'USD', 'access_token' => 'EAAB-secret'])->json('data.id');
        $order = profitOrder($this->ws, '01011111111', [['D1', 1, 1000]]);
        inboxAs($this->h)->getJson("/v1/profit/orders/{$order}")->assertOk();

        $other = ownerWithWorkspace('Other');
        $h2 = $other['headers'];
        inboxAs($h2)->getJson("/v1/profit/orders/{$order}")->assertNotFound();
        inboxAs($h2)->deleteJson("/v1/profit/product-costs/{$cost}")->assertNotFound();
        inboxAs($h2)->deleteJson("/v1/profit/ad-accounts/{$account}")->assertNotFound();
        inboxAs($h2)->postJson("/v1/profit/ad-accounts/{$account}/sync")->assertNotFound();
        expect(inboxAs($h2)->getJson('/v1/profit/product-costs')->json('data'))->toBe([])
            ->and(inboxAs($h2)->getJson('/v1/profit/ad-spend')->json('data'))->toBe([])
            ->and(inboxAs($h2)->getJson('/v1/profit/ad-accounts')->json('data'))->toBe([])
            ->and(inboxAs($h2)->getJson('/v1/analytics/profit')->json('data.totals.orders'))->toBe(0);
        // a header for a workspace the user isn't in
        inboxAs([...$h2, 'X-Workspace-Id' => $this->ws])->getJson('/v1/profit/product-costs')->assertForbidden();
    });

    it('answers 404 and computes nothing while the flags are off', function (): void {
        config(['trik.features.profit' => 'none', 'trik.features.ad_spend' => 'none']);
        inboxAs($this->h)->getJson('/v1/profit/settings')->assertNotFound();
        inboxAs($this->h)->getJson('/v1/analytics/profit')->assertNotFound();
        $order = profitOrder($this->ws, '01011111111', [['D1', 1, 1000]]);
        expect(inWs($this->ws, fn (): int => DB::table('profit_orders')->where('order_id', $order)->count()))->toBe(0);

        config(['trik.features.profit' => 'all']);
        inboxAs($this->h)->getJson('/v1/profit/ad-accounts')->assertNotFound();
        inboxAs($this->h)->getJson('/v1/analytics/ads')->assertNotFound();
    });
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        $this->shard2 = useSecondShard();
        config(['shards.placement' => 2]);
        $this->owner2 = ownerWithWorkspace('Shard Two');
        $this->ws2 = $this->owner2['workspace'];
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it('keeps the profit and its rollups on the workspace\'s shard', function (): void {
        expect(shardOf($this->ws2)->getName())->toBe('shard_2');
        $h = $this->owner2['headers'];
        inboxAs($h)->putJson('/v1/profit/settings', ['shipping_cost' => 1000, 'cod_fee_bps' => 0])->assertOk();
        $order = profitOrder($this->ws2, '01011111111', [['S2', 1, 5000]]);

        expect(profitOf($h, $order)['profit'])->toBe(4000)
            ->and(inWs($this->ws2, fn (): int => $this->shard2->table('profit_daily')->where('dimension', 'all')->count()))->toBe(1)
            ->and(DB::connection('owner')->table('profit_orders')->where('order_id', $order)->count())->toBe(0);
        inboxAs($this->h)->getJson("/v1/profit/orders/{$order}")->assertNotFound();
    });
});

describe('review follow-ups (#584)', function (): void {
    it('counts one source per platform and day: an account\'s API wins over a campaign-level CSV, the most detailed level within a source', function (): void {
        $day = profitDay(1);
        profitPost($this->h, '/v1/profit/ad-accounts', ['platform' => 'meta', 'external_id' => 'act_7654321', 'name' => 'Main', 'currency' => 'EGP', 'access_token' => 'EAAB-token'])->assertCreated();
        $api = (int) inWs($this->ws, fn () => DB::table('profit_ad_spend')->where('source', 'api')->where('day', $day)->sum('spend_converted'));
        expect($api)->toBeGreaterThan(0);

        // the same Meta day from a campaign-level export (by name, as Ads Manager exports it) and a TikTok row
        profitUpload($this->h, '/v1/profit/ad-spend/import', "date,campaign name,spend,currency\n{$day},Winter,300,EGP\n", ['platform' => 'meta'])->assertOk();
        profitUpload($this->h, '/v1/profit/ad-spend/import', "date,campaign name,spend,currency\n{$day},TT Winter,40,EGP\n", ['platform' => 'tiktok'])->assertOk();

        // no orders that day: the day's spend is unallocated; the Meta CSV row is listed, not counted
        $totals = inboxAs($this->h)->getJson("/v1/analytics/profit?from={$day}&to={$day}")->assertOk()->json('data.totals');
        expect($totals['unallocated_cost'])->toBe($api + 4000);
        $rows = collect(inboxAs($this->h)->getJson("/v1/profit/ad-spend?from={$day}&to={$day}")->assertOk()->json('data'));
        expect($rows->where('source', 'csv')->where('platform', 'meta')->first()['counted'])->toBeFalse()
            ->and($rows->where('platform', 'tiktok')->first()['counted'])->toBeTrue()
            ->and($rows->where('source', 'api')->pluck('counted')->unique()->all())->toBe([true]);

        // within one source: a campaign row and its own ad rows count once, at the ad level; another campaign still counts
        $other = profitDay(5);
        profitUpload($this->h, '/v1/profit/ad-spend/import', "date,campaign id,ad set id,ad id,spend,currency\n"
            ."{$other},C1,,,500,EGP\n{$other},C1,S1,,250,EGP\n{$other},C1,S1,A1,200,EGP\n{$other},C1,S1,A2,100,EGP\n{$other},C2,S9,,70,EGP\n", ['platform' => 'tiktok'])->assertOk();
        expect(inboxAs($this->h)->getJson("/v1/analytics/profit?from={$other}&to={$other}")->assertOk()->json('data.totals.unallocated_cost'))->toBe(30000 + 7000);
    });

    it('backfills a workspace that turned profit on after its orders, idempotently, for one workspace or all', function (): void {
        config(['trik.features.profit' => 'none']);
        $orders = [profitOrder($this->ws, '+201001112201', [['SKU-B', 1, 50000]], daysAgo: 2), profitOrder($this->ws, '+201001112202', [['SKU-B', 2, 50000]], daysAgo: 9)];
        $other = ownerWithWorkspace('Second Store');
        profitOrder($other['workspace'], '+201001112203', [['SKU-C', 1, 30000]], daysAgo: 1);
        config(['trik.features.profit' => 'all']);
        $computed = fn (string $ws): int => inWs($ws, fn (): int => DB::table('profit_orders')->count());
        expect($computed($this->ws))->toBe(0);

        $this->artisan('profit:backfill')->assertFailed();
        $this->artisan('profit:backfill', ['workspace' => 'not-a-uuid'])->assertFailed();
        $this->artisan('profit:backfill', ['workspace' => $this->ws, '--days' => 5])->assertSuccessful();
        expect($computed($this->ws))->toBe(1); // 9 days ago is before --days
        $this->artisan('profit:backfill', ['workspace' => $this->ws])->assertSuccessful();
        $this->artisan('profit:backfill', ['workspace' => $this->ws])->assertSuccessful();
        expect($computed($this->ws))->toBe(count($orders))
            ->and(inWs($this->ws, fn () => DB::table('profit_orders')->pluck('order_id')->sort()->values()->all()))->toBe(collect($orders)->sort()->values()->all())
            ->and($computed($other['workspace']))->toBe(0);

        $this->artisan('profit:backfill', ['--all' => true, '--chunk' => 1])->assertSuccessful();
        expect($computed($other['workspace']))->toBe(1)->and($computed($this->ws))->toBe(2);
    });

    it('returns an ad\'s source_url only when it is https', function (): void {
        $number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-URL', ['api_key' => 'k']));
        foreach ([['201033333331', '555', 'javascript:alert(document.cookie)'], ['201033333332', '556', 'https://fb.me/old'], ['201033333333', '557', 'https://fb.me/ok']] as $i => [$phone, $ad, $url]) {
            deliver($number, CloudApi::wrap('PNID-URL', [
                'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => $phone]],
                'messages' => [['from' => $phone, 'id' => 'wamid.URL'.$i, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'hi'],
                    'referral' => ['source_type' => 'ad', 'source_id' => $ad, 'source_url' => $url, 'headline' => 'Ad '.$ad]]],
            ]));
        }
        // a plain http link kept before the rule reads as null too
        inWs($this->ws, fn () => DB::update("update channels_touches set ad = jsonb_set(ad, '{source_url}', to_jsonb('http://fb.me/old'::text)) where ad->>'source_id' = '556'"));

        $ads = collect(inboxAs($this->h)->getJson('/v1/analytics/ads?from='.profitDay(1).'&to='.profitDay(0))->assertOk()->json('data.ads'))->keyBy('ad_id');
        expect($ads['555']['source_url'])->toBeNull()->and($ads['556']['source_url'])->toBeNull()->and($ads['557']['source_url'])->toBe('https://fb.me/ok');
    });

    it('takes no unique lock when the queue is off (null, as in trik:demo) or runs jobs inline (sync)', function (): void {
        $day = profitDay(0);
        $free = function (object $job): bool {
            $lock = Cache::lock(UniqueLock::getKey($job), 10);
            $got = $lock->get();
            if ($got) {
                $lock->release();
            }

            return (bool) $got;
        };

        config(['queue.connections.null' => ['driver' => 'null'], 'queue.default' => 'null']);
        app(Recompute::class)->day($this->ws, $day);
        app(Recompute::class)->since($this->ws, $day);
        expect($free(new RecomputeProfitDay($this->ws, $day)))->toBeTrue()
            ->and($free(new RecomputeProfitSince($this->ws, $day)))->toBeTrue();

        // inline: the day is computed at once and no lock is left behind either
        config(['queue.default' => 'sync']);
        $order = profitOrder($this->ws, '+201001112204', [['SKU-D', 1, 50000]]);
        expect(inWs($this->ws, fn () => DB::table('profit_orders')->where('order_id', $order)->exists()))->toBeTrue()
            ->and($free(new RecomputeProfitDay($this->ws, $day)))->toBeTrue();

        // a real queue still takes it
        expect(UniqueWhenQueued::queueRunsInline('redis'))->toBeFalse()
            ->and(UniqueWhenQueued::queueRunsInline('sync'))->toBeTrue()
            ->and(UniqueWhenQueued::queueRunsInline('null'))->toBeTrue();
    });
});

describe('review follow-ups (#593)', function (): void {
    it('staggers profit:backfill --all: a capped number of workspaces a run, each later than the last, and continues where it stopped', function (): void {
        Queue::fake();
        ownerWithWorkspace('Second Store');
        ownerWithWorkspace('Third Store');
        $all = Catalog::table('workspaces')->whereNull('suspended_at')->orderBy('id')->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        $total = count($all);
        expect($total)->toBeGreaterThanOrEqual(3);
        $pushed = function (): array {
            $jobs = [];
            Queue::assertPushed(RecomputeProfitSince::class, function (RecomputeProfitSince $job) use (&$jobs): bool {
                $jobs[] = ['ws' => $job->workspaceId, 'delay' => $job->delay instanceof DateTimeInterface ? $job->delay->getTimestamp() - now()->getTimestamp() : (int) $job->delay, 'spread' => $job->spread];

                return true;
            });

            return $jobs;
        };

        // the first run: at most --limit workspaces, 60 s apart, each one's days spread over those 60 s
        $this->artisan('profit:backfill', ['--all' => true, '--limit' => $total - 1, '--stagger' => 60, '--chunk' => 1])->assertSuccessful();
        $first = $pushed();
        expect(array_column($first, 'ws'))->toBe(array_slice($all, 0, $total - 1))
            ->and(array_column($first, 'delay'))->toBe(array_map(fn (int $i): int => $i * 60, range(0, $total - 2)))
            ->and(array_unique(array_column($first, 'spread')))->toBe([60]);

        // the next run continues after the last one queued, and starts after the previous run's last delay
        Queue::fake();
        $this->artisan('profit:backfill', ['--all' => true, '--limit' => $total - 1, '--stagger' => 60])->assertSuccessful()
            ->expectsOutputToContain('Every workspace is queued');
        $second = $pushed();
        expect(array_column($second, 'ws'))->toBe([$all[$total - 1]])
            ->and($second[0]['delay'])->toBeGreaterThanOrEqual(($total - 1) * 60 - 5);

        // finished: a new run starts from the first workspace again (idempotent: the days are recomputed, never doubled)
        Queue::fake();
        $this->artisan('profit:backfill', ['--all' => true, '--limit' => 1])->assertSuccessful();
        expect(array_column($pushed(), 'ws'))->toBe([$all[0]]);
        Queue::fake();
        $this->artisan('profit:backfill', ['--all' => true, '--limit' => 1, '--restart' => true])->assertSuccessful();
        expect(array_column($pushed(), 'ws'))->toBe([$all[0]]);
        $this->artisan('profit:backfill', ['--all' => true, '--after' => 'not-a-uuid'])->assertFailed();
    });

    it('spreads a workspace\'s day jobs over the stagger instead of queueing them all with the same delay', function (): void {
        foreach ([2, 9, 20] as $daysAgo) {
            profitOrder($this->ws, '+20100111'.str_pad((string) $daysAgo, 4, '0', STR_PAD_LEFT), [['SKU-B', 1, 50000]], daysAgo: $daysAgo);
        }
        Queue::fake();
        (new RecomputeProfitSince($this->ws, profitDay(30), 90))->handle(app(Recompute::class), app(TenantContext::class));
        $delays = [];
        Queue::assertPushed(RecomputeProfitDay::class, function (RecomputeProfitDay $job) use (&$delays): bool {
            $delays[$job->day] = $job->delay instanceof DateTimeInterface ? $job->delay->getTimestamp() - now()->getTimestamp() : (int) $job->delay;

            return true;
        });
        ksort($delays);
        $base = (int) config('profit.recompute_delay', 60);
        expect(array_values($delays))->toBe([$base, $base + 30, $base + 60]);

        // a job queued by the previous release (no spread) still runs: every day at the usual delay
        $old = (new ReflectionClass(RecomputeProfitSince::class))->newInstanceWithoutConstructor(); // as unserialize builds it
        expect($old->spread)->toBe(0);
    });
});

describe('review follow-ups (2026-12-22)', function (): void {
    it('holds a queued day\'s unique lock for its delay plus 900 s, so a long backfill delay never lets a second copy in', function (): void {
        config(['queue.default' => 'redis']);
        Queue::fake();
        $day = profitDay(3);
        $from = profitDay(10);
        $count = fn (): int => Queue::pushed(RecomputeProfitDay::class)->filter(fn (RecomputeProfitDay $j): bool => $j->day === $day)->count();

        inWs($this->ws, function () use ($day, $from): void {
            RecomputeProfitDay::dispatch($this->ws, $day)->delay(6000);
        });
        expect((new RecomputeProfitDay($this->ws, $day))->delay(6000)->uniqueFor())->toBe(6900)
            ->and((new RecomputeProfitDay($this->ws, $day))->delay(now()->addSeconds(100))->uniqueFor())->toBe(1000)
            ->and((new RecomputeProfitDay($this->ws, $day))->uniqueFor())->toBe(900);

        // past the old fixed 900 s, the first copy still waits: the second is not queued
        $this->travel(1000)->seconds();
        inWs($this->ws, function () use ($day, $from): void {
            RecomputeProfitDay::dispatch($this->ws, $day)->delay(60);
        });
        expect($count())->toBe(1);

        // after the delay and the margin the lock is gone
        $this->travel(6000)->seconds();
        inWs($this->ws, function () use ($day, $from): void {
            RecomputeProfitDay::dispatch($this->ws, $day)->delay(60);
        });
        expect($count())->toBe(2);

        // the same for the range job
        inWs($this->ws, function () use ($day, $from): void {
            RecomputeProfitSince::dispatch($this->ws, $from, 60)->delay(3000);
        });
        $this->travel(2000)->seconds();
        inWs($this->ws, function () use ($day, $from): void {
            RecomputeProfitSince::dispatch($this->ws, $from, 60);
        });
        expect(Queue::pushed(RecomputeProfitSince::class)->count())->toBe(1);
    });
});
