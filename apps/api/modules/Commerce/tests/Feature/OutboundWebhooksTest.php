<?php

declare(strict_types=1);

use App\Support\Http\HostResolver;
use App\Support\Http\StaticHostResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Jobs\DeliverStoreWebhooks;
use Modules\Commerce\Application\Outbound\OutboundWebhooks;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/StoreApiHelpers.php';

const HOOK_URL = 'https://hooks.seller.example/trik?token=abc';

function drainWebhooks(string $ws): void
{
    app(TenantContext::class)->run($ws, function () use ($ws): void {
        DeliverStoreWebhooks::dispatch($ws);
    });
}

beforeEach(function (): void {
    config(['trik.features.commerce' => 'all', 'trik.features.commerce_custom' => 'all']);
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['93.184.216.34'], 'internal.seller.example' => ['192.168.1.10'], 'v6.seller.example' => ['::ffff:127.0.0.1']]));
    Queue::fake([SendOutgoingMessage::class]);
    RateLimiter::clear('store-api-failures:127.0.0.1');
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
    $this->received = [];
    $this->answer = fn () => Http::response('ok', 200);
    $test = $this;
    Http::fake(function (Request $r) use ($test) {
        $test->received[] = ['url' => $r->url(), 'body' => $r->body(), 'id' => $r->header('Trik-Webhook-Id')[0] ?? null,
            'ts' => $r->header('Trik-Webhook-Timestamp')[0] ?? null, 'sig' => $r->header('Trik-Signature')[0] ?? null];

        return ($test->answer)($r);
    });
    [$this->store, $this->key] = customStore($this->owner);
});

it('signs order events and logs each delivery', function (): void {
    $created = inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks", ['url' => HOOK_URL, 'events' => ['order.created', 'order.status_changed']])
        ->assertCreated();
    $secret = $created->json('data.secret');
    expect($secret)->toStartWith('whsec_');
    inboxAs($this->owner['headers'])->getJson("/v1/commerce/stores/{$this->store}/webhooks")->assertOk()->assertJsonMissingPath('data.0.secret');
    expect(inWs($this->ws, fn () => DB::table('commerce_webhook_endpoints')->value('secret')))->not->toContain($secret);

    storeApi($this->key, 'POST', 'orders', apiOrder(), ['Idempotency-Key' => 'push-1'])->assertCreated();
    $order = inWs($this->ws, fn () => Order::query()->sole());
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order->id, OrderStatus::Confirmed, null, 'agent'));

    expect($this->received)->toHaveCount(2);
    foreach ($this->received as $hit) {
        expect($hit['url'])->toBe(HOOK_URL)
            ->and($hit['sig'])->toBe(OutboundWebhooks::sign($secret, (int) $hit['ts'], $hit['body']))
            ->and(abs((int) $hit['ts'] - time()))->toBeLessThan(5);
    }
    $events = array_map(fn (array $h): array => json_decode($h['body'], true), $this->received);
    expect($events[0]['type'])->toBe('order.created')
        ->and($events[0]['data']['order']['external_id'])->toBe('A-1001')
        ->and($events[1]['type'])->toBe('order.status_changed')
        ->and($events[1]['data']['order']['status'])->toBe('confirmed')
        ->and($events[1]['data']['previous_status'])->toBe('new')
        ->and($events[1]['id'])->toBe($this->received[1]['id']);

    $endpoint = $created->json('data.id');
    inboxAs($this->owner['headers'])->getJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}/deliveries")->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.status', 'delivered')->assertJsonPath('data.0.response_status', 200);
});

it('retries with backoff, then fails, and replays on request', function (): void {
    $endpoint = inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks", ['url' => HOOK_URL, 'events' => ['order.created']])->json('data.id');
    $this->answer = fn () => Http::response('<h1>Down</h1>', 503);

    storeApi($this->key, 'POST', 'orders', apiOrder(), ['Idempotency-Key' => 'push-1'])->assertCreated();
    $delivery = inWs($this->ws, fn () => DB::table('commerce_webhook_deliveries')->sole());
    expect($delivery->status)->toBe('pending')->and($delivery->attempts)->toBe(1)->and($delivery->error)->toBe('http-503')
        ->and($delivery->response_excerpt)->toBe('Down');

    drainWebhooks($this->ws); // not due yet
    expect($this->received)->toHaveCount(1);

    foreach ([60, 300, 1800, 7200, 21600, 43200] as $wait) {
        $this->travel($wait + 1)->seconds();
        drainWebhooks($this->ws);
    }
    $delivery = inWs($this->ws, fn () => DB::table('commerce_webhook_deliveries')->sole());
    expect($delivery->status)->toBe('failed')->and($delivery->attempts)->toBe(7)->and($this->received)->toHaveCount(7)
        ->and(inWs($this->ws, fn () => DB::table('commerce_webhook_endpoints')->value('consecutive_failures')))->toBe(1);

    $this->answer = fn () => Http::response('', 204);
    inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}/deliveries/{$delivery->id}/replay", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertAccepted()->assertJsonPath('data.event_id', $delivery->event_id);
    expect(json_decode(end($this->received)['body'], true)['id'])->toBe($delivery->event_id);
    inboxAs($this->owner['headers'])->getJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}/deliveries?status=delivered")->assertOk()->assertJsonCount(1, 'data');
});

it('sends an endpoint its events in order, one worker at a time, and one that is away does not hold up the others', function (): void {
    $made = fn (string $n): string => inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks", ['url' => "https://hooks.seller.example/{$n}", 'events' => ['order.created']])->assertCreated()->json('data.id');
    $away = $made('away');
    $made('well');
    $drain = fn () => inWs($this->ws, fn () => app()->call([new DeliverStoreWebhooks($this->ws), 'handle']));
    Queue::fake([DeliverStoreWebhooks::class, SendOutgoingMessage::class]);
    foreach (range(1, 3) as $i) {
        storeApi($this->key, 'POST', 'orders', [...apiOrder(), 'external_id' => "IN-{$i}"], ['Idempotency-Key' => "in-{$i}"])->assertCreated();
    }
    $to = fn (string $n): array => array_values(array_map(fn (array $h): string => json_decode($h['body'], true)['data']['order']['external_id'],
        array_filter($this->received, fn (array $h): bool => str_ends_with($h['url'], "/{$n}"))));

    $lock = Cache::lock('commerce-outbound:sending:'.$away, 60); // another worker is sending to it
    $lock->get();
    $drain();
    $lock->release();
    expect($to('well'))->toBe(['IN-1', 'IN-2', 'IN-3'])->and($to('away'))->toBe([]);

    $this->answer = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $drain();
    expect($to('away'))->toBe(['IN-1']);
    $this->answer = fn () => Http::response('ok');
    storeApi($this->key, 'POST', 'orders', [...apiOrder(), 'external_id' => 'IN-4'], ['Idempotency-Key' => 'in-4'])->assertCreated(); // while it rests
    $drain();
    expect($to('away'))->toBe(['IN-1']);
    $this->travel(62)->seconds();
    $drain();
    expect($to('away'))->toBe(['IN-1', 'IN-1', 'IN-2', 'IN-3', 'IN-4']);
});

it('reads a receiver\'s answer up to the size cap only (#564 review)', function (): void {
    config(['commerce.outbound_webhooks.max_response_bytes' => 1024]);
    inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks", ['url' => HOOK_URL, 'events' => ['order.created']])->assertCreated();

    // a 2xx is a delivery whatever its body
    $this->answer = fn () => Http::response(str_repeat('a', 5000), 200);
    storeApi($this->key, 'POST', 'orders', apiOrder(), ['Idempotency-Key' => 'push-1'])->assertCreated();
    $delivery = inWs($this->ws, fn () => DB::table('commerce_webhook_deliveries')->sole());
    expect($delivery->status)->toBe('delivered')->and($delivery->response_status)->toBe(200)
        ->and($delivery->response_excerpt)->toContain('not read')->not->toContain('aaaa');

    // anything else over the cap is a failure with its status
    $this->answer = fn () => Http::response(str_repeat('b', 5000), 500);
    storeApi($this->key, 'POST', 'orders', apiOrder(['external_id' => 'A-1002', 'number' => '1002']), ['Idempotency-Key' => 'push-2'])->assertCreated();
    $failed = inWs($this->ws, fn () => DB::table('commerce_webhook_deliveries')->where('status', 'pending')->sole());
    expect($failed->error)->toBe('http-500')->and($failed->response_excerpt)->not->toContain('bbbb');
});

it('never follows redirects and checks the address again on every attempt (DNS rebinding)', function (): void {
    inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks", ['url' => HOOK_URL, 'events' => ['order.created']])->assertCreated();
    $this->answer = fn () => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']);
    storeApi($this->key, 'POST', 'orders', apiOrder(), ['Idempotency-Key' => 'push-1'])->assertCreated();
    expect(inWs($this->ws, fn () => DB::table('commerce_webhook_deliveries')->value('error')))->toBe('redirect-not-followed')
        ->and($this->received)->toHaveCount(1);

    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['10.0.0.7']]));
    $this->travel(61)->seconds();
    drainWebhooks($this->ws);
    $d = inWs($this->ws, fn () => DB::table('commerce_webhook_deliveries')->sole());
    expect($d->error)->toBe('unsafe-url')->and($d->status)->toBe('failed')->and($this->received)->toHaveCount(1);
});

it('refuses unsafe endpoints, and keeps endpoints to their workspace and managers', function (string $url): void {
    inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks", ['url' => $url, 'events' => ['order.created']])->assertUnprocessable();
})->with(['http://hooks.seller.example/trik', 'https://internal.seller.example/x', 'https://v6.seller.example/x', 'https://10.0.0.1/x', 'https://hooks.seller.example:8080/x', 'https://localhost/x']);

it('lets only managers of the workspace see or change endpoints', function (): void {
    $endpoint = inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks", ['url' => HOOK_URL, 'events' => ['order.created']])->json('data.id');
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson("/v1/commerce/stores/{$this->store}/webhooks")->assertForbidden();

    $other = ownerWithWorkspace('Other');
    [$otherStore] = customStore($other);
    inboxAs($other['headers'])->getJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}/deliveries")->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/commerce/stores/{$otherStore}/webhooks/{$endpoint}", ['active' => false])->assertNotFound();
    inboxAs($other['headers'])->postJson("/v1/commerce/stores/{$otherStore}/webhooks/{$endpoint}/rotate-secret")->assertNotFound();

    $new = inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}/rotate-secret")->assertOk()->json('data.secret');
    expect($new)->toStartWith('whsec_');
    inboxAs($this->owner['headers'])->patchJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}", ['active' => false])->assertOk()->assertJsonPath('data.active', false);
    inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}/test", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertConflict()->assertJsonPath('code', 'endpoint-disabled');
    inboxAs($this->owner['headers'])->patchJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}", ['active' => true])->assertOk();
    inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}/test", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertAccepted();
    expect(json_decode(end($this->received)['body'], true)['type'])->toBe('ping');

    inboxAs($this->owner['headers'])->deleteJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}")->assertNoContent();
    expect(inWs($this->ws, fn () => DB::table('commerce_webhook_endpoints')->count()))->toBe(0);
    inboxAs($this->owner['headers'])->deleteJson("/v1/commerce/stores/{$this->store}/webhooks/{$endpoint}")
        ->assertNotFound()->assertJsonPath('code', 'endpoint-not-found');
});

it('tells a custom store the agreed items and what is left to collect, or says on the order that nothing asks for it', function (): void {
    storeApi($this->key, 'POST', 'orders', apiOrder(), ['Idempotency-Key' => 'push-1'])->assertCreated()
        ->assertJsonPath('data.amount_to_collect', 101000)->assertJsonPath('data.items.0.quantity', 2);
    $order = inWs($this->ws, fn () => Order::query()->sole());
    $refused = fn (): array => inWs($this->ws, fn () => DB::table('orders_events')->where('type', 'store_update_failed')->pluck('data')->map(fn (string $d): array => json_decode($d, true))->all());

    inWs($this->ws, fn () => app(ManageOrder::class)->depositPaid($order->id, 20000, null));
    expect($refused())->toEqual([['store' => 'custom', 'what' => 'payment', 'reason' => 'no-webhook']]);

    inboxAs($this->owner['headers'])->postJson("/v1/commerce/stores/{$this->store}/webhooks", ['url' => HOOK_URL, 'events' => ['order.items_changed', 'order.payment_changed']])->assertCreated();
    inWs($this->ws, fn () => app(ManageOrder::class)->editItems($order->id, [new OrderItemInput('Linen dress', 1, 47500, 'LD-01')], null, null, null));
    expect($this->received)->toHaveCount(1)->and($refused())->toHaveCount(1);
    $event = json_decode($this->received[0]['body'], true);
    expect($event['type'])->toBe('order.items_changed')
        ->and($event['data']['order'])->toMatchArray(['external_id' => 'A-1001', 'total' => 53500, 'amount_paid' => 20000, 'amount_to_collect' => 33500, 'payment_method' => 'cod'])
        ->and($event['data']['order']['items'])->toEqual([['title' => 'Linen dress', 'variant' => null, 'sku' => 'LD-01', 'quantity' => 1, 'unit_price' => 47500, 'product_id' => null]]);

    // the store's own push still has the old items: the agreed ones stay; once it sends the new ones, it is followed again
    storeApi($this->key, 'POST', 'orders', apiOrder(['updated_at' => now()->toIso8601String()]), ['Idempotency-Key' => 'push-2'])->assertOk()->assertJsonPath('data.total', 53500);
    storeApi($this->key, 'POST', 'orders', apiOrder(['updated_at' => now()->addSecond()->toIso8601String(), 'items' => [['title' => 'Linen dress', 'quantity' => 1, 'unit_price' => 47500, 'sku' => 'LD-01', 'product_id' => 'P-7']]]), ['Idempotency-Key' => 'push-3'])
        ->assertOk()->assertJsonPath('data.amount_to_collect', 33500)->assertJsonPath('data.items.0.product_id', 'P-7');
    expect(inWs($this->ws, fn () => $order->refresh()->items_synced_at))->not->toBeNull()->and($this->received)->toHaveCount(1);
});
