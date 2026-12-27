<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Http\HostResolver;
use App\Support\Http\StaticHostResolver;
use App\Support\Tenancy\TenantContext;
use App\Support\Webhooks\WebhookSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Developer\Application\Jobs\DeliverWebhooks;
use Modules\Developer\Infrastructure\Notifications\WebhookDisabledNotice;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/DeveloperHelpers.php';

const DEV_HOOK = 'https://hooks.dev.example/trik?token=abc';

function devDrain(string $ws): void
{
    app(TenantContext::class)->run($ws, function () use ($ws): void {
        DeliverWebhooks::dispatch($ws);
    });
}

beforeEach(function (): void {
    devSetUp();
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Nile Gadgets');
    $this->ws = $this->owner['workspace'];
    $this->received = [];
    $this->answer = fn () => Http::response('ok', 200);
    $test = $this;
    Http::fake(function (Request $r) use ($test) {
        $test->received[] = ['url' => $r->url(), 'body' => $r->body(), 'id' => $r->header('Trik-Webhook-Id')[0] ?? null,
            'ts' => $r->header('Trik-Webhook-Timestamp')[0] ?? null, 'sig' => $r->header('Trik-Signature')[0] ?? null];

        return ($test->answer)($r);
    });
});

function devOrder(string $ws, string $external = 'D-1'): string
{
    return inWs($ws, fn (): string => app(RecordOrder::class)->handle(powerupOrder($external, '01012345678'))->id);
}

/** The drain itself, whatever the queue is. */
function devDrainNow(string $ws): void
{
    inWs($ws, fn () => app()->call([new DeliverWebhooks($ws), 'handle']));
}

it('signs order events, masks nothing for the workspace\'s own subscriptions and logs each delivery', function (): void {
    $created = inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.*']])->assertCreated()
        ->assertJsonPath('data.source', 'app');
    $secret = (string) $created->json('data.secret');
    expect($secret)->toStartWith('whsec_')->and($created->json('data.events'))->toContain('order.created', 'order.status_changed');
    inboxAs($this->owner['headers'])->getJson('/v1/developer/webhooks')->assertOk()->assertJsonMissingPath('data.0.secret');
    expect(inWs($this->ws, fn () => DB::table('developer_webhook_subscriptions')->value('secret')))->not->toContain($secret);

    $order = devOrder($this->ws);
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order, OrderStatus::Confirmed, null, 'agent'));

    expect($this->received)->toHaveCount(2);
    foreach ($this->received as $hit) {
        expect($hit['url'])->toBe(DEV_HOOK)->and($hit['sig'])->toBe(WebhookSignature::sign($secret, (int) $hit['ts'], $hit['body']))
            ->and(WebhookSignature::verify($secret, (string) $hit['sig'], (string) $hit['ts'], $hit['body']))->toBeTrue();
    }
    $events = array_map(fn (array $h): array => json_decode($h['body'], true), $this->received);
    expect($events[0]['type'])->toBe('order.created')->and($events[0]['workspace_id'])->toBe($this->ws)
        ->and($events[0]['data']['order']['id'])->toBe($order)->and($events[0]['data']['order']['customer']['phone'])->toBe('201012345678')
        ->and($events[0]['data']['order']['tracking_token'])->toHaveLength(59)
        ->and($events[1]['type'])->toBe('order.status_changed')->and($events[1]['data']['previous_status'])->toBe('new')
        ->and($events[1]['id'])->toBe($this->received[1]['id']);

    $sub = $created->json('data.id');
    inboxAs($this->owner['headers'])->getJson("/v1/developer/webhooks/{$sub}/deliveries")->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.status', 'delivered')->assertJsonPath('data.0.response_status', 200);
    inboxAs($this->owner['headers'])->getJson("/v1/developer/webhooks/{$sub}/deliveries?event=order.created")->assertOk()->assertJsonCount(1, 'data');
});

it('refuses a signature that is old, from another secret or for another body', function (): void {
    $ts = now()->getTimestamp();
    $sig = WebhookSignature::sign('whsec_a', $ts, '{"a":1}');
    expect(WebhookSignature::verify('whsec_a', $sig, (string) $ts, '{"a":1}'))->toBeTrue()
        ->and(WebhookSignature::verify('whsec_a', 'v1=old,'.$sig, (string) $ts, '{"a":1}'))->toBeTrue()
        ->and(WebhookSignature::verify('whsec_b', $sig, (string) $ts, '{"a":1}'))->toBeFalse()
        ->and(WebhookSignature::verify('whsec_a', $sig, (string) $ts, '{"a":2}'))->toBeFalse()
        ->and(WebhookSignature::verify('whsec_a', $sig, $ts.'0', '{"a":1}'))->toBeFalse()
        ->and(WebhookSignature::verify('whsec_a', WebhookSignature::sign('whsec_a', $ts - 301, '{"a":1}'), (string) ($ts - 301), '{"a":1}'))->toBeFalse();
});

it('retries with backoff, then fails, and replays the same event on request', function (): void {
    $sub = inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->json('data.id');
    $this->answer = fn () => Http::response('<h1>Down</h1>', 503);
    devOrder($this->ws);
    $d = inWs($this->ws, fn () => DB::table('developer_webhook_deliveries')->sole());
    expect($d->status)->toBe('pending')->and($d->attempts)->toBe(1)->and($d->error)->toBe('http-503')->and($d->response_excerpt)->toBe('Down');

    devDrain($this->ws); // not due yet
    expect($this->received)->toHaveCount(1);
    foreach ([60, 300, 1800, 7200, 21600, 43200] as $wait) {
        $this->travel($wait + 1)->seconds();
        devDrain($this->ws);
    }
    $d = inWs($this->ws, fn () => DB::table('developer_webhook_deliveries')->sole());
    expect($d->status)->toBe('failed')->and($d->attempts)->toBe(7)->and($this->received)->toHaveCount(7);

    $this->answer = fn () => Http::response('', 204);
    inboxAs($this->owner['headers'])->postJson("/v1/developer/webhooks/{$sub}/deliveries/{$d->id}/replay", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertAccepted()->assertJsonPath('data.event_id', $d->event_id);
    expect(json_decode(end($this->received)['body'], true)['id'])->toBe($d->event_id);
    inboxAs($this->owner['headers'])->getJson("/v1/developer/webhooks/{$sub}/deliveries?status=delivered")->assertOk()->assertJsonCount(1, 'data');
});

it('sends each address its events in the order they happened, one worker at a time', function (): void {
    foreach (['a', 'b'] as $n) {
        inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK."/{$n}", 'events' => ['order.created']])->assertCreated();
    }
    $a = inWs($this->ws, fn (): string => (string) DB::table('developer_webhook_subscriptions')->where('url', DEV_HOOK.'/a')->value('id'));
    // another worker is sending to the first address: only the second one gets anything from this one
    $lock = Cache::lock('developer-webhooks:sending:'.$a, 60);
    $lock->get();
    foreach (range(1, 4) as $i) {
        devOrder($this->ws, "SEQ-{$i}");
    }
    expect(array_unique(array_column($this->received, 'url')))->toBe([DEV_HOOK.'/b']);
    $lock->release();
    inWs($this->ws, fn () => DeliverWebhooks::dispatchSync($this->ws));

    $order = fn (string $url): array => array_values(array_map(fn (array $h): string => json_decode($h['body'], true)['data']['order']['number'],
        array_filter($this->received, fn (array $h): bool => $h['url'] === $url)));
    expect($order(DEV_HOOK.'/a'))->toBe(['#SEQ-1', '#SEQ-2', '#SEQ-3', '#SEQ-4'])->and($order(DEV_HOOK.'/b'))->toBe(['#SEQ-1', '#SEQ-2', '#SEQ-3', '#SEQ-4']);
});

it('does not let one address that is away hold up the others, and keeps what waits for it in order', function (): void {
    foreach (['away', 'well'] as $n) {
        inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK."/{$n}", 'events' => ['order.created']])->assertCreated();
    }
    Queue::fake([DeliverWebhooks::class]);
    foreach (range(1, 5) as $i) {
        devOrder($this->ws, "OUT-{$i}");
    }
    $this->answer = fn (Request $r) => str_ends_with($r->url(), '/away') ? throw new ConnectionException('cURL error 28: Operation timed out') : Http::response('ok');
    devDrainNow($this->ws);
    $to = fn (string $n): array => array_values(array_map(fn (array $h): string => json_decode($h['body'], true)['data']['order']['number'],
        array_filter($this->received, fn (array $h): bool => str_ends_with($h['url'], "/{$n}"))));
    expect($to('well'))->toBe(['#OUT-1', '#OUT-2', '#OUT-3', '#OUT-4', '#OUT-5'])
        ->and($to('away'))->toBe(['#OUT-1']); // one try, not five times ten seconds

    // back a minute later: everything, in the order it happened
    $this->answer = fn () => Http::response('ok');
    $this->travel(62)->seconds();
    devDrainNow($this->ws);
    expect($to('away'))->toBe(['#OUT-1', '#OUT-1', '#OUT-2', '#OUT-3', '#OUT-4', '#OUT-5']);
});

it('holds a new event back while its address rests, so it neither takes a worker nor overtakes the older ones', function (): void {
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->assertCreated();
    $this->answer = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $numbers = fn (): array => array_map(fn (array $h): string => json_decode($h['body'], true)['data']['order']['number'], $this->received);
    foreach (range(1, 3) as $i) { // each queues a run of its own
        devOrder($this->ws, "RE-{$i}");
        $this->travel(5)->seconds();
    }
    expect($numbers())->toBe(['#RE-1']);

    $this->answer = fn () => Http::response('ok');
    devOrder($this->ws, 'RE-4'); // the address is back, and this one is not the first
    $this->travel(50)->seconds();
    devDrainNow($this->ws);
    expect($numbers())->toBe(['#RE-1', '#RE-1', '#RE-2', '#RE-3', '#RE-4']);
});

it('asks an address that rests at once when somebody sends a test', function (): void {
    $sub = inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->json('data.id');
    $this->answer = fn () => Http::response('', 503);
    devOrder($this->ws, 'PI-1');
    $this->answer = fn () => Http::response('ok');
    inboxAs($this->owner['headers'])->postJson("/v1/developer/webhooks/{$sub}/test", [], ['Idempotency-Key' => (string) Str::uuid()])->assertAccepted();
    expect(array_map(fn (array $h): string => json_decode($h['body'], true)['type'], $this->received))->toBe(['order.created', 'ping']);
});

it('serves the other addresses first when one is slow to answer and has a long line', function (): void {
    foreach (['slow', 'well'] as $n) {
        inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK."/{$n}", 'events' => ['order.created']])->assertCreated();
    }
    Queue::fake([DeliverWebhooks::class]);
    foreach (range(1, 3) as $i) {
        devOrder($this->ws, "SL-{$i}");
    }
    $this->answer = function (Request $r) {
        str_ends_with($r->url(), '/slow') && usleep(1_100_000);

        return Http::response('ok');
    };
    devDrainNow($this->ws);
    expect(array_map(fn (array $h): string => basename((string) parse_url($h['url'], PHP_URL_PATH).'/'.parse_url($h['url'], PHP_URL_QUERY)), $this->received))
        ->toBe(['slow', 'well', 'well', 'well', 'slow', 'slow']);
});

it('keeps the order when the worker that was sending to the address was killed', function (): void {
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->assertCreated();
    Queue::fake([DeliverWebhooks::class]);
    devOrder($this->ws, 'KI-1');
    devOrder($this->ws, 'KI-2');
    $numbers = fn (): array => array_map(fn (array $h): string => json_decode($h['body'], true)['data']['order']['number'], $this->received);
    $this->answer = function () use ($numbers) { // the first worker never comes back from this call; another one looks
        $this->answer = fn () => Http::response('ok');
        foreach ([72 => ['#KI-1'], 5 => ['#KI-1', '#KI-1', '#KI-2']] as $seconds => $sent) {
            $this->travel($seconds)->seconds();
            devDrainNow($this->ws);
            expect($numbers())->toBe($sent);
        }

        return Http::response('ok');
    };
    devDrainNow($this->ws);
    expect($numbers())->toHaveCount(3);
});

it('comes back by itself when the first retry is due, beside whatever else happens', function (): void {
    $this->answer = fn () => Http::response('', 500);
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->assertCreated();
    devOrder($this->ws, 'AG-1');
    $this->travel(2)->minutes();
    config(['queue.default' => 'redis']);
    Queue::fake();
    devDrainNow($this->ws); // the second failure waits five minutes: the sweep's
    Queue::assertNothingPushed();
    inWs($this->ws, fn () => DB::table('developer_webhook_deliveries')->update(['attempts' => 0, 'next_attempt_at' => now()]));
    devDrainNow($this->ws);
    Queue::assertPushed(DeliverWebhooks::class, fn (DeliverWebhooks $job): bool => $job->delay === 61 && $job->uniqueId() === "developer-webhooks:{$this->ws}:again");
});

it('switches a subscription off after sustained failures and emails the owners', function (): void {
    Notification::fake();
    $sub = inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->json('data.id');
    $this->answer = fn () => Http::response('', 500);
    for ($i = 1; $i <= 10; $i++) {
        devOrder($this->ws, 'F-'.$i);
        if ($i < 10) {
            $this->travel(8)->hours();
        }
    }
    inboxAs($this->owner['headers'])->getJson('/v1/developer/webhooks')->assertJsonPath('data.0.active', false)->assertJsonPath('data.0.disabled_reason', 'failing');
    Notification::assertSentOnDemand(WebhookDisabledNotice::class, fn ($n, array $channels, $notifiable): bool => $notifiable->routes['mail'] === mb_strtolower($this->owner['user']->email));
    Notification::assertCount(1);
    inboxAs($this->owner['headers'])->postJson("/v1/developer/webhooks/{$sub}/test", [], ['Idempotency-Key' => (string) Str::uuid()])->assertConflict()
        ->assertJsonPath('code', 'subscription-disabled');

    // switching it back on clears the streak; a test ping goes out signed
    $this->answer = fn () => Http::response('', 200);
    inboxAs($this->owner['headers'])->patchJson("/v1/developer/webhooks/{$sub}", ['active' => true])->assertOk()->assertJsonPath('data.consecutive_failures', 0);
    inboxAs($this->owner['headers'])->postJson("/v1/developer/webhooks/{$sub}/test", [], ['Idempotency-Key' => (string) Str::uuid()])->assertAccepted();
    expect(json_decode(end($this->received)['body'], true)['type'])->toBe('ping');
});

it('never follows redirects and checks the address again on every attempt', function (): void {
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->assertCreated();
    $this->answer = fn () => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']);
    devOrder($this->ws);
    expect(inWs($this->ws, fn () => DB::table('developer_webhook_deliveries')->value('error')))->toBe('redirect-not-followed');

    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['10.0.0.7']]));
    $this->travel(61)->seconds();
    devDrain($this->ws);
    $d = inWs($this->ws, fn () => DB::table('developer_webhook_deliveries')->sole());
    expect($d->error)->toBe('unsafe-url')->and($d->status)->toBe('failed')->and($this->received)->toHaveCount(1);
});

it('refuses unsafe addresses and unknown events', function (string $url): void {
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => $url, 'events' => ['order.created']])->assertUnprocessable();
})->with(['http://hooks.dev.example/x', 'https://internal.dev.example/x', 'https://10.0.0.1/x', 'https://hooks.dev.example:8080/x', 'https://localhost/x']);

it('validates event names', function (): void {
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.deleted']])->assertUnprocessable()->assertJsonPath('code', 'unknown-event');
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['*']])->assertCreated()
        ->assertJsonCount(17, 'data.events');
});

it('keeps subscriptions to their workspace and its managers', function (): void {
    $sub = inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->json('data.id');
    inboxAs(teammate($this->ws, WorkspaceRole::Agent)['headers'])->getJson('/v1/developer/webhooks')->assertForbidden();
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/developer/webhooks/{$sub}/deliveries")->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/developer/webhooks/{$sub}", ['active' => false])->assertNotFound();
    inboxAs($other['headers'])->postJson("/v1/developer/webhooks/{$sub}/rotate-secret")->assertNotFound();
    inboxAs($other['headers'])->deleteJson("/v1/developer/webhooks/{$sub}")->assertNotFound();
    devOrder($other['workspace'], 'O-1');
    expect($this->received)->toHaveCount(0);

    $new = inboxAs($this->owner['headers'])->postJson("/v1/developer/webhooks/{$sub}/rotate-secret")->assertOk()->json('data.secret');
    devOrder($this->ws);
    expect($this->received[0]['sig'])->toBe(WebhookSignature::sign($new, (int) $this->received[0]['ts'], $this->received[0]['body']));
    inboxAs($this->owner['headers'])->deleteJson("/v1/developer/webhooks/{$sub}")->assertNoContent();
    expect(inWs($this->ws, fn () => DB::table('developer_webhook_deliveries')->count()))->toBe(0);
});

it('lets a key subscribe REST hooks (Zapier), masks phones without contacts.pii, and drops them with the key', function (): void {
    [$keyId, $key] = devKey($this->owner, ['webhooks:read', 'webhooks:write', 'orders:read']);
    devApi($key, 'POST', 'hooks', ['target_url' => DEV_HOOK, 'event' => 'contact.created'])->assertForbidden()->assertJsonPath('code', 'insufficient-scope');
    devApi($key, 'POST', 'hooks', ['target_url' => DEV_HOOK, 'event' => 'order.created', 'extra' => 1])->assertUnprocessable();
    $hook = devApi($key, 'POST', 'hooks', ['target_url' => DEV_HOOK, 'event' => 'order.created'])->assertCreated()
        ->assertJsonPath('data.events', ['order.created'])->json('data');
    expect($hook['secret'])->toStartWith('whsec_');
    devApi($key, 'GET', 'hooks')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.secret');
    inboxAs($this->owner['headers'])->getJson('/v1/developer/webhooks')->assertJsonPath('data.0.source', 'hook');

    devOrder($this->ws);
    $event = json_decode($this->received[0]['body'], true);
    expect($event['data']['order']['customer']['phone'])->not->toContain('12345678');

    [, $other] = devKey($this->owner, ['webhooks:write']);
    devApi($other, 'DELETE', "hooks/{$hook['id']}")->assertNotFound();
    inboxAs($this->owner['headers'])->deleteJson("/v1/developer/keys/{$keyId}")->assertNoContent();
    expect(inWs($this->ws, fn () => DB::table('developer_webhook_subscriptions')->count()))->toBe(0);
});

it('sends nothing for lab workspaces or while the feature is off', function (): void {
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->assertCreated();
    config(['trik.features.developer_api' => 'none']);
    devOrder($this->ws);
    expect($this->received)->toHaveCount(0);
});

it('reveals phones to an app webhook only when the member who points it somewhere may see them', function (): void {
    $manager = devCustomMember($this->ws, ['developer.api.manage', 'orders.orders.view']);
    app(PermissionGate::class)->forget();
    inboxAs($manager['headers'])->postJson('/v1/developer/webhooks', ['url' => DEV_HOOK, 'events' => ['order.created']])->assertCreated();
    devOrder($this->ws, 'M-1');
    expect(json_decode($this->received[0]['body'], true)['data']['order']['customer']['phone'])->not->toContain('12345678');

    // the owner's webhook, pointed elsewhere by that member: from then on it sees what the member sees
    $sub = inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => 'https://owner.dev.example/in', 'events' => ['order.created']])->assertCreated()->json('data.id');
    devOrder($this->ws, 'M-2');
    $owners = collect($this->received)->firstWhere('url', 'https://owner.dev.example/in');
    expect(json_decode($owners['body'], true)['data']['order']['customer']['phone'])->toBe('201012345678');
    app(PermissionGate::class)->forget();
    inboxAs($manager['headers'])->patchJson("/v1/developer/webhooks/{$sub}", ['url' => 'https://elsewhere.dev.example/in'])->assertOk();
    $this->received = [];
    devOrder($this->ws, 'M-3');
    foreach ($this->received as $hit) {
        expect(json_decode($hit['body'], true)['data']['order']['customer']['phone'])->not->toContain('12345678');
    }
    expect($this->received)->toHaveCount(2);
});

it('stops a REST hook when its key expires', function (): void {
    [, $key] = devKey($this->owner, ['webhooks:write', 'orders:read'], ['expires_at' => now()->addDay()->toIso8601String()]);
    devApi($key, 'POST', 'hooks', ['target_url' => DEV_HOOK, 'event' => 'order.created'])->assertCreated();
    devOrder($this->ws, 'E-1');
    expect($this->received)->toHaveCount(1);
    $this->travel(2)->days();
    devOrder($this->ws, 'E-2');
    expect($this->received)->toHaveCount(1);
});
