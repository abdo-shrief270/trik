<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureFeatureEnabled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Jobs\WriteBackShopifyOrder;
use Modules\Commerce\Application\LabStores;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Application\WriteBackListener;
use Modules\Commerce\Domain\Platform as StorePlatform;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Shopify\ShopifyAdminClient;
use Modules\Confirmation\Application\LabSetup;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Domain\OrderStatus;
use Modules\Platform\Application\Lab\AdvanceLabCheck;
use Modules\Platform\Application\Lab\LabTransport;
use Modules\Platform\Application\Lab\RunLabScenario;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Infrastructure\Models\LabCheck;
use Modules\Platform\Infrastructure\Models\LabEnvironment;
use Modules\Platform\Infrastructure\Models\LabRun;
use Modules\WhatsApp\Application\ConnectedNumber;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Application\SandboxWorkspaces;

require_once __DIR__.'/../PlatformHelpers.php';

/** Sends lab deliveries through this test's HTTP kernel: the real routes, middleware, signature checks and queue. */
final class KernelLabTransport implements LabTransport
{
    /** @var list<array{method: string, path: string, headers: array<string, string>}> */
    public array $sent = [];

    public function send(string $method, string $path, array $headers, string $body): array
    {
        $this->sent[] = ['method' => $method, 'path' => $path, 'headers' => $headers];
        $server = ['HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server[strtolower($name) === 'content-type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        app('auth')->forgetGuards();
        $response = test()->flushHeaders()->call($method, $path, [], [], [], $server, $body);

        return ['status' => $response->status(), 'body' => $response->json(), 'ms' => 1];
    }
}

beforeEach(function (): void {
    Http::preventStrayRequests(); // nothing may leave the server: no Shopify, no EasyOrders, no BSP
    Queue::fake([RunLabScenario::class]); // the Lab's own job is run by hand; the pipeline's jobs run as usual
    $this->transport = new KernelLabTransport;
    app()->instance(LabTransport::class, $this->transport);
    $this->staff = paUser(PlatformRole::Engineer);
    $this->admin = paSignIn($this->staff);
});

/** Starts a run over the admin API, sends it like the worker would, and returns its trace. */
function labRun(array $headers, string $env, string $scenario): array
{
    $id = paAs($headers)->postJson('/v1/admin/lab/runs', ['environment_id' => $env, 'scenario' => $scenario])->assertStatus(202)->json('data.id');
    app()->call([new RunLabScenario($id), 'handle']);

    return paAs($headers)->getJson("/v1/admin/lab/runs/{$id}")->assertOk()->json('data');
}

function labEnv(array $headers, string $name = 'Lab'): array
{
    return paAs($headers)->postJson('/v1/admin/lab/environments', ['name' => $name])->assertCreated()->json('data');
}

it('creates a lab environment: a sandbox workspace with a fenced number and stores, every feature on', function (): void {
    $env = labEnv($this->admin, 'Release check');

    $ws = $env['workspace_id'];
    expect(app(SandboxWorkspaces::class)->is($ws))->toBeTrue()
        ->and(DB::table('workspaces_members')->where('workspace_id', $ws)->where('user_id', $this->staff['user']->id)->exists())->toBeTrue()
        ->and(DB::table('workspaces_organizations')->where('id', DB::table('workspaces')->where('id', $ws)->value('organization_id'))->value('name'))->toBe('Trik Lab')
        ->and(EnsureFeatureEnabled::enabled('commerce', $ws))->toBeTrue()
        ->and(EnsureFeatureEnabled::enabled('risk', $ws))->toBeTrue()
        ->and(ShopDomain::fromShopify($env['shopify_domain'])->isLab())->toBeTrue()
        // sellers can never pick the lab provider
        ->and(app(ProviderRegistry::class)->available())->not->toContain(Provider::Lab);

    // a second environment of the same person lands in the same Trik Lab organization
    $second = labEnv($this->admin, 'Another');
    expect(DB::table('workspaces')->where('id', $second['workspace_id'])->value('organization_id'))
        ->toBe(DB::table('workspaces')->where('id', $ws)->value('organization_id'));

    // secrets are never shown
    paAs($this->admin)->getJson('/v1/admin/lab/environments')->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.secrets');
});

it('sends a customer message through the real intake and follows it into the inbox', function (): void {
    $env = labEnv($this->admin);
    $run = labRun($this->admin, $env['id'], 'whatsapp.text_ar');

    expect($run['status'])->toBe('passed')
        ->and(array_column($run['steps'], 'state', 'key'))->toBe(['accepted' => 'done', 'stored' => 'done', 'processed' => 'done', 'message' => 'done', 'conversation' => 'done'])
        ->and($this->transport->sent[0]['path'])->toBe("/webhooks/whatsapp/lab/{$env['whatsapp_number_id']}")
        // the stored request never holds the secret; it was added only when sending
        ->and($run['request']['path'])->toBe('/webhooks/whatsapp/lab/{number}')
        ->and($run['request']['headers'])->not->toHaveKey('X-Trik-Webhook-Secret')
        ->and($this->transport->sent[0]['headers'])->toHaveKey('X-Trik-Webhook-Secret')
        ->and($run['request']['body']['entry'][0]['changes'][0]['value']['messages'][0]['type'])->toBe('text');

    foreach (['whatsapp.image', 'whatsapp.location', 'whatsapp.voice_note', 'whatsapp.text_en'] as $scenario) {
        expect(labRun($this->admin, $env['id'], $scenario)['status'])->toBe('passed', $scenario);
    }
});

it('needs a sent message before "the last message" scenarios, then tracks its statuses', function (): void {
    $env = labEnv($this->admin);
    paAs($this->admin)->postJson('/v1/admin/lab/runs', ['environment_id' => $env['id'], 'scenario' => 'whatsapp.status_delivered'])
        ->assertStatus(409)->assertJsonPath('code', 'lab-not-ready');

    // a store order makes Trik send the confirmation template from the lab number (never leaving the server)
    expect(labRun($this->admin, $env['id'], 'shopify.order_created')['status'])->toBe('passed');

    foreach (['whatsapp.status_delivered', 'whatsapp.status_read', 'whatsapp.button_confirm'] as $scenario) {
        expect(labRun($this->admin, $env['id'], $scenario)['status'])->toBe('passed', $scenario);
    }
});

it('imports Shopify orders signed with the lab secret, and follows updates and cancellation', function (): void {
    $env = labEnv($this->admin);

    $created = labRun($this->admin, $env['id'], 'shopify.order_created');
    expect($created['status'])->toBe('passed')
        ->and(array_column($created['steps'], 'state', 'key'))->toBe(['accepted' => 'done', 'stored' => 'done', 'processed' => 'done', 'order' => 'done'])
        ->and($created['request']['headers'])->not->toHaveKey('X-Shopify-Hmac-Sha256');

    $updated = labRun($this->admin, $env['id'], 'shopify.order_updated');
    expect($updated['status'])->toBe('passed')
        ->and(collect($updated['steps'])->firstWhere('key', 'processed')['detail'])->toBe('recorded'); // applied, not dropped as stale
    $cancelled = labRun($this->admin, $env['id'], 'shopify.order_cancelled');
    expect($cancelled['status'])->toBe('passed')
        ->and(collect($cancelled['steps'])->firstWhere('key', 'order')['detail'])->toContain('cancelled');

    expect(labRun($this->admin, $env['id'], 'shopify.customers_data_request')['status'])->toBe('passed');
});

it('imports EasyOrders orders: the lab store answers the order fetch, EasyOrders is never called', function (): void {
    $env = labEnv($this->admin);

    $created = labRun($this->admin, $env['id'], 'easyorders.order_created');
    expect($created['status'])->toBe('passed')
        ->and(collect($created['steps'])->firstWhere('key', 'order')['detail'])->toContain('1,200.00 EGP');

    expect(labRun($this->admin, $env['id'], 'easyorders.order_status_update')['status'])->toBe('passed');
    Http::assertNothingSent();
});

it('never lets the lab secret sign for a real store', function (): void {
    $real = ownerWithWorkspace('Real seller');
    // a real store that happens to look like a lab shop, and an ordinary one
    foreach (['trik-lab-abcdefabcdef.myshopify.com', 'laila.myshopify.com'] as $shop) {
        inWs($real['workspace'], fn () => Store::query()->create([
            'platform' => StorePlatform::Shopify, 'shop_domain' => $shop, 'access_token' => 'shpat_live', 'scopes' => 'read_orders',
            'status' => StoreStatus::Active, 'installed_at' => now(),
        ]));
        $body = (string) json_encode(['id' => 1, 'line_items' => []]);
        app('auth')->forgetGuards();
        test()->flushHeaders()->call('POST', '/webhooks/shopify', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SHOPIFY_TOPIC' => 'orders/create', 'HTTP_X_SHOPIFY_SHOP_DOMAIN' => $shop, 'HTTP_X_SHOPIFY_WEBHOOK_ID' => (string) Str::uuid(),
            'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $body, ShopifyInstall::labSecret(), true)),
        ], $body)->assertUnauthorized();
    }

    expect(inWs($real['workspace'], fn () => DB::table('commerce_webhook_events')->count()))->toBe(0);
});

it('fences lab numbers and stores from the outside world', function (): void {
    $env = labEnv($this->admin);
    $real = ownerWithWorkspace('Real seller');
    $registry = app(ProviderRegistry::class);
    $lab = new ConnectedNumber('n1', Provider::Lab, 'lab-x', null, []);
    $bsp = new ConnectedNumber('n2', Provider::Dialog360, 'pnid', null, ['api_key' => 'k']);

    // the lab provider only in a sandbox workspace; real providers never in one
    expect(fn () => inWs($real['workspace'], fn () => $registry->for($lab)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => inWs($env['workspace_id'], fn () => $registry->for($bsp)))->toThrow(InvalidArgumentException::class)
        ->and(inWs($env['workspace_id'], fn () => $registry->for($lab)->provider()))->toBe(Provider::Lab);

    // the Shopify client refuses lab shops outright
    expect(fn () => app(ShopifyAdminClient::class)->graphql(ShopDomain::fromShopify($env['shopify_domain']), 't', '{ shop { name } }'))
        ->toThrow(StoreCallFailed::class);

    // a confirmation in a lab workspace is recorded as a write-back, never queued
    Queue::fake([WriteBackShopifyOrder::class, RunLabScenario::class]);
    labRun($this->admin, $env['id'], 'shopify.order_created');
    $order = inWs($env['workspace_id'], fn () => app(OrderReader::class)->findByExternal('shopify', (string) LabEnvironment::query()->find($env['id'])->state['shopify_order']['id']));
    inWs($env['workspace_id'], fn () => app(WriteBackListener::class)->orderChanged(new OrderChanged($env['workspace_id'], $order->id, 'status_changed', OrderStatus::New, OrderStatus::Confirmed)));

    Queue::assertNotPushed(WriteBackShopifyOrder::class);
    expect(app(LabStores::class)->writeBacks($env['workspace_id'], $order->id))->toHaveCount(1)
        ->and(app(LabStores::class)->writeBacks($env['workspace_id'])[0]['status'])->toBe('confirmed');
    Http::assertNothingSent();
});

it('is for staff with the lab permission only, and deleting an environment needs a fresh code', function (): void {
    $support = paSignIn(paUser(PlatformRole::Support));
    paAs($support)->getJson('/v1/admin/lab/scenarios')->assertForbidden();
    paAs($support)->postJson('/v1/admin/lab/environments', ['name' => 'x'])->assertForbidden();

    // not staff at all: the admin API doesn't exist
    $seller = ownerWithWorkspace();
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeaders($seller['headers'])->getJson('/v1/admin/lab/scenarios')->assertNotFound();

    $env = labEnv($this->admin);
    $this->travel(11)->minutes(); // signing in counted as a step-up; it's stale now
    paAs($this->admin)->deleteJson("/v1/admin/lab/environments/{$env['id']}")->assertUnauthorized()->assertJsonPath('code', 'step-up-required');

    $this->travel(30)->seconds(); // a new code, not the one used to sign in
    paAs($this->admin)->postJson('/v1/admin/step-up', ['code' => paCode($this->staff['secret'])])->assertOk();
    paAs($this->admin)->deleteJson("/v1/admin/lab/environments/{$env['id']}")->assertNoContent();

    expect(DB::table('workspaces')->where('id', $env['workspace_id'])->exists())->toBeFalse()
        ->and(LabEnvironment::query()->count())->toBe(0)
        ->and(LabRun::query()->count())->toBe(0);

    // and it never deletes a real workspace
    expect(fn () => app(SandboxWorkspaces::class)->delete($seller['workspace']))->toThrow(InvalidArgumentException::class);
    expect(DB::table('workspaces')->where('id', $seller['workspace'])->exists())->toBeTrue();
});

it('records every lab action in the platform audit log', function (): void {
    $env = labEnv($this->admin);
    labRun($this->admin, $env['id'], 'whatsapp.text_en');

    expect(DB::table('platform_audit_events')->whereIn('action', ['lab.environment.created', 'lab.run'])->pluck('action')->sort()->values()->all())
        ->toBe(['lab.environment.created', 'lab.run']);
});

/** Starts a check over the admin API and advances it like the queue would, until it finishes. */
function labCheck(array $headers, string $env, ?array $journeys = null): array
{
    Queue::fake([RunLabScenario::class, AdvanceLabCheck::class]);
    $id = paAs($headers)->postJson('/v1/admin/lab/checks', array_filter(['environment_id' => $env, 'journeys' => $journeys]))
        ->assertStatus(202)->assertJsonPath('data.status', 'queued')->json('data.id');
    for ($i = 0; $i < 30 && in_array(LabCheck::query()->find($id)?->status, [LabCheck::QUEUED, LabCheck::RUNNING], true); $i++) {
        app()->call([new AdvanceLabCheck($id), 'handle']);
    }

    return paAs($headers)->getJson("/v1/admin/lab/checks/{$id}")->assertOk()->json('data');
}

describe('journeys and the full check (#438)', function (): void {
    it('checks the full system: every journey, end to end, through the real intake', function (): void {
        $env = labEnv($this->admin);
        $check = labCheck($this->admin, $env['id']);

        expect($check['status'])->toBe('passed')
            ->and($check['passed'])->toBe(6)->and($check['failed'])->toBe(0)
            ->and(collect($check['journeys'])->pluck('status', 'journey')->all())->toBe([
                'shopify_cod_confirmed' => 'passed', 'easyorders_cod_confirmed' => 'passed', 'address_change' => 'passed',
                'no_answer' => 'passed', 'inbox' => 'passed', 'store_changes' => 'passed',
            ]);

        // every step is done, and each send links to its traced run
        $steps = collect($check['journeys'])->flatMap(fn (array $j) => $j['steps']);
        expect($steps->pluck('state')->unique()->values()->all())->toBe(['done'])
            ->and(LabRun::query()->where('check_id', $check['id'])->count())->toBe($steps->filter(fn (array $s) => str_starts_with($s['label'], 'Send'))->count());

        // what the confirmation journey proved: confirmed in Trik, written back only on paper
        $confirmed = collect($check['journeys'])->firstWhere('journey', 'shopify_cod_confirmed')['steps'];
        expect(end($confirmed)['detail'])->toContain('confirmed (recorded, not sent)')
            ->and(collect($check['journeys'])->firstWhere('journey', 'no_answer')['steps'][3]['detail'])->toContain('reminder(s), then escalated');
        Http::assertNothingSent();
    });

    it('fails a journey clearly and still runs the others', function (): void {
        $env = labEnv($this->admin);
        config(['trik.lab.step_timeout' => 0]); // waits fail at once instead of after 45 s
        inWs($env['workspace_id'], fn () => DB::table('confirmation_settings')->update(['enabled' => false])); // confirmation off

        $check = labCheck($this->admin, $env['id'], ['shopify_cod_confirmed', 'inbox']);
        $shopify = collect($check['journeys'])->firstWhere('journey', 'shopify_cod_confirmed');

        expect($check['status'])->toBe('failed')->and($check['passed'])->toBe(1)->and($check['failed'])->toBe(1)
            ->and($shopify['steps'][2]['state'])->toBe('failed')
            ->and($shopify['steps'][2]['detail'])->toStartWith('Timed out')
            ->and(collect($shopify['steps'])->slice(3)->pluck('state')->unique()->values()->all())->toBe(['skipped'])
            ->and(collect($check['journeys'])->firstWhere('journey', 'inbox')['status'])->toBe('passed');
    });

    it('runs one check at a time per environment, for lab staff only', function (): void {
        $env = labEnv($this->admin);
        Queue::fake([AdvanceLabCheck::class]);
        paAs($this->admin)->postJson('/v1/admin/lab/checks', ['environment_id' => $env['id']])->assertStatus(202);
        paAs($this->admin)->postJson('/v1/admin/lab/checks', ['environment_id' => $env['id']])->assertStatus(409)->assertJsonPath('code', 'lab-busy');
        paAs($this->admin)->postJson('/v1/admin/lab/checks', ['environment_id' => $env['id'], 'journeys' => ['nope']])->assertUnprocessable();
        paAs($this->admin)->getJson('/v1/admin/lab/journeys')->assertOk()->assertJsonCount(6, 'data');

        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->postJson('/v1/admin/lab/checks', ['environment_id' => $env['id']])->assertForbidden();
        paAs($support)->getJson('/v1/admin/lab/checks')->assertForbidden();
        expect(DB::table('platform_audit_events')->where('action', 'lab.check.started')->count())->toBe(1);
    });

    it('moves the confirmation clock only in a lab workspace', function (): void {
        $real = ownerWithWorkspace('Real seller');
        expect(fn () => inWs($real['workspace'], fn () => app(LabSetup::class)->fastForward((string) Str::uuid())))
            ->toThrow(InvalidArgumentException::class);
    });
});
