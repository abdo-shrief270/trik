<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Developer\Application\Jobs\DeliverWebhooks;
use Modules\Orders\Application\OrderTracking;
use Modules\Orders\Application\RecordOrder;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;

require_once dirname(__DIR__).'/DeveloperHelpers.php';

beforeEach(function (): void {
    devSetUp();
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Nile Gadgets');
    $this->ws = $this->owner['workspace'];
});

it('shows the tracking page data for a signed token, without personal data', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('T-1', '01012345678')));
    $token = OrderTracking::token($order->id, $this->ws);
    expect($token)->toHaveLength(59);

    $res = $this->getJson("/v1/track/{$token}")->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('data.number', '#T-1')->assertJsonPath('data.store', 'Nile Gadgets')->assertJsonPath('data.status', 'new')
        ->assertJsonPath('data.total', 95000)->assertJsonPath('data.items.0.quantity', 1);
    expect($res->getContent())->not->toContain('1012345678')->not->toContain('Mona')->not->toContain('التحرير');

    // forged, altered or for another workspace: 404
    $other = ownerWithWorkspace('Other');
    $this->getJson('/v1/track/'.OrderTracking::token($order->id, $other['workspace']))->assertNotFound();
    $this->getJson('/v1/track/'.substr($token, 0, 40).($token[40] === 'A' ? 'B' : 'A').substr($token, 41))->assertNotFound();
    // the same bytes spelled differently (the last character's spare bits): refused too
    $spare = strpos('AEIMQUYcgkosw048', $token[-1]) !== false ? chr(ord($token[-1]) + 1) : $token[-1];
    if ($spare !== $token[-1]) {
        $this->getJson('/v1/track/'.substr($token, 0, -1).$spare)->assertNotFound();
    }
    $this->getJson('/v1/track/'.str_repeat('A', 59))->assertNotFound();
    config(['trik.features.developer_api' => 'none', 'trik.features.couriers' => 'none']); // either one keeps it on
    $this->getJson("/v1/track/{$token}")->assertNotFound();
});

it('keeps tokens valid across an APP_KEY rotation', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('T-2')));
    $token = OrderTracking::token($order->id, $this->ws);
    $old = (string) config('app.key');
    useAppKeys(newAppKey(), [$old]);
    $this->getJson("/v1/track/{$token}")->assertOk();
});

it('serves the public OpenAPI document, which matches the contract\'s public paths', function (): void {
    $doc = $this->getJson('/v1/public/openapi.json')->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')->json();
    expect($doc['info']['title'])->toBe('Trik public API');

    $contract = (string) file_get_contents(base_path('../../packages/contracts/openapi/trik.v1.yaml'));
    preg_match_all('#^  (/(?:public|track)/[^:]*):$#m', $contract, $m);
    expect(array_keys($doc['paths']))->toEqualCanonicalizing($m[1]);
    $postman = json_decode((string) file_get_contents(base_path('../../docs/api/trik-public-api.postman_collection.json')), true);
    expect(count($postman['item']))->toBe(array_sum(array_map(fn (array $ops): int => count(array_intersect(array_keys($ops), ['get', 'post', 'put', 'patch', 'delete'])), $doc['paths'])));
})->skip(fn () => ! is_file(base_path('../../packages/contracts/openapi/trik.v1.yaml')), 'needs the repository (not the image)');

it('wakes due deliveries and prunes old rows', function (): void {
    Http::fake(fn (Request $r) => Http::response('', 500));
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => 'https://hooks.dev.example/x', 'events' => ['order.created']])->assertCreated();
    inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('S-1')));
    expect(inWs($this->ws, fn () => DB::table('developer_webhook_deliveries')->value('attempts')))->toBe(1);

    // the sweep reads every shard's owner connection, which cannot see this test's rows: run its drain directly
    $this->travel(61)->seconds();
    inWs($this->ws, fn () => DeliverWebhooks::dispatch($this->ws));
    expect(inWs($this->ws, fn () => DB::table('developer_webhook_deliveries')->value('attempts')))->toBe(2);
    $this->artisan('developer:sweep')->assertSuccessful();
    $this->artisan('developer:sweep --prune')->assertSuccessful();
});
