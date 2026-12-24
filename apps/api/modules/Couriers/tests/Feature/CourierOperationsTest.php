<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Governorate;
use Modules\Couriers\Application\Shipments;
use Modules\Couriers\Infrastructure\Models\Account;
use Modules\Couriers\Infrastructure\Models\CouriersSettings;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Couriers\Infrastructure\Providers\FakeCourier;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderEvent;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../CouriersHelpers.php';

beforeEach(function (): void {
    config(['trik.couriers.fake.enabled' => true, 'trik.couriers.fake.secret' => 'courier-secret', 'trik.features.couriers' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Courier Store');
    $this->ws = $this->owner['workspace'];
});

it('connects a courier account: credentials checked and encrypted, the webhook secret shown once (#202)', function (): void {
    cpConnect($this->owner['headers'], 'invalid-key')->assertUnprocessable()->assertJsonPath('code', 'invalid-credentials');
    cpConnect($this->owner['headers'], 'short')->assertUnprocessable()->assertJsonValidationErrors(['credentials.api_key']);
    $res = cpConnect($this->owner['headers'], 'fake-key-123', ['label' => 'Main'])->assertCreated()
        ->assertJsonPath('data.provider', 'fake')->assertJsonPath('data.is_default', true)->assertJsonPath('data.label', 'Main');
    $id = $res->json('data.id');
    $secret = $res->json('data.webhook_secret');
    expect($secret)->toBeString()->toHaveLength(40)
        ->and($res->json('data.webhook_url'))->toEndWith("/webhooks/couriers/fake/{$id}")
        ->and($res->json('data'))->not->toHaveKey('credentials');
    cpConnect($this->owner['headers'])->assertConflict()->assertJsonPath('code', 'account-exists');

    // encrypted at rest: neither the key nor the secret is in the row
    $raw = (array) inWs($this->ws, fn () => DB::table('couriers_accounts')->where('id', $id)->first());
    expect((string) $raw['credentials'])->not->toContain('fake-key-123')->and((string) $raw['webhook_secret'])->not->toContain($secret);

    $list = inboxAs($this->owner['headers'])->getJson('/v1/couriers/accounts')->assertOk();
    expect($list->json('data.0'))->not->toHaveKey('webhook_secret')->not->toHaveKey('credentials')
        ->and($list->json('meta.providers.0.key'))->toBe('fake')
        ->and($list->json('meta.providers.0.capabilities'))->toContain('reschedule', 'return_pickup', 'settlements');

    $rotated = inboxAs($this->owner['headers'])->patchJson("/v1/couriers/accounts/{$id}", ['rotate_webhook_secret' => true, 'label' => 'Renamed'])->assertOk()
        ->assertJsonPath('data.label', 'Renamed')->json('data.webhook_secret');
    expect($rotated)->toBeString()->not->toBe($secret);
    inboxAs($this->owner['headers'])->patchJson("/v1/couriers/accounts/{$id}", ['credentials' => ['api_key' => 'invalid-key']])->assertUnprocessable();

    // permissions and other workspaces
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/couriers/accounts')->assertForbidden();
    cpConnect($agent['headers'])->assertForbidden();
    $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
    inboxAs($supervisor['headers'])->getJson('/v1/couriers/accounts')->assertOk();
    inboxAs($supervisor['headers'])->deleteJson("/v1/couriers/accounts/{$id}")->assertForbidden();
    $other = ownerWithWorkspace('Other Store');
    inboxAs($other['headers'])->patchJson("/v1/couriers/accounts/{$id}", ['label' => 'x'])->assertNotFound();
    inboxAs($other['headers'])->deleteJson("/v1/couriers/accounts/{$id}")->assertNotFound();
    inboxAs($other['headers'])->getJson('/v1/couriers/accounts')->assertOk()->assertJsonCount(0, 'data');

    inboxAs($this->owner['headers'])->deleteJson("/v1/couriers/accounts/{$id}")->assertNoContent();
    expect(inWs($this->ws, fn () => Account::query()->findOrFail($id)->only(['status', 'credentials', 'is_default'])))
        ->toBe(['status' => 'disconnected', 'credentials' => null, 'is_default' => false]);
    // the flag off: the endpoints don't exist
    config(['trik.features.couriers' => 'none']);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/accounts')->assertNotFound();
});

it('keeps a System Lab workspace on the fake courier, and Bosta behind its own switch', function (): void {
    config(['trik.couriers.bosta.enabled' => true]);
    Http::fake(['*' => Http::response(['success' => true, 'data' => []])]);
    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'b1'])->postJson('/v1/couriers/accounts', ['provider' => 'bosta', 'credentials' => ['api_key' => str_repeat('k', 20)]])
        ->assertCreated()->assertJsonPath('data.provider', 'bosta');
    inboxAs($this->owner['headers'])->deleteJson('/v1/couriers/accounts/'.inWs($this->ws, fn () => Account::query()->sole()->id))->assertNoContent();
    Catalog::table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]);
    app()->forgetInstance(SandboxWorkspaces::class);
    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'b2'])->postJson('/v1/couriers/accounts', ['provider' => 'bosta', 'credentials' => ['api_key' => str_repeat('j', 20)]])
        ->assertUnprocessable();
    cpConnect($this->owner['headers'])->assertCreated(); // the fake courier stays available in the lab
    config(['trik.couriers.bosta.enabled' => false]);
    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'b3'])->postJson('/v1/couriers/accounts', ['provider' => 'bosta', 'credentials' => ['api_key' => str_repeat('j', 20)]])
        ->assertUnprocessable();
});

it('books on the account, suggests the default without history, logs an override, and prints labels (#195, #204)', function (): void {
    $account = cpConnect($this->owner['headers'])->json('data.id');
    $order = cpOrder($this->ws, 'CP-1');
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$order->id}/courier-suggestion")->assertOk()
        ->assertJsonPath('data.basis', 'default')->assertJsonPath('data.suggested.account_id', $account)->assertJsonPath('data.decision', null);

    $res = cpBook($this->owner['headers'], $order->id)->assertCreated()->assertJsonPath('data.account_id', $account)->assertJsonPath('data.kind', 'delivery')
        ->assertJsonPath('data.cod_amount', 95000);
    $tracking = $res->json('data.tracking_number');
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$order->id}/courier-suggestion")->assertOk()
        ->assertJsonPath('data.decision.provider', 'fake')->assertJsonPath('data.decision.overridden', false);
    $shipment = inWs($this->ws, fn () => Shipment::query()->sole());
    expect($shipment->governorate)->toBe('GZ')->and($shipment->area)->toBe('الدقي')->and($shipment->next_poll_at)->not->toBeNull();

    // the label: Trik's own PDF (the fake courier prints none), and the printable page with the Arabic address
    $pdf = inboxAs($this->owner['headers'])->get("/v1/orders/{$order->id}/shipment/label")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-1.4')->toContain($tracking)->toContain('EGP 950.00')->toEndWith("%%EOF\n");
    $html = inboxAs($this->owner['headers'])->get("/v1/orders/{$order->id}/shipment/label?format=html")->assertOk();
    expect($html->getContent())->toContain('شارع التحرير')->toContain($tracking)->and($html->headers->get('Content-Security-Policy'))->toContain("default-src 'none'");

    $second = cpOrder($this->ws, 'CP-2');
    cpBook($this->owner['headers'], $second->id, ['account_id' => $account])->assertCreated();
    $both = inboxAs($this->owner['headers'])->postJson('/v1/couriers/labels', ['order_ids' => [$order->id, $second->id]])->assertOk();
    expect(substr_count((string) $both->getContent(), '/Type /Page '))->toBe(2);
    $unshipped = cpOrder($this->ws, 'CP-3');
    inboxAs($this->owner['headers'])->postJson('/v1/couriers/labels', ['order_ids' => [$order->id, $unshipped->id]])->assertUnprocessable()
        ->assertJsonPath('code', 'not-shipped')->assertJsonPath('order_ids', [$unshipped->id]);

    $other = ownerWithWorkspace('Other Store');
    inboxAs($other['headers'])->get("/v1/orders/{$order->id}/shipment/label")->assertNotFound();
    inboxAs($other['headers'])->getJson("/v1/orders/{$order->id}/courier-suggestion")->assertNotFound();
    inboxAs($other['headers'])->postJson('/v1/couriers/labels', ['order_ids' => [$order->id]])->assertUnprocessable()->assertJsonPath('code', 'not-shipped');
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->get("/v1/orders/{$order->id}/shipment/label")->assertForbidden();
});

it('logs an override of the suggested courier with its reason (#204)', function (): void {
    config(['trik.couriers.bosta.enabled' => true, 'trik.couriers.suggest_min_shipments' => 2]);
    Http::fake(['*/cities' => Http::response(['success' => true, 'data' => []]), '*/deliveries*' => Http::response(['success' => true, 'data' => ['trackingNumber' => '7788990011']])]);
    $fake = cpConnect($this->owner['headers'])->json('data.id');
    $bosta = inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'bosta'])->postJson('/v1/couriers/accounts', ['provider' => 'bosta', 'credentials' => ['api_key' => str_repeat('k', 20)]])->json('data.id');
    // history in Giza / Dokki: Bosta delivers 2 of 2, the fake courier 1 of 3
    inWs($this->ws, function () use ($fake, $bosta): void {
        foreach ([['bosta', $bosta, true], ['bosta', $bosta, true], ['fake', $fake, true], ['fake', $fake, false], ['fake', $fake, false]] as $i => [$provider, $acct, $delivered]) {
            $o = cpOrder($this->ws, "H-{$i}", OrderStatus::Confirmed);
            Shipment::query()->create(['order_id' => $o->id, 'account_id' => $acct, 'provider' => $provider, 'tracking_number' => "H{$i}", 'governorate' => 'GZ', 'area' => 'الدقي',
                'status' => $delivered ? 'delivered' : 'returned', 'delivered_at' => $delivered ? now() : null, 'returned_at' => $delivered ? null : now()]);
        }
    });
    $order = cpOrder($this->ws, 'OV-1');
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$order->id}/courier-suggestion")->assertOk()
        ->assertJsonPath('data.basis', 'area')->assertJsonPath('data.suggested.provider', 'bosta')
        ->assertJsonPath('data.candidates.0.provider', 'bosta')->assertJsonPath('data.candidates.0.delivery_rate', 1)
        ->assertJsonPath('data.candidates.1.refusal_rate', 0.6667);

    cpBook($this->owner['headers'], $order->id, ['account_id' => $fake, 'override_reason' => 'Bosta is late this week'])->assertCreated();
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$order->id}/courier-suggestion")->assertOk()
        ->assertJsonPath('data.decision.overridden', true)->assertJsonPath('data.decision.reason', 'Bosta is late this week');
    expect(inWs($this->ws, fn () => OrderEvent::query()->where('order_id', $order->id)->where('type', 'courier_suggestion_overridden')->count()))->toBe(1)
        ->and(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'couriers.suggestion_overridden')->count()))->toBe(1);
});

it('hands many orders to the courier at once, each with its result (#195)', function (): void {
    $account = cpConnect($this->owner['headers'])->json('data.id');
    $a = cpOrder($this->ws, 'HB-1');
    $b = cpOrder($this->ws, 'HB-2');
    $pending = cpOrder($this->ws, 'HB-3', null);
    $foreign = cpOrder(ownerWithWorkspace('Foreign')['workspace'], 'HB-4');

    $res = inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'h1'])->postJson('/v1/couriers/handoffs', ['order_ids' => [$a->id, $b->id, $pending->id, $foreign->id], 'account_id' => $account])
        ->assertStatus(202)->assertJsonPath('data.total', 4);
    $handoff = inboxAs($this->owner['headers'])->getJson('/v1/couriers/handoffs/'.$res->json('data.id'))->assertOk()
        ->assertJsonPath('data.status', 'done')->assertJsonPath('data.booked', 2)->assertJsonPath('data.failed', 2);
    $results = collect($handoff->json('data.results'))->keyBy('order_id');
    expect($results[$a->id]['status'])->toBe('booked')->and($results[$a->id]['tracking_number'])->toStartWith('FAKE')
        ->and($results[$pending->id])->toMatchArray(['status' => 'failed', 'error' => 'order-not-ready'])
        ->and($results[$foreign->id])->toMatchArray(['status' => 'failed', 'error' => 'not-found']);
    expect(inWs($this->ws, fn () => Order::query()->find($a->id)->tracking_number))->toBe($results[$a->id]['tracking_number']);

    // a courier that is down: each order fails with the courier's problem, the handoff still finishes
    inWs($this->ws, fn () => Account::query()->findOrFail($account)->forceFill(['credentials' => ['api_key' => 'fail-on-purpose']])->save());
    $c = cpOrder($this->ws, 'HB-5');
    $down = inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'h2'])->postJson('/v1/couriers/handoffs', ['order_ids' => [$c->id]])->assertStatus(202);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/handoffs/'.$down->json('data.id'))->assertOk()
        ->assertJsonPath('data.results.0.error', 'courier-unavailable')->assertJsonPath('data.status', 'done');

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs([...$agent['headers'], 'Idempotency-Key' => 'h3'])->postJson('/v1/couriers/handoffs', ['order_ids' => [$a->id]])->assertForbidden();
    $other = ownerWithWorkspace('Peeker');
    inboxAs($other['headers'])->getJson('/v1/couriers/handoffs/'.$res->json('data.id'))->assertNotFound();
    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'h4'])->postJson('/v1/couriers/handoffs', ['order_ids' => array_fill(0, 101, $a->id)])->assertUnprocessable();
});

it('takes tracking on the account\'s own webhook, signed with its secret, for its own workspace only (#202)', function (): void {
    $res = cpConnect($this->owner['headers']);
    [$account, $secret] = [$res->json('data.id'), $res->json('data.webhook_secret')];
    $order = cpOrder($this->ws, 'WH-1');
    $tracking = cpBook($this->owner['headers'], $order->id)->json('data.tracking_number');

    cpWebhook($account, 'wrong-secret', [cpEvent($tracking, 'PICKED_UP')])->assertStatus(401)->assertJsonPath('code', 'invalid-signature');
    cpWebhook($account, 'courier-secret', [cpEvent($tracking, 'PICKED_UP')])->assertStatus(401); // the installation's secret is not the account's
    cpWebhook((string) Str::uuid7(), $secret, [cpEvent($tracking, 'PICKED_UP')])->assertNotFound();
    cpWebhook($account, $secret, [cpEvent($tracking, 'PICKED_UP', 'p1'), cpEvent('FAKE-ELSEWHERE', 'DELIVERED')])->assertOk()->assertJson(['accepted' => 1, 'unknown' => 1]);
    expect(inWs($this->ws, fn () => Order::query()->find($order->id)->status))->toBe(OrderStatus::Shipped);

    // another workspace's account can't move this workspace's parcel, even with its own valid signature
    $other = ownerWithWorkspace('Other Courier Store');
    $theirs = cpConnect($other['headers']);
    cpWebhook($theirs->json('data.id'), $theirs->json('data.webhook_secret'), [cpEvent($tracking, 'DELIVERED')])->assertOk()->assertJson(['accepted' => 0, 'unknown' => 1]);
    expect(inWs($this->ws, fn () => Order::query()->find($order->id)->status))->toBe(OrderStatus::Shipped);

    cpWebhook($account, $secret, [cpEvent($tracking, 'DELIVERED', 'd1')])->assertOk();
    $shipment = inWs($this->ws, fn () => Shipment::query()->sole());
    expect($shipment->delivered_at)->not->toBeNull()->and($shipment->next_poll_at)->toBeNull()
        ->and(inWs($this->ws, fn () => Order::query()->find($order->id)->status))->toBe(OrderStatus::Delivered);

    // a disconnected account's URL stops answering
    inboxAs($this->owner['headers'])->deleteJson("/v1/couriers/accounts/{$account}")->assertNoContent();
    cpWebhook($account, $secret, [cpEvent($tracking, 'RETURNED_TO_SENDER')])->assertNotFound();
});

it('polls the courier when webhooks are late, and stops once the parcel arrived (#202)', function (): void {
    cpConnect($this->owner['headers']);
    $order = cpOrder($this->ws, 'PL-1');
    $tracking = cpBook($this->owner['headers'], $order->id)->json('data.tracking_number');
    $id = inWs($this->ws, fn () => Shipment::query()->sole()->id);
    FakeCourier::script($tracking, [cpEvent($tracking, 'PICKED_UP', 'poll-1'), cpEvent($tracking, 'OUT_FOR_DELIVERY', 'poll-2')]);

    inWs($this->ws, fn () => app(Shipments::class)->poll($id));
    inWs($this->ws, fn () => app(Shipments::class)->poll($id)); // the same events again: kept once
    $shipment = inWs($this->ws, fn () => Shipment::query()->sole());
    expect($shipment->status?->value)->toBe('out_for_delivery')->and($shipment->next_poll_at?->isFuture())->toBeTrue()
        ->and(inWs($this->ws, fn () => DB::table('couriers_shipment_events')->count()))->toBe(2);

    FakeCourier::script($tracking, [cpEvent($tracking, 'DELIVERED', 'poll-3')]);
    inWs($this->ws, fn () => app(Shipments::class)->poll($id));
    expect(inWs($this->ws, fn () => Shipment::query()->sole()->next_poll_at))->toBeNull()
        ->and(inWs($this->ws, fn () => Order::query()->find($order->id)->status))->toBe(OrderStatus::Delivered);
});

it('imports settlement sheets once, matches them to shipments, and feeds the scorecard (#202, #203)', function (): void {
    $account = cpConnect($this->owner['headers'])->json('data.id');
    $delivered = [];
    foreach (['ST-1', 'ST-2', 'ST-3'] as $i => $n) {
        $o = cpOrder($this->ws, $n, OrderStatus::Confirmed, $i === 2 ? Governorate::Cairo : Governorate::Giza, $i === 2 ? 'مدينة نصر' : 'الدقي');
        $delivered[] = cpBook($this->owner['headers'], $o->id)->json('data.tracking_number');
    }
    $secret = inboxAs($this->owner['headers'])->patchJson("/v1/couriers/accounts/{$account}", ['rotate_webhook_secret' => true])->json('data.webhook_secret');
    $this->travel(2)->days();
    cpWebhook($account, $secret, [cpEvent($delivered[0], 'DELIVERED'), cpEvent($delivered[2], 'DELIVERED'), cpEvent($delivered[1], 'REFUSED')])->assertOk();

    $day = fn (int $in): string => now('Africa/Cairo')->addDays($in)->format('Y-m-d'); // the shop's day: after 22:00 UTC it is already tomorrow there
    $csv = "tracking_number,cod_collected,fees,settled_on\n{$delivered[0]},950.00,45.5,{$day(3)}\n{$delivered[2]},\"1,250.50\",50,{$day(3)}\nNOT-OURS,10,1,{$day(0)}\n";
    $import = fn (string $content, string $key = 'i') => inboxAs($this->owner['headers'])->post('/v1/couriers/settlements', [
        'account_id' => $account, 'file' => UploadedFile::fake()->createWithContent('settlement.csv', $content),
    ], ['Accept' => 'application/json']);
    $first = $import($csv)->assertCreated()->assertJsonPath('data.lines', 3)->assertJsonPath('data.matched', 2)
        ->assertJsonPath('data.unmatched', ['NOT-OURS'])
        // the sheet's totals, as the courier paid them (the unmatched line included)
        ->assertJsonPath('data.cod_collected', 221050)->assertJsonPath('data.fees', 9650)->assertJsonPath('data.net', 221050 - 9650);
    $import($csv)->assertOk()->assertJsonPath('data.id', $first->json('data.id')); // once
    $import("tracking_number,cod_collected\nX,12.345\n")->assertUnprocessable()->assertJsonPath('code', 'invalid-settlement')->assertJsonPath('line', 2);
    $import("awb;cod\n")->assertUnprocessable()->assertJsonPath('code', 'invalid-settlement');
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/settlements')->assertOk()->assertJsonCount(1, 'data');

    $card = inboxAs($this->owner['headers'])->getJson('/v1/couriers/scorecard')->assertOk();
    $giza = collect($card->json('data'))->firstWhere('governorate', 'GZ');
    expect($giza)->toMatchArray(['provider' => 'fake', 'shipments' => 2, 'delivered' => 1, 'refused' => 1, 'delivery_rate' => 0.5, 'refusal_rate' => 0.5, 'cod_collected' => 95000])
        ->and($giza['avg_days_to_deliver'])->toEqualWithDelta(2.0, 0.05)
        ->and($giza['avg_settlement_days'])->toEqualWithDelta(3.0, 0.01);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/scorecard?group=area&governorate=C')->assertOk()
        ->assertJsonPath('data.0.area', 'مدينة نصر')->assertJsonPath('data.0.delivery_rate', 1);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/scorecard?from=2026-01-10&to=2025-01-01')->assertUnprocessable();

    // the courier's own reports (the fake courier has a settlements API)
    FakeCourier::scriptSettlement($account, 'FAKE-SET-9', now()->format('Y-m-d'), [['tracking_number' => $delivered[2], 'cod' => 125050, 'fees' => 5000]]);
    inboxAs($this->owner['headers'])->postJson("/v1/couriers/accounts/{$account}/settlements/sync", ['from' => now()->subDays(5)->format('Y-m-d'), 'to' => now()->format('Y-m-d')])
        ->assertOk()->assertJsonPath('meta.imported', 1)->assertJsonPath('data.0.source', 'api')->assertJsonPath('data.0.matched', 1);

    // permissions and isolation
    $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
    inboxAs($supervisor['headers'])->getJson('/v1/couriers/scorecard')->assertOk();
    inboxAs($supervisor['headers'])->getJson('/v1/couriers/settlements')->assertForbidden();
    $readOnly = teammate($this->ws, WorkspaceRole::ReadOnly);
    inboxAs($readOnly['headers'])->getJson('/v1/couriers/settlements')->assertOk();
    inboxAs($readOnly['headers'])->post('/v1/couriers/settlements', ['account_id' => $account, 'file' => UploadedFile::fake()->createWithContent('s.csv', $csv)], ['Accept' => 'application/json'])->assertForbidden();
    $other = ownerWithWorkspace('Other Settlements');
    inboxAs($other['headers'])->getJson('/v1/couriers/settlements/'.$first->json('data.id'))->assertNotFound();
    inboxAs($other['headers'])->post('/v1/couriers/settlements', ['account_id' => $account, 'file' => UploadedFile::fake()->createWithContent('s.csv', $csv)], ['Accept' => 'application/json'])->assertNotFound();
    inboxAs($other['headers'])->getJson('/v1/couriers/scorecard')->assertOk()->assertJsonCount(0, 'data');
});

it('reschedules and sends the address through the courier interface for an agent too (#196)', function (): void {
    cpConnect($this->owner['headers']);
    $order = cpOrder($this->ws, 'RS-1');
    inboxAs($this->owner['headers'])->postJson("/v1/orders/{$order->id}/shipment/reschedule", ['date' => now()->addDays(2)->format('Y-m-d')])->assertConflict()->assertJsonPath('code', 'not-shipped');
    $tracking = cpBook($this->owner['headers'], $order->id)->json('data.tracking_number');
    inboxAs($this->owner['headers'])->postJson("/v1/orders/{$order->id}/shipment/reschedule", ['date' => now()->addDays(2)->format('Y-m-d')])->assertOk();
    inboxAs($this->owner['headers'])->postJson("/v1/orders/{$order->id}/shipment/reschedule", ['date' => now()->subDay()->format('Y-m-d')])->assertUnprocessable();
    inboxAs($this->owner['headers'])->postJson("/v1/orders/{$order->id}/shipment/address")->assertOk();
    expect(array_column(FakeCourier::calls($tracking), 0))->toBe(['reschedule', 'address']);
    $other = ownerWithWorkspace('Other Reschedule');
    inboxAs($other['headers'])->postJson("/v1/orders/{$order->id}/shipment/reschedule", ['date' => now()->addDays(2)->format('Y-m-d')])->assertNotFound();
    inboxAs($other['headers'])->postJson("/v1/orders/{$order->id}/shipment/address")->assertNotFound();
});

it('keeps courier accounts and their webhooks working on a second shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2]);
    try {
        $owner = User::factory()->create();
        $ws = app(CreateWorkspace::class)->handle('Shard Two Couriers', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
        expect(shardOf($ws)->getName())->toBe('shard_2');
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws];
        $res = cpConnect($headers)->assertCreated();
        $order = cpOrder($ws, 'S2-1');
        $tracking = cpBook($headers, $order->id)->assertCreated()->json('data.tracking_number');
        cpWebhook($res->json('data.id'), $res->json('data.webhook_secret'), [cpEvent($tracking, 'DELIVERED')])->assertOk()->assertJson(['accepted' => 1]);
        expect(inWs($ws, fn () => Order::query()->find($order->id)->status))->toBe(OrderStatus::Delivered);
        inboxAs($headers)->getJson('/v1/couriers/scorecard')->assertOk()->assertJsonPath('data.0.delivered', 1);
    } finally {
        leaveSecondShard();
    }
})->skip(fn (): bool => ! secondShardIsConfigured(), 'needs the second shard (make replica-up, or CI)');

it('lists the couriers to book with for whoever books shipments, with nothing about the accounts', function (): void {
    config(['trik.couriers.bosta.enabled' => true]);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/providers')->assertOk()
        ->assertExactJson(['data' => [
            ['key' => 'fake', 'name' => 'Fake courier', 'enabled' => true, 'connected' => false],
            ['key' => 'bosta', 'name' => 'Bosta', 'enabled' => true, 'connected' => false],
        ]]);
    $secret = cpConnect($this->owner['headers'], 'provider-key-123')->assertCreated()->json('data.webhook_secret');
    $res = inboxAs($this->owner['headers'])->getJson('/v1/couriers/providers')->assertOk()
        ->assertJsonPath('data.0.connected', true)->assertJsonPath('data.1.connected', false);
    expect($res->getContent())->not->toContain('provider-key-123')->not->toContain($secret)->not->toContain('credentials')->not->toContain('account');

    // admins book: they may read it; supervisors, agents and read-only members don't book: they may not
    inboxAs(teammate($this->ws, WorkspaceRole::Admin)['headers'])->getJson('/v1/couriers/providers')->assertOk();
    foreach ([WorkspaceRole::Supervisor, WorkspaceRole::Agent, WorkspaceRole::ReadOnly, WorkspaceRole::Marketer] as $role) {
        inboxAs(teammate($this->ws, $role)['headers'])->getJson('/v1/couriers/providers')->assertForbidden();
    }

    // another workspace sees its own accounts only, and can't read this one's list with its header
    $other = ownerWithWorkspace('Other Store');
    inboxAs($other['headers'])->getJson('/v1/couriers/providers')->assertOk()->assertJsonPath('data.0.connected', false);
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->getJson('/v1/couriers/providers')->assertForbidden();

    // a System Lab workspace may only book with the fake courier
    Catalog::table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]);
    app()->forgetInstance(SandboxWorkspaces::class);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/providers')->assertOk()
        ->assertJsonPath('data.0.enabled', true)->assertJsonPath('data.1.enabled', false);

    // without the couriers flag (booking by courier key): still there; without orders: not
    config(['trik.features.couriers' => 'none']);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/providers')->assertOk();
    config(['trik.features.orders' => 'none']);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/providers')->assertNotFound();
});

it('counts the shop\'s own days in the scorecard, and never adds two currencies', function (): void {
    app(WorkspaceLocale::class)->update($this->ws, ['timezone' => 'Asia/Dubai', 'currency' => 'AED'], null);
    $h = $this->owner['headers'];
    $account = cpConnect($h)->json('data.id');
    $this->travelTo(CarbonImmutable::parse('2026-12-10 21:00', 'UTC')); // already the 11th in Dubai (UTC+4)
    $tracking = [];
    foreach (['SC-1', 'SC-2', 'SC-3'] as $n) {
        $order = cpOrder($this->ws, $n);
        $tracking[] = cpBook($h, $order->id)->json('data.tracking_number');
    }
    // delivered at 21:00 UTC on the 12th: the 13th in Dubai; settled on the 15th there, two days later
    inWs($this->ws, fn () => Shipment::query()->update(['status' => 'delivered', 'delivered_at' => '2026-12-12 21:00:00+00']));
    $import = fn (string $line, string $currency) => inboxAs($h)->post('/v1/couriers/settlements', ['account_id' => $account, 'currency' => $currency,
        'file' => UploadedFile::fake()->createWithContent('s.csv', "tracking_number,cod_collected,fees,settled_on\n{$line}\n")], ['Accept' => 'application/json'])->assertCreated();
    $import("{$tracking[0]},100.00,10,2026-12-15", 'AED');
    $import("{$tracking[1]},50.00,5,2026-12-15", 'AED');
    $import("{$tracking[2]},900.00,45,2026-12-15", 'EGP');

    $card = fn (string $q) => inboxAs($h)->getJson('/v1/couriers/scorecard?group=courier&'.$q)->assertOk();
    $card('from=2026-12-10&to=2026-12-10')->assertJsonPath('data', []);
    $card('from=2026-12-11&to=2026-12-11')->assertJsonPath('meta.timezone', 'Asia/Dubai')->assertJsonPath('meta.currency', 'AED')
        ->assertJsonPath('data.0.shipments', 3)->assertJsonPath('data.0.avg_settlement_days', 2)
        ->assertJsonPath('data.0.currency', 'AED')->assertJsonPath('data.0.cod_collected', 15000)->assertJsonPath('data.0.fees', 1500)
        ->assertJsonPath('data.0.other_currencies', [['currency' => 'EGP', 'cod_collected' => 90000, 'fees' => 4500]]);
    inboxAs($h)->getJson('/v1/couriers/scorecard?group=area&governorate=GZ&from=2026-12-11&to=2026-12-11')->assertOk()->assertJsonPath('data.0.cod_collected', 15000);
});

it('refuses a shipping template in a language it isn\'t approved in, and leaves saved settings alone', function (): void {
    $fake = app(FakeWhatsApp::class);
    $fake->templates['shipped'] = new Template('shipped', 'en', 'APPROVED', 'UTILITY', []);
    $number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-TL', ['api_key' => 'k']))->id;
    $put = fn (array $body) => inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', $body);

    // no list read yet: Trik doesn't know, and saving never asks the provider
    $fake->templatesFailure = new ProviderRequestFailed('must not be asked', retryable: true);
    $put(['updates' => ['returned' => ['template_name' => 'shipped']]])->assertOk();
    $put(['updates' => ['returned' => ['template_name' => null]]])->assertOk();
    $fake->templatesFailure = null;
    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/numbers/{$number}/templates")->assertOk(); // the screen's picker
    $fake->templatesFailure = new ProviderRequestFailed('must not be asked', retryable: true);

    $put(['updates' => ['picked_up' => ['template_name' => 'shipped']]])->assertUnprocessable()->assertJsonPath('code', 'template-language-not-approved')
        ->assertJsonPath('templates.0', ['field' => 'updates.picked_up.template_name', 'name' => 'shipped', 'language' => 'ar', 'approved_languages' => ['en']])
        ->assertJsonStructure(['errors' => ['updates.picked_up.template_name']]);
    $put(['language' => 'en', 'updates' => ['picked_up' => ['template_name' => 'shipped']]])->assertOk();
    $put(['review' => ['template_name' => 'nobody_knows']])->assertOk(); // nothing is known about it
    $put(['language' => 'ar'])->assertUnprocessable();

    // saved before the check: the rest of the form still saves
    inWs($this->ws, fn () => CouriersSettings::query()->update(['language' => 'ar']));
    $put(['language' => 'ar', 'updates' => ['picked_up' => ['template_name' => 'shipped']], 'review' => ['enabled' => true]])->assertOk()->assertJsonPath('data.review.enabled', true);

    // the list is old: not known any more
    $this->travel(10)->minutes();
    $put(['rescue' => ['template_name' => 'shipped']])->assertOk();
});

it('counts a day that starts at 01:00 once, and reads a settlement in a three-digit currency', function (): void {
    $h = $this->owner['headers'];
    $account = cpConnect($h)->json('data.id');
    $tracking = [];
    // Cairo's 24 April 2026 is 23 April 22:00 to 24 April 21:00 UTC
    foreach (['2026-04-23 21:59:59', '2026-04-23 22:00:00', '2026-04-24 20:59:59', '2026-04-24 21:30:00'] as $i => $at) {
        $tracking[] = cpBook($h, cpOrder($this->ws, "DS-{$i}")->id)->json('data.tracking_number');
        inWs($this->ws, fn () => Shipment::query()->where('tracking_number', end($tracking))->update(['created_at' => $at.'+00']));
    }
    $card = fn (string $day): array => inboxAs($h)->getJson("/v1/couriers/scorecard?group=courier&from={$day}&to={$day}")->assertOk()->json('data');
    foreach (['2026-04-23' => 1, '2026-04-24' => 2, '2026-04-25' => 1] as $day => $shipments) {
        $sql = (int) inWs($this->ws, fn () => DB::table('couriers_shipments')->whereRaw("(created_at at time zone 'Africa/Cairo')::date = ?", [$day])->count());
        expect($card($day)[0]['shipments'])->toBe($shipments)->toBe($sql);
    }

    $file = fn (string $line) => inboxAs($h)->post('/v1/couriers/settlements', ['account_id' => $account, 'currency' => 'KWD',
        'file' => UploadedFile::fake()->createWithContent('s.csv', "tracking_number,cod_collected,fees,settled_on\n{$line}\n")], ['Accept' => 'application/json']);
    $file("{$tracking[1]},12.250,1.5,2026-05-01")->assertCreated();
    $file("{$tracking[2]},1.2505,0,2026-05-01")->assertUnprocessable();
    expect($card('2026-04-24')[0]['other_currencies'])->toBe([['currency' => 'KWD', 'cod_collected' => 12250, 'fees' => 1500]]);
});

it('reads a settlement sheet in the workspace\'s currency when none is said', function (): void {
    app(WorkspaceLocale::class)->update($this->ws, ['currency' => 'KWD'], null);
    $account = cpConnect($this->owner['headers'])->json('data.id');
    $import = fn (array $more, string $csv) => inboxAs($this->owner['headers'])->post('/v1/couriers/settlements', [
        'account_id' => $account, 'file' => UploadedFile::fake()->createWithContent('s.csv', $csv), ...$more,
    ], ['Accept' => 'application/json'])->assertCreated();

    $import([], "tracking_number,cod_collected,fees\nA-1,12.345,0.750\n")
        ->assertJsonPath('data.currency', 'KWD')->assertJsonPath('data.cod_collected', 12_345)->assertJsonPath('data.fees', 750);
    $import(['currency' => 'EGP'], "tracking_number,cod_collected,fees\nA-2,950.00,45.5\n")
        ->assertJsonPath('data.currency', 'EGP')->assertJsonPath('data.cod_collected', 95_000);
});
