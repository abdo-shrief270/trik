<?php

declare(strict_types=1);

use App\Support\Privacy\DataSubject;
use App\Support\Realtime\Realtime;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Couriers\Application\CouriersPersonalData;
use Modules\Couriers\Application\Shipments;
use Modules\Couriers\Infrastructure\Models\ReturnRequest;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../CouriersHelpers.php';

beforeEach(function (): void {
    config(['trik.couriers.fake.enabled' => true, 'trik.features.couriers' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->owner = ownerWithWorkspace('Returns Store');
    $this->ws = $this->owner['workspace'];
});

/** A small real PNG (the photo check reads the bytes, not the name). */
function pngUpload(string $name = 'p.png'): UploadedFile
{
    $img = imagecreatetruecolor(4, 4);
    ob_start();
    imagepng($img);

    return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
}

it('takes a return from request to refund, with photos, a courier pickup and its tracking (#197)', function (): void {
    $res = cpConnect($this->owner['headers']);
    [$account, $secret] = [$res->json('data.id'), $res->json('data.webhook_secret')];
    $order = cpOrder($this->ws, 'RT-1');
    $tracking = cpBook($this->owner['headers'], $order->id)->json('data.tracking_number');
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $ask = fn (array $headers, array $data) => inboxAs($headers)->post("/v1/orders/{$order->id}/returns", $data, ['Accept' => 'application/json']);

    $ask($agent['headers'], ['kind' => 'return', 'reason_code' => 'damaged'])->assertConflict()->assertJsonPath('code', 'order-not-delivered');
    cpWebhook($account, $secret, [cpEvent($tracking, 'DELIVERED')])->assertOk();

    // the photo check reads the bytes: a text file named .jpg is refused
    $ask($agent['headers'], ['kind' => 'return', 'reason_code' => 'damaged', 'photos' => [UploadedFile::fake()->createWithContent('x.jpg', 'not an image')]])->assertUnprocessable();
    $ask($agent['headers'], ['kind' => 'return', 'reason_code' => 'damaged', 'items' => [['title' => 'فستان', 'quantity' => 3]]])->assertUnprocessable();
    $ask($agent['headers'], ['kind' => 'return', 'reason_code' => 'nope'])->assertUnprocessable();
    $created = $ask($agent['headers'], ['kind' => 'return', 'reason_code' => 'damaged', 'reason' => 'الفستان مقطوع', 'items' => [['title' => 'فستان', 'quantity' => 1]], 'photos' => [pngUpload()]])
        ->assertCreated()->assertJsonPath('data.status', 'requested')->assertJsonPath('data.items', [['title' => 'فستان', 'quantity' => 1]])->assertJsonCount(1, 'data.photos');
    $id = $created->json('data.id');
    $ask($agent['headers'], ['kind' => 'exchange', 'reason_code' => 'size'])->assertConflict()->assertJsonPath('code', 'return-open');
    expect(collect($this->realtime->sent)->where('data.type', 'return.updated')->where('data.status', 'requested'))->not->toBeEmpty();

    $photo = inboxAs($this->owner['headers'])->get("/v1/returns/{$id}/photos/1")->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($photo->headers->get('Cache-Control'))->toContain('private');
    inboxAs($this->owner['headers'])->get("/v1/returns/{$id}/photos/2")->assertNotFound();

    // an agent requests; only managers decide
    inboxAs($agent['headers'])->postJson("/v1/returns/{$id}/approve")->assertForbidden();
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$id}/receive")->assertConflict()->assertJsonPath('code', 'return-transition');
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$id}/pickup")->assertConflict()->assertJsonPath('code', 'return-not-approved');
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$id}/approve", ['note' => 'ok'])->assertOk()->assertJsonPath('data.status', 'approved');
    $pickup = inboxAs($this->owner['headers'])->postJson("/v1/returns/{$id}/pickup")->assertOk()->assertJsonPath('data.status', 'pickup_booked')
        ->assertJsonPath('data.pickup.kind', 'return')->json('data.pickup.tracking_number');
    expect($pickup)->toStartWith('FAKR');

    // the pickup's own tracking moves the return; the order stays delivered
    cpWebhook($account, $secret, [cpEvent($pickup, 'PICKED_UP')])->assertOk();
    inboxAs($this->owner['headers'])->getJson("/v1/returns/{$id}")->assertOk()->assertJsonPath('data.status', 'picked_up');
    cpWebhook($account, $secret, [cpEvent($pickup, 'DELIVERED')])->assertOk(); // delivered back to the seller
    inboxAs($this->owner['headers'])->getJson("/v1/returns/{$id}")->assertOk()->assertJsonPath('data.status', 'received');
    expect(inWs($this->ws, fn () => Order::query()->find($order->id)->status))->toBe(OrderStatus::Delivered)
        ->and(inWs($this->ws, fn () => Shipment::query()->where('kind', 'delivery')->sole()->tracking_number))->toBe($tracking);

    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$id}/resolve", ['resolution' => 'refunded', 'refund_amount' => 999999, 'refund_method' => 'wallet'])->assertUnprocessable();
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$id}/resolve", ['resolution' => 'refunded', 'refund_amount' => 45000, 'refund_method' => 'wallet', 'refund_reference' => 'VF-123'])
        ->assertOk()->assertJsonPath('data.status', 'refunded')->assertJsonPath('data.refund', ['amount' => 45000, 'method' => 'wallet', 'reference' => 'VF-123']);
    inboxAs($this->owner['headers'])->getJson('/v1/returns?status=refunded')->assertOk()->assertJsonCount(1, 'data');
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$order->id}/returns")->assertOk()->assertJsonPath('data.0.id', $id);

    // another workspace sees none of it
    $other = ownerWithWorkspace('Other Returns');
    inboxAs($other['headers'])->getJson("/v1/returns/{$id}")->assertNotFound();
    inboxAs($other['headers'])->get("/v1/returns/{$id}/photos/1")->assertNotFound();
    inboxAs($other['headers'])->postJson("/v1/returns/{$id}/cancel")->assertNotFound();
    inboxAs($other['headers'])->post("/v1/orders/{$order->id}/returns", ['kind' => 'return', 'reason_code' => 'damaged'], ['Accept' => 'application/json'])->assertNotFound();
    inboxAs($other['headers'])->getJson('/v1/returns')->assertOk()->assertJsonCount(0, 'data');
    config(['trik.features.couriers' => 'none']);
    inboxAs($this->owner['headers'])->getJson('/v1/returns')->assertNotFound();
});

it('rejects with a reason, cancels, and exchanges for another order of the workspace (#197)', function (): void {
    $order = cpOrder($this->ws, 'RT-2', OrderStatus::Delivered);
    $first = inboxAs($this->owner['headers'])->postJson("/v1/orders/{$order->id}/returns", ['kind' => 'return', 'reason_code' => 'changed_mind'])->assertCreated()->json('data.id');
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$first}/reject")->assertUnprocessable();
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$first}/reject", ['note' => 'بعد 14 يوم'])->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.decision_note', 'بعد 14 يوم');

    $second = inboxAs($this->owner['headers'])->postJson("/v1/orders/{$order->id}/returns", ['kind' => 'exchange', 'reason_code' => 'size'])->assertCreated()->json('data.id');
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$second}/approve")->assertOk();
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$second}/receive")->assertOk()->assertJsonPath('data.status', 'received');
    $foreign = cpOrder(ownerWithWorkspace('Foreign')['workspace'], 'RT-F');
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$second}/resolve", ['resolution' => 'exchanged', 'exchange_order_id' => $foreign->id])->assertUnprocessable();
    $swap = cpOrder($this->ws, 'RT-2X');
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$second}/resolve", ['resolution' => 'exchanged', 'exchange_order_id' => $swap->id])->assertOk()
        ->assertJsonPath('data.status', 'exchanged')->assertJsonPath('data.exchange_order_id', $swap->id);

    $third = inboxAs($this->owner['headers'])->postJson("/v1/orders/{$order->id}/returns", ['kind' => 'return', 'reason_code' => 'other'])->assertCreated()->json('data.id');
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$third}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$third}/approve")->assertConflict();
});

it('talks to Bosta as its public API describes (HTTP fakes only: untested against the live API)', function (): void {
    config(['trik.couriers.bosta.enabled' => true, 'trik.couriers.bosta.base_url' => 'https://bosta.test/api/v2']);
    Http::preventStrayRequests();
    Http::fake([
        'bosta.test/api/v2/cities' => Http::response(['success' => true, 'data' => []]),
        'bosta.test/api/v2/deliveries?apiVersion=1' => Http::response(['success' => true, 'data' => ['_id' => 'x', 'trackingNumber' => 7234567890]]),
        'bosta.test/api/v2/deliveries/mass-awb*' => Http::response(['success' => true, 'data' => base64_encode('%PDF-1.4 bosta label')]),
        'bosta.test/api/v2/deliveries/business/7234567890' => Http::sequence()
            ->push(['success' => true, 'data' => ['trackingNumber' => '7234567890', 'state' => ['code' => 41], 'updatedAt' => '2026-12-15T10:00:00Z']])
            ->push(['success' => true]),
    ]);
    $res = inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'b1'])->postJson('/v1/couriers/accounts', ['provider' => 'bosta', 'credentials' => ['api_key' => 'bosta-key-0123456789', 'business_location_id' => 'LOC1']])
        ->assertCreated();
    [$account, $secret] = [$res->json('data.id'), $res->json('data.webhook_secret')];
    $order = cpOrder($this->ws, 'BO-1');
    cpBook($this->owner['headers'], $order->id, ['account_id' => $account])->assertCreated()->assertJsonPath('data.tracking_number', '7234567890')
        ->assertJsonPath('data.provider', 'bosta');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://bosta.test/api/v2/deliveries?apiVersion=1'
        && $r->hasHeader('Authorization', 'bosta-key-0123456789')
        && $r['type'] === 10 && $r['cod'] == 950 && $r['businessReference'] === '#BO-1' && $r['businessLocationId'] === 'LOC1'
        && $r['dropOffAddress']['city'] === 'Giza' && $r['receiver']['firstName'] === 'Mona');

    $pdf = inboxAs($this->owner['headers'])->get("/v1/orders/{$order->id}/shipment/label")->assertOk();
    expect($pdf->getContent())->toBe('%PDF-1.4 bosta label');

    // webhooks carry the Authorization the seller set in Bosta's dashboard: the account's secret
    $hook = fn (array $body, ?string $auth) => test()->flushHeaders()->call('POST', "/webhooks/couriers/bosta/{$account}", [], [], [],
        array_filter(['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => $auth]), (string) json_encode($body));
    $hook(['trackingNumber' => '7234567890', 'state' => 41], null)->assertStatus(401);
    $hook(['trackingNumber' => '7234567890', 'state' => 41], 'wrong')->assertStatus(401);
    $hook(['trackingNumber' => '7234567890', 'state' => 'x'], $secret)->assertUnprocessable();
    $hook(['trackingNumber' => 7234567890, 'state' => 21, 'timeStamp' => now()->getTimestampMs()], 'Bearer '.$secret)->assertOk()->assertJson(['accepted' => 1]);
    expect(inWs($this->ws, fn () => Order::query()->find($order->id)->status))->toBe(OrderStatus::Shipped);

    // polling reads the current state
    inWs($this->ws, fn () => app(Shipments::class)->poll(Shipment::query()->sole()->id));
    expect(inWs($this->ws, fn () => Shipment::query()->sole()->status?->value))->toBe('out_for_delivery');
    // reschedule is a PATCH
    inboxAs($this->owner['headers'])->postJson("/v1/orders/{$order->id}/shipment/reschedule", ['date' => now()->addDays(2)->format('Y-m-d')])->assertOk();
    Http::assertSent(fn (Request $r): bool => $r->method() === 'PATCH' && $r['scheduledDate'] === now()->addDays(2)->format('Y-m-d'));
    // settlements: none through Bosta's API
    inboxAs($this->owner['headers'])->postJson("/v1/couriers/accounts/{$account}/settlements/sync", ['from' => now()->subDay()->format('Y-m-d'), 'to' => now()->format('Y-m-d')])
        ->assertConflict()->assertJsonPath('code', 'courier-unsupported');

    // switched off: the account's webhook stops, and nothing calls Bosta
    config(['trik.couriers.bosta.enabled' => false]);
    $hook(['trackingNumber' => '7234567890', 'state' => 45], $secret)->assertNotFound();
});

it('refuses Bosta credentials Bosta refuses, and reports Bosta being down', function (): void {
    config(['trik.couriers.bosta.enabled' => true, 'trik.couriers.bosta.base_url' => 'https://bosta.test/api/v2']);
    Http::preventStrayRequests();
    Http::fake(['bosta.test/api/v2/cities' => Http::sequence()->push(['message' => 'Unauthorized'], 401)->pushFailedConnection()]);
    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'b1'])->postJson('/v1/couriers/accounts', ['provider' => 'bosta', 'credentials' => ['api_key' => 'bosta-key-0123456789']])
        ->assertUnprocessable()->assertJsonPath('code', 'invalid-credentials');
    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'b2'])->postJson('/v1/couriers/accounts', ['provider' => 'bosta', 'credentials' => ['api_key' => 'bosta-key-0123456789']])
        ->assertStatus(502)->assertJsonPath('code', 'courier-unavailable');
});

it('refuses a courier label that is not a PDF (502 label-invalid), and never stores it', function (): void {
    config(['trik.couriers.bosta.enabled' => true, 'trik.couriers.bosta.base_url' => 'https://bosta.test/api/v2']);
    Http::preventStrayRequests();
    Http::fake([
        'bosta.test/api/v2/cities' => Http::response(['success' => true, 'data' => []]),
        'bosta.test/api/v2/deliveries?apiVersion=1' => Http::sequence()
            ->push(['success' => true, 'data' => ['trackingNumber' => '7000000001']])
            ->push(['success' => true, 'data' => ['trackingNumber' => '7000000002']]),
        'bosta.test/api/v2/deliveries/mass-awb*' => Http::sequence()
            ->push(['success' => true, 'data' => base64_encode('<html><script>alert(1)</script></html>')])
            ->push(['success' => true, 'data' => base64_encode('%PDF-1.7 the real label')])
            ->push(['success' => true, 'data' => base64_encode('%PDF bad header')]),
    ]);
    $account = inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'b-label'])->postJson('/v1/couriers/accounts', ['provider' => 'bosta', 'credentials' => ['api_key' => 'bosta-key-0123456789']])
        ->assertCreated()->json('data.id');
    $order = cpOrder($this->ws, 'LB-1');
    cpBook($this->owner['headers'], $order->id, ['account_id' => $account])->assertCreated();

    inboxAs($this->owner['headers'])->get("/v1/orders/{$order->id}/shipment/label", ['Accept' => 'application/json'])
        ->assertStatus(502)->assertJsonPath('code', 'label-invalid')->assertHeader('Content-Type', 'application/problem+json');
    expect(inWs($this->ws, fn () => Shipment::query()->sole()->label_path))->toBeNull();

    // the courier's next answer is a PDF: served, and kept (not fetched again)
    $pdf = inboxAs($this->owner['headers'])->get("/v1/orders/{$order->id}/shipment/label")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toBe('%PDF-1.7 the real label');
    inboxAs($this->owner['headers'])->get("/v1/orders/{$order->id}/shipment/label")->assertOk();
    expect(collect(Http::recorded())->filter(fn (array $p): bool => str_contains($p[0]->url(), 'mass-awb')))->toHaveCount(2);

    // "%PDF" without the dash is not a PDF header either (bulk labels)
    $second = cpOrder($this->ws, 'LB-2');
    cpBook($this->owner['headers'], $second->id, ['account_id' => $account])->assertCreated();
    inboxAs($this->owner['headers'])->postJson('/v1/couriers/labels', ['order_ids' => [$order->id, $second->id]])->assertStatus(502)->assertJsonPath('code', 'label-invalid');

    // another workspace's order: 404, the courier not asked
    $other = ownerWithWorkspace('Other Store');
    inboxAs($other['headers'])->get("/v1/orders/{$order->id}/shipment/label", ['Accept' => 'application/json'])->assertNotFound();
    expect(collect(Http::recorded())->filter(fn (array $p): bool => str_contains($p[0]->url(), 'mass-awb')))->toHaveCount(3);
});

it('exports a customer\'s returns and erases their photos (the files too) and notes, in this workspace only (privacy)', function (): void {
    Storage::fake((string) config('trik.couriers.disk', 'local'));
    $disk = Storage::disk((string) config('trik.couriers.disk', 'local'));
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $order = cpOrder($this->ws, 'PR-1', OrderStatus::Delivered);
    $id = inboxAs($agent['headers'])->post("/v1/orders/{$order->id}/returns", ['kind' => 'return', 'reason_code' => 'damaged', 'reason' => 'Mona says the box was crushed',
        'photos' => [pngUpload(), pngUpload('b.png')]], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    inboxAs($this->owner['headers'])->postJson("/v1/returns/{$id}/approve", ['note' => 'Called Mona at home'])->assertOk();
    $paths = array_column(inWs($this->ws, fn () => ReturnRequest::query()->findOrFail($id)->photos), 'path');
    expect($paths)->toHaveCount(2);
    foreach ($paths as $path) {
        $disk->assertExists($path);
    }

    // the same customer (phone) in another workspace: their return there is that seller's, untouched
    $other = ownerWithWorkspace('Other Store');
    $otherOrder = cpOrder($other['workspace'], 'PR-2', OrderStatus::Delivered);
    $otherId = inboxAs($other['headers'])->post("/v1/orders/{$otherOrder->id}/returns", ['kind' => 'exchange', 'reason_code' => 'size', 'reason' => 'too small',
        'photos' => [pngUpload()]], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $otherPath = inWs($other['workspace'], fn () => ReturnRequest::query()->findOrFail($otherId)->photos[0]['path']);

    $phone = inWs($this->ws, fn () => ReturnRequest::query()->findOrFail($id)->customer_phone);
    expect($phone)->toBe(inWs($this->ws, fn () => Order::query()->findOrFail($order->id)->customer_phone))->not->toBe('');
    $export = inWs($this->ws, fn () => app(CouriersPersonalData::class)->export(new DataSubject(phones: [$phone])));
    expect($export['returns'])->toHaveCount(1)->and($export['returns'][0])->toMatchArray([
        'kind' => 'return', 'reason' => 'Mona says the box was crushed', 'photos' => 2, 'decision_note' => 'Called Mona at home',
    ]);

    // the request rolls back (a later source failed): the photos stay with their return
    try {
        inWs($this->ws, fn () => DB::transaction(function () use ($phone): void {
            app(CouriersPersonalData::class)->redact(new DataSubject(phones: [$phone]));

            throw new RuntimeException('a later source failed');
        }));
    } catch (RuntimeException) {
    }
    expect(inWs($this->ws, fn () => ReturnRequest::query()->findOrFail($id)->photos))->toHaveCount(2);
    foreach ($paths as $path) {
        $disk->assertExists($path);
    }

    // a return the previous release recorded without the phone is found through its order
    inWs($this->ws, fn () => ReturnRequest::query()->whereKey($id)->update(['customer_phone' => null]));
    expect(inWs($this->ws, fn () => app(CouriersPersonalData::class)->redact(new DataSubject(phones: [$phone]))))->toBe(1);

    $erased = inWs($this->ws, fn () => ReturnRequest::query()->findOrFail($id));
    expect($erased->photos)->toBe([])->and($erased->reason)->toBeNull()->and($erased->decision_note)->toBeNull()->and($erased->customer_phone)->toBe('')
        ->and($erased->status->value)->toBe('approved')->and($erased->items)->not->toBe([]); // the seller's books stay
    foreach ($paths as $path) {
        $disk->assertMissing($path);
    }
    inboxAs($this->owner['headers'])->get("/v1/returns/{$id}/photos/1")->assertNotFound();
    expect(inWs($this->ws, fn () => app(CouriersPersonalData::class)->export(new DataSubject(phones: [$phone])))['returns'])->toBe([]);

    $kept = inWs($other['workspace'], fn () => ReturnRequest::query()->findOrFail($otherId));
    expect($kept->reason)->toBe('too small')->and($kept->photos)->toHaveCount(1);
    $disk->assertExists($otherPath);
});
