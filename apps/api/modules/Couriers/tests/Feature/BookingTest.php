<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Couriers\Infrastructure\Models\Account;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Couriers\Infrastructure\Providers\FakeCourier;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../CouriersHelpers.php';

/*
 * Booking calls the courier outside the database transaction (code review): claim (`booking`) → commit → the courier →
 * record (`booked` / `failed`), with an idempotency key kept across retries so a retry never books the parcel twice.
 */
beforeEach(function (): void {
    config(['trik.couriers.fake.enabled' => true, 'trik.couriers.fake.secret' => 'courier-secret', 'trik.features.couriers' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Booking Store');
    $this->ws = $this->owner['workspace'];
});

it('calls the courier outside the transaction and sends the same idempotency key when the booking is retried', function (): void {
    config(['trik.couriers.bosta.enabled' => true, 'trik.couriers.bosta.base_url' => 'https://bosta.test/api/v2']);
    Http::preventStrayRequests();
    $levels = [];
    $level = function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    };
    $bookings = Http::sequence()
        ->pushFailedConnection() // a timeout: the courier may or may not have booked it
        ->push(['success' => true, 'data' => ['trackingNumber' => '7234567890']]);
    Http::fake([
        'bosta.test/api/v2/cities' => Http::response(['success' => true, 'data' => []]),
        'bosta.test/api/v2/deliveries?apiVersion=1' => function (Request $r) use ($level, $bookings) {
            $level();

            return $bookings($r);
        },
        'bosta.test/api/v2/deliveries/mass-awb*' => function () use ($level) {
            $level();

            return Http::response(['success' => true, 'data' => base64_encode('%PDF-1.4 bosta label')]);
        },
    ]);
    $account = inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'acct-bosta'])->postJson('/v1/couriers/accounts', ['provider' => 'bosta', 'credentials' => ['api_key' => 'bosta-key-0123456789']])
        ->assertCreated()->json('data.id');
    $order = cpOrder($this->ws, 'BK-1');

    // 1. the courier doesn't answer: the claim is kept as failed, nothing on the order
    cpBook($this->owner['headers'], $order->id, ['account_id' => $account])->assertStatus(502)->assertJsonPath('code', 'courier-unavailable');
    $failed = inWs($this->ws, fn () => Shipment::query()->sole());
    expect($failed->booking_state)->toBe('failed')->and($failed->booking_error)->toBe('courier-unavailable')->and($failed->booking_key)->not->toBeNull()
        ->and(inWs($this->ws, fn () => Order::query()->find($order->id)->tracking_number))->toBeNull()
        ->and(inWs($this->ws, fn () => Account::query()->find($account)->last_error))->not->toBeNull();
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$order->id}/shipment")->assertOk()
        ->assertJsonPath('data.shipment.booking_state', 'failed')->assertJsonPath('data.shipment.tracking_number', null);
    inboxAs($this->owner['headers'])->postJson("/v1/orders/{$order->id}/shipment/reschedule", ['date' => now()->addDays(2)->format('Y-m-d')])
        ->assertConflict()->assertJsonPath('code', 'not-shipped');
    inboxAs($this->owner['headers'])->get("/v1/orders/{$order->id}/shipment/label", ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('code', 'not-shipped');

    // 2. the retry: the same shipment, the same key; booked and recorded
    cpBook($this->owner['headers'], $order->id, ['account_id' => $account])->assertCreated()
        ->assertJsonPath('data.booking_state', 'booked')->assertJsonPath('data.tracking_number', '7234567890')->assertJsonPath('data.id', $failed->id);
    $keys = collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $r): bool => str_contains($r->url(), '/deliveries?apiVersion=1'))
        ->map(fn (Request $r): string => $r->header('Idempotency-Key')[0] ?? '')->values()->all();
    expect($keys)->toBe([$failed->booking_key, $failed->booking_key])
        ->and(inWs($this->ws, fn () => Order::query()->find($order->id)->tracking_number))->toBe('7234567890');

    // a third request: the booked shipment, the courier not called again
    cpBook($this->owner['headers'], $order->id, ['account_id' => $account])->assertOk()->assertJsonPath('data.tracking_number', '7234567890');
    expect(collect(Http::recorded())->filter(fn (array $p): bool => str_contains($p[0]->url(), '/deliveries?apiVersion=1')))->toHaveCount(2);

    // no transaction was open while the courier booked: the same level as a call made outside any (the label)
    inboxAs($this->owner['headers'])->get("/v1/orders/{$order->id}/shipment/label")->assertOk();
    expect($levels)->toHaveCount(3)->and(array_unique($levels))->toHaveCount(1);
});

it('does not book twice: a claim in flight answers 409, a stale one is taken over with its key', function (): void {
    $account = cpConnect($this->owner['headers'])->json('data.id');
    $order = cpOrder($this->ws, 'BK-2');
    inWs($this->ws, fn () => Account::query()->findOrFail($account)->forceFill(['credentials' => ['api_key' => 'fail-on-purpose']])->save());
    cpBook($this->owner['headers'], $order->id)->assertStatus(502);
    $shipment = inWs($this->ws, fn () => Shipment::query()->sole());
    $key = (string) $shipment->booking_key;

    // a booking in flight (another request, a handoff job): 409, nothing sent to the courier
    inWs($this->ws, fn () => $shipment->forceFill(['booking_state' => 'booking', 'booking_started_at' => now()->subSeconds(10)])->save());
    inWs($this->ws, fn () => Account::query()->findOrFail($account)->forceFill(['credentials' => ['api_key' => 'fake-key-123']])->save());
    cpBook($this->owner['headers'], $order->id)->assertConflict()->assertJsonPath('code', 'shipment-booking');

    // the process that claimed it died: after two minutes the claim is taken over, with the same key
    inWs($this->ws, fn () => $shipment->forceFill(['booking_started_at' => now()->subMinutes(3)])->save());
    $tracking = 'FAKE'.FakeCourier::numberFor($key);
    cpBook($this->owner['headers'], $order->id)->assertCreated()->assertJsonPath('data.tracking_number', $tracking);
    cpBook($this->owner['headers'], $order->id)->assertOk()->assertJsonPath('data.tracking_number', $tracking);
    expect(FakeCourier::bookings($tracking))->toBe(1)
        ->and(inWs($this->ws, fn () => Shipment::query()->count()))->toBe(1)
        ->and(inWs($this->ws, fn () => Shipment::query()->sole()->booking_key))->toBe($key);

    // another workspace can't book (nor see) this order; an agent can't book
    $other = ownerWithWorkspace('Other Store');
    cpBook($other['headers'], $order->id, ['provider' => 'fake'])->assertNotFound();
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    cpBook($agent['headers'], $order->id)->assertForbidden();
});

it('leaves a failed or pending booking out of the scorecard and the labels', function (): void {
    $account = cpConnect($this->owner['headers'])->json('data.id');
    $order = cpOrder($this->ws, 'BK-3');
    inWs($this->ws, fn () => Account::query()->findOrFail($account)->forceFill(['credentials' => ['api_key' => 'fail-on-purpose']])->save());
    cpBook($this->owner['headers'], $order->id)->assertStatus(502);

    inboxAs($this->owner['headers'])->getJson('/v1/couriers/scorecard?from='.now()->subDay()->format('Y-m-d').'&to='.now()->addDay()->format('Y-m-d'))
        ->assertOk()->assertJsonCount(0, 'data');
    inboxAs($this->owner['headers'])->postJson('/v1/couriers/labels', ['order_ids' => [$order->id]])->assertUnprocessable()->assertJsonPath('code', 'not-shipped');
});

it('counts the delivery days from the booking that went through, not from a failed one before it', function (): void {
    $account = cpConnect($this->owner['headers']);
    $order = cpOrder($this->ws, 'BK-4');
    inWs($this->ws, fn () => Account::query()->findOrFail($account->json('data.id'))->forceFill(['credentials' => ['api_key' => 'fail-on-purpose']])->save());
    cpBook($this->owner['headers'], $order->id)->assertStatus(502);

    // three days later the courier answers, and delivers the day after
    $this->travel(3)->days();
    inWs($this->ws, fn () => Account::query()->findOrFail($account->json('data.id'))->forceFill(['credentials' => ['api_key' => 'fake-key-123']])->save());
    $tracking = cpBook($this->owner['headers'], $order->id)->assertCreated()->json('data.tracking_number');
    $this->travel(1)->days();
    cpWebhook($account->json('data.id'), $account->json('data.webhook_secret'), [cpEvent($tracking, 'DELIVERED')])->assertOk();

    $days = inWs($this->ws, fn () => DB::table('couriers_shipments')->where('order_id', $order->id)
        ->selectRaw('extract(epoch from delivered_at - created_at) / 86400.0 as days')->value('days'));
    expect((float) $days)->toBeGreaterThan(0.9)->toBeLessThan(1.1);
});
