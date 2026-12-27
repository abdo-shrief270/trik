<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\MetaDelivery;
use Modules\WhatsApp\Application\MetaIntake;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Http\Controllers\WebhookController;

/*
 * The same file runs through the Go intake (services/internal/deliveries and intake): whoever receives a delivery, the
 * database gets the same rows and Meta the same answers.
 */

/** @return array{deliveries: list<array<string, mixed>>, kinds: list<array{name: string, body: string, only_statuses: bool}>, answers: array<string, array<string, mixed>>} */
function metaWebhookFixture(): array
{
    return json_decode((string) file_get_contents(base_path('../../packages/contracts/fixtures/meta-webhook.json')), true, 512, JSON_THROW_ON_ERROR);
}

/** The short way in (MetaIntake), which the API's worker asks first, or the usual one. */
function metaStores(bool $short, string $body): void
{
    if ($short && app(MetaIntake::class)->take($body, 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'))) {
        return;
    }
    // an account's news is for the usual way
    expect(! $short || array_any(array_keys(MetaDelivery::split(json_decode($body, true))), fn (string $for): bool => str_starts_with($for, 'waba:')))->toBeTrue($body);
    metaDelivers($body)->assertOk();
}

function metaDelivers(string $body, ?string $signature = null): TestResponse
{
    return test()->call('POST', '/webhooks/whatsapp/meta_cloud', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

beforeEach(function (): void {
    config(['whatsapp.providers.meta_cloud.app_secret' => 'meta-app-secret']);
    Http::fake(['graph.facebook.com/*' => Http::response(['display_phone_number' => '+20 100 000 0000', 'verified_name' => 'Store'])]);
    Queue::fake();
});

it('stores the rows the fixture says, whatever Meta sends', function (bool $short): void {
    $ws = ownerWithWorkspace()['workspace'];
    $deliveries = metaWebhookFixture()['deliveries'];
    // a number for everyone a delivery is for; an account's news goes to its first number
    $number = [];
    foreach (array_unique(array_merge(...array_map(fn (array $d): array => array_column($d['parts'], 'for'), $deliveries))) as $for) {
        $waba = str_starts_with($for, 'waba:') ? substr($for, 5) : null;
        $number[$for] = app(TenantContext::class)->run($ws, fn () => app(ConnectNumber::class)
            ->handle(Provider::MetaCloud, $waba === null ? $for : 'of-'.$for, ['access_token' => 't'], $waba ?? 'other'))->id;
    }

    foreach ($deliveries as $d) {
        inWs($ws, fn () => DB::table('whatsapp_webhook_events')->delete());
        $body = isset($d['body_base64']) ? base64_decode((string) $d['body_base64'], true) : $d['body'];

        metaStores($short, $body);

        // compared as jsonb: what the writer casts the intake's text to
        $stored = inWs($ws, fn () => DB::table('whatsapp_webhook_events')->orderBy('created_at')->orderBy('id')->get(['number_id', DB::raw('payload::text as payload')]));
        expect($stored->map(fn (object $e): array => [$e->number_id, $e->payload])->all())->toBe(
            array_map(fn (array $p): array => [$number[$p['for']], inWs($ws, fn () => DB::scalar('select ?::jsonb::text', [$p['json']]))], $d['parts']),
            (string) $d['name'],
        );
    }
})->with(['the usual way' => false, 'the short way' => true]);

it('tells deliveries with nothing but statuses from the others, as the Go intake does', function (bool $short): void {
    $ws = ownerWithWorkspace()['workspace'];
    app(TenantContext::class)->run($ws, fn () => app(ConnectNumber::class)->handle(Provider::MetaCloud, 'PNID-1', ['access_token' => 't'], 'other'));

    foreach (metaWebhookFixture()['kinds'] as $kind) {
        inWs($ws, fn () => DB::table('whatsapp_webhook_events')->delete());
        metaStores($short, $kind['body']);
        expect(inWs($ws, fn () => DB::table('whatsapp_webhook_events')->pluck('only_statuses')->all()))->toBe([$kind['only_statuses']], (string) $kind['name']);
    }
})->with(['the usual way' => false, 'the short way' => true]);

it('gives the answers the fixture says', function (): void {
    $answers = metaWebhookFixture()['answers'];
    $check = function (string $name, TestResponse $response) use ($answers): void {
        $body = $response->json();
        unset($body['request_id']);
        expect($response->status())->toBe($answers[$name]['status'], $name)->and($body)->toEqual($answers[$name]['body'], $name);
        foreach ($answers[$name]['headers'] as $header => $value) {
            expect($response->headers->get($header))->toBe($value, $name);
        }
    };

    $check('accepted', metaDelivers('{}'));
    $check('too large', metaDelivers(str_repeat(' ', 5_242_881)));
    foreach (range(1, WebhookController::FAILURES_PER_MINUTE) as $_) {
        $refused = metaDelivers('{}', 'sha256=bad');
    }
    $check('bad signature', $refused);
    $check('too many bad calls', $response = metaDelivers('{}'));
    expect((int) $response->headers->get('Retry-After'))->toBeBetween(1, 60);
});
