<?php

declare(strict_types=1);

use App\Support\Features\Features;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Platform\Application\Features\FeatureRules;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Domain\StarterSet;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;

require_once __DIR__.'/../PlatformHelpers.php';

/*
 * "Start a shop" (Trik HQ › a workspace › Start): the whole set on in one request, or which not and why; safe to repeat; who
 * wins stays as the rollout runbook says; the steps are the seller's own; "not possible yet" comes from the configuration.
 */

beforeEach(function (): void {
    // as in production: nothing of the set is on by the server's setting
    config(array_fill_keys(array_map(fn (string $f): string => "trik.features.{$f}", [...array_keys(StarterSet::all()), 'whatsapp_onboarding']), 'none'));
    $this->staff = paUser(PlatformRole::Admin);
    $this->admin = paSignIn($this->staff);
    $this->owner = ownerWithWorkspace('Dar Salma');
    $this->ws = $this->owner['workspace'];
    $this->url = "/v1/admin/workspaces/{$this->ws}/start";
});

/** @param array<string, mixed> $body */
function startShop(array $body = []): TestResponse
{
    return paAs(test()->admin)->postJson(test()->url, ['store' => 'easyorders', 'reason' => 'New shop, agreed on the call', ...$body]);
}

/** @return array<string, array<string, mixed>> */
function startItems(TestResponse $response): array
{
    return array_column($response->assertOk()->json('data.features'), null, 'feature');
}

/** @return array<string, array<string, mixed>> */
function startSteps(TestResponse $response): array
{
    return array_column($response->assertOk()->json('data.steps'), null, 'id');
}

/** Rules as staff set them, outside a request. */
function startRules(): FeatureRules
{
    app(StaffContext::class)->set((string) test()->staff['user']->id, PlatformRole::Admin, (string) test()->staff['user']->email, 1);

    return app(FeatureRules::class);
}

function startAudits(): int
{
    return Catalog::table('platform_audit_events')->where('action', 'flags.changed')->where('workspace_id', test()->ws)->count();
}

describe('turning the set on', function (): void {
    it('turns on the 13 features of a shop on EasyOrders in one request, each audited with the reason', function (): void {
        $fresh = startItems(paAs($this->admin)->getJson($this->url)->assertJsonPath('data.store', 'easyorders'));
        expect(array_keys($fresh))->toBe(array_keys(StarterSet::all()))
            ->and(array_filter(array_column($fresh, 'on')))->toBe([])
            ->and(array_column($fresh, 'can_turn_on'))->not->toContain(false);

        $response = startShop()->assertOk()->assertJsonPath('data.result', ['turned_on' => StarterSet::of('easyorders'), 'not_on' => []]);
        $items = startItems($response);
        expect(StarterSet::of('easyorders'))->toHaveCount(13);
        foreach (StarterSet::of('easyorders') as $feature) {
            expect($items[$feature])->toMatchArray(['on' => true, 'why' => null, 'reason' => 'New shop, agreed on the call', 'can_turn_on' => false])
                ->and(Features::enabled($feature, $this->ws))->toBeTrue();
        }
        expect($items['commerce_woocommerce']['on'])->toBeFalse();

        $audit = Catalog::table('platform_audit_events')->where('action', 'flags.changed')->where('workspace_id', $this->ws)->get();
        expect($audit)->toHaveCount(13)->and($audit->pluck('reason')->unique()->all())->toBe(['New shop, agreed on the call'])
            ->and($audit->pluck('actor')->unique()->all())->toBe([$this->staff['user']->email]);
        $first = json_decode((string) $audit[0]->data, true);
        expect($first)->toMatchArray(['before' => false, 'override' => true, 'after' => true, 'set' => 'easyorders']);
        // another shop has nothing of it
        expect(Features::enabled('commerce', ownerWithWorkspace('Other')['workspace']))->toBeFalse();
    });

    it('does nothing the second time, and only what is left after that', function (): void {
        startShop()->assertOk();
        startShop(['reason' => 'pressed again'])->assertOk()->assertJsonPath('data.result', ['turned_on' => [], 'not_on' => []]);
        expect(startAudits())->toBe(13);

        Catalog::transaction(function (): void {
            Catalog::table('workspace_features')->where('workspace_id', $this->ws)->where('feature', 'reports')->delete();
            Features::invalidate($this->ws);
        });
        startShop()->assertOk()->assertJsonPath('data.result.turned_on', ['reports']);
        expect(startAudits())->toBe(14);
    });

    it('starts each kind of shop with its own set, and remembers which', function (string $store): void {
        $on = startShop(['store' => $store])->assertOk()->assertJsonPath('data.result.not_on', [])->json('data.result.turned_on');
        expect($on)->toBe(StarterSet::of($store));
        paAs($this->admin)->getJson($this->url)->assertOk()->assertJsonPath('data.store', $store);
    })->with(StarterSet::STORES);

    it('leaves what the rules already give as it is: no override pins it', function (): void {
        startRules()->change('campaigns', ['state' => 'everyone'], 'launch');
        startRules()->change('reports', ['state' => 'picked'], 'pilot');
        startRules()->pick('reports', $this->ws, 'pilot shop');
        startShop()->assertOk()->assertJsonPath('data.result.not_on', []);
        expect(Catalog::table('workspace_features')->where('workspace_id', $this->ws)->whereIn('feature', ['campaigns', 'reports'])->count())->toBe(0)
            ->and(startAudits())->toBe(11);
    });

    it('needs the permission, a fresh code, a reason and a kind of shop we know', function (): void {
        paAs($this->admin)->postJson($this->url, ['store' => 'easyorders'])->assertUnprocessable()->assertJsonValidationErrorFor('reason');
        startShop(['store' => 'shopify'])->assertUnprocessable()->assertJsonValidationErrorFor('store');
        startShop(['store' => ['easyorders']])->assertUnprocessable();
        paAs($this->admin)->postJson('/v1/admin/workspaces/'.str()->uuid().'/start', ['store' => 'none', 'reason' => 'nobody'])->assertNotFound();
        paAs($this->admin)->getJson('/v1/admin/workspaces/nonsense/start')->assertNotFound();

        $support = paUser(PlatformRole::Support);
        $headers = paSignIn($support);
        paAs($headers)->getJson($this->url)->assertOk();
        paAs($headers)->postJson($this->url, ['store' => 'none', 'reason' => 'not mine to do'])->assertForbidden();

        inboxAs($this->owner['headers'])->postJson($this->url, ['store' => 'none', 'reason' => 'me'])->assertNotFound();
        inboxAs($this->owner['headers'])->getJson($this->url)->assertNotFound();
        $this->travel(11)->minutes(); // the sign-in's code is no longer fresh
        startShop()->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
        expect(startAudits())->toBe(0);
    });
});

describe('who wins', function (): void {
    it('keeps an emergency off, and the feature starts here when it is lifted', function (): void {
        startRules()->emergencyOff('campaigns', 'sends twice');
        $response = startShop()->assertOk()->assertJsonPath('data.result.not_on', ['campaigns']);
        expect($response->json('data.result.turned_on'))->toHaveCount(12)
            ->and(startItems($response)['campaigns'])->toMatchArray(['on' => false, 'why' => 'emergency', 'can_turn_on' => false, 'reason' => 'New shop, agreed on the call'])
            ->and(Features::enabled('campaigns', $this->ws))->toBeFalse();
        // nothing left to press, and pressing says the same
        startShop()->assertOk()->assertJsonPath('data.result', ['turned_on' => [], 'not_on' => ['campaigns']]);

        startRules()->emergencyLift('campaigns', 'fixed');
        expect(startItems(paAs($this->admin)->getJson($this->url))['campaigns'])->toMatchArray(['on' => true, 'why' => null]);
    });

    it('keeps what needs a stopped feature off with it, and brings it back with it', function (): void {
        startRules()->emergencyOff('risk', 'wrong scores');
        $items = startItems(startShop()->assertJsonPath('data.result.not_on', ['risk', 'risk_actions', 'deposits']));
        expect($items['risk']['why'])->toBe('emergency')
            ->and($items['risk_actions'])->toMatchArray(['why' => 'needs', 'detail' => 'risk', 'can_turn_on' => false])
            ->and($items['deposits'])->toMatchArray(['why' => 'needs', 'detail' => 'risk_actions', 'can_turn_on' => false]);
        startRules()->emergencyLift('risk', 'fixed');
        expect(Features::enabled('deposits', $this->ws))->toBeTrue();
    });

    it('never undoes what staff turned off for this shop, nor turns on what needs it', function (): void {
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/features/risk", ['enabled' => false, 'reason' => 'they asked for no scores'])->assertOk();
        $items = startItems(startShop()->assertJsonPath('data.result.not_on', ['risk', 'risk_actions', 'deposits']));
        expect($items['risk'])->toMatchArray(['why' => 'turned_off', 'reason' => 'they asked for no scores', 'can_turn_on' => false])
            ->and($items['risk_actions'])->toMatchArray(['why' => 'needs', 'detail' => 'risk', 'can_turn_on' => false])
            ->and($items['deposits'])->toMatchArray(['why' => 'needs', 'detail' => 'risk_actions', 'can_turn_on' => false])
            ->and(Catalog::table('workspace_features')->where('workspace_id', $this->ws)->whereIn('feature', ['risk_actions', 'deposits'])->count())->toBe(0);
    });

    it('counts an override whose end passed as none', function (): void {
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/features/risk", ['enabled' => false, 'reason' => 'for a day', 'ends_at' => now()->addDay()->toIso8601String()])->assertOk();
        $this->travel(2)->days();
        $this->admin = paSignIn($this->staff);
        startShop()->assertOk()->assertJsonPath('data.result.not_on', []);
        expect(Features::enabled('deposits', $this->ws))->toBeTrue();
    });

    it('gives away nothing that is sold by plan', function (): void {
        startRules()->change('campaigns', ['state' => 'plans', 'plans' => ['pro']], 'sold from today');
        $items = startItems(startShop()->assertJsonPath('data.result.not_on', ['campaigns']));
        expect($items['campaigns'])->toMatchArray(['on' => false, 'why' => 'not_in_plan', 'can_turn_on' => false]);
        // stopped at the same time: the button still leaves no override behind that would give it when the stop is lifted
        startRules()->emergencyOff('campaigns', 'sends twice');
        startShop()->assertOk();
        startRules()->emergencyLift('campaigns', 'fixed');
        expect(Features::enabled('campaigns', $this->ws))->toBeFalse();
    });

    it('turns on a feature whose rollout is paused, and says it is paused', function (): void {
        startRules()->change('campaigns', ['state' => 'everyone', 'percent' => 0], 'slowly');
        startRules()->pause('campaigns', 'look at the errors');
        $before = startItems(paAs($this->admin)->getJson($this->url));
        expect($before['campaigns'])->toMatchArray(['on' => false, 'paused' => true, 'can_turn_on' => true])->and($before['reports']['paused'])->toBeFalse();
        startShop()->assertOk()->assertJsonPath('data.result.not_on', []);
    });
});

it('keeps the others when one can not be saved, says which, and the same request finishes it', function (): void {
    $broken = true;
    $tried = 0;
    DB::connection(Catalog::connection()->getName())->beforeExecuting(function (string $sql, array $bindings) use (&$broken, &$tried): void {
        if ($broken && str_starts_with($sql, 'insert into "workspace_features"') && array_intersect(['order_checks', 'risk_actions'], $bindings) !== []) {
            $tried++;
            throw new RuntimeException('the connection was lost');
        }
    });

    $items = startItems(startShop()->assertJsonPath('data.result.not_on', ['order_checks', 'risk_actions', 'deposits']));
    expect($tried)->toBe(2)
        ->and($items['order_checks'])->toMatchArray(['on' => false, 'why' => 'not_saved', 'can_turn_on' => true])
        // what needs the one that failed waits for it, instead of being on without it
        ->and($items['deposits'])->toMatchArray(['on' => false, 'why' => 'needs', 'detail' => 'risk_actions', 'can_turn_on' => true])
        ->and($items['risk']['on'])->toBeTrue()
        ->and(startAudits())->toBe(10);

    $broken = false;
    startShop()->assertOk()->assertJsonPath('data.result', ['turned_on' => ['order_checks', 'risk_actions', 'deposits'], 'not_on' => []]);
    expect(startAudits())->toBe(13);
});

it('never undoes an off that a colleague made while the button was at work', function (): void {
    $crossed = false;
    DB::connection(Catalog::connection()->getName())->beforeExecuting(function (string $sql, array $bindings) use (&$crossed): void {
        // the page was read, and the colleague's change is saved before this one has the feature's lock
        if (! $crossed && str_contains($sql, 'pg_advisory_xact_lock') && in_array("workspace-feature:{$this->ws}:reports", $bindings, true)) {
            $crossed = true;
            Catalog::table('workspace_features')->insert(['workspace_id' => $this->ws, 'feature' => 'reports', 'enabled' => false, 'reason' => 'not for them', 'updated_at' => now()]);
            Features::invalidate($this->ws);
        }
    });
    $items = startItems(startShop()->assertJsonPath('data.result.not_on', ['reports']));
    expect($crossed)->toBeTrue()->and($items['reports'])->toMatchArray(['on' => false, 'why' => 'turned_off', 'reason' => 'not for them', 'can_turn_on' => false]);
});

it('asks WhatsApp with the shop\'s credentials only when somebody presses for it', function (): void {
    inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-START', ['api_key' => 'k']));
    $fake = app(FakeWhatsApp::class);
    $fake->templates = [];
    expect(startSteps(paAs($this->admin)->getJson($this->url))['template'])->toMatchArray(['state' => 'unknown', 'note' => 'not_asked']);
    startShop()->assertOk();
    paAs($this->admin)->getJson($this->url.'?check=everything')->assertUnprocessable();
    expect($fake->templateListings)->toBe(0);

    foreach (range(1, 3) as $_) {
        expect(startSteps(paAs($this->admin)->getJson($this->url.'?check=whatsapp'))['template'])->toMatchArray(['state' => 'todo', 'note' => null]);
    }
    expect($fake->templateListings)->toBe(1);
});

it('asks the databases the same few questions however much is on', function (): void {
    $this->freezeTime(); // a new second between two requests, and Sanctum writes when the token was last used: one more query
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $count = function () use (&$queries): int {
        paAs($this->admin)->getJson($this->url)->assertOk(); // the caches are warm
        $queries = 0;
        paAs($this->admin)->getJson($this->url)->assertOk();

        return $queries;
    };
    $fresh = $count();
    startShop(['store' => 'custom'])->assertOk();
    // two more: with the store connection on, the shop's stores are read
    expect($fresh)->toBeLessThan(25)->and($count())->toBeLessThanOrEqual($fresh + 2);
});

describe('the steps', function (): void {
    it('shows what a fresh shop has to do, and what each step waits for', function (): void {
        $steps = startSteps(paAs($this->admin)->getJson($this->url));
        expect(array_keys($steps))->toBe(['email', 'whatsapp', 'template', 'store', 'confirmation', 'first_order', 'team', 'two_factor'])
            ->and(array_column($steps, 'state', 'id'))->toBe(['email' => 'done', 'whatsapp' => 'todo', 'template' => 'todo', 'store' => 'off', 'confirmation' => 'todo', 'first_order' => 'todo', 'team' => 'todo', 'two_factor' => 'todo'])
            ->and(array_column($steps, 'waits_for', 'id'))->toBe(['email' => null, 'whatsapp' => 'features', 'template' => 'whatsapp', 'store' => 'features', 'confirmation' => 'template', 'first_order' => 'confirmation', 'team' => null, 'two_factor' => null])
            ->and($steps['email']['at'])->not->toBeNull()
            ->and($steps['team']['count'])->toBe(1);
        $after = startSteps(startShop());
        expect($after['whatsapp']['waits_for'])->toBeNull()->and($after['store'])->toMatchArray(['state' => 'todo', 'waits_for' => null]);
    });

    it('is the seller\'s own list: the same steps in the same states', function (): void {
        startShop()->assertOk();
        $seller = inboxAs($this->owner['headers'])->getJson('/v1/workspace/setup')->assertOk()->json('data');
        $staff = array_map(fn (array $s): array => ['id' => $s['id'], 'optional' => $s['optional'], 'state' => $s['state']], paAs($this->admin)->getJson($this->url)->json('data.steps'));
        expect($staff)->toBe($seller);
    });

    it('counts orders and says when, without a customer or an order in the answer', function (): void {
        startShop()->assertOk();
        inWs($this->ws, function (): void {
            Store::query()->create(['platform' => Platform::EasyOrders, 'shop_domain' => 'dar-salma.example.test', 'scopes' => '', 'status' => StoreStatus::Active, 'installed_at' => CarbonImmutable::parse('2026-12-20T09:00:00Z'), 'backfill' => ['status' => 'done']]);
            Order::factory()->create(['source' => 'easyorders', 'customer_name' => 'Laila Nabil', 'placed_at' => CarbonImmutable::parse('2026-12-24T10:00:00Z')]);
            Order::factory()->confirmed()->create(['source' => 'easyorders', 'placed_at' => CarbonImmutable::parse('2026-12-23T10:00:00Z'), 'confirmed_at' => CarbonImmutable::parse('2026-12-23T11:00:00Z')]);
            Order::factory()->confirmed()->create(['source' => 'chat', 'external_id' => null, 'placed_at' => CarbonImmutable::parse('2026-12-25T10:00:00Z'), 'confirmed_at' => CarbonImmutable::parse('2026-12-25T11:00:00Z')]);
        });
        $response = paAs($this->admin)->getJson($this->url);
        $steps = startSteps($response);
        expect($steps['store'])->toMatchArray(['state' => 'done', 'platforms' => ['easyorders'], 'count' => 2])
            ->and(strtotime((string) $steps['store']['last_at']))->toBe(strtotime('2026-12-24T10:00:00Z'))
            ->and($steps['first_order'])->toMatchArray(['state' => 'done', 'count' => 2])
            ->and(strtotime((string) $steps['first_order']['at']))->toBe(strtotime('2026-12-23T11:00:00Z'))
            ->and($response->getContent())->not->toContain('Laila')->not->toContain($this->owner['user']->email)
            ->and([$steps['store']['more'], $steps['first_order']['more']])->toBe([false, false]);
    });

    it('counts no further than 1,000 orders, however many a shop has', function (): void {
        startShop()->assertOk();
        $copies = fn (string $id, int $n, string $source) => inWs($this->ws, function () use ($id, $n, $source): void {
            $columns = implode(', ', array_map(fn (object $c): string => '"'.$c->column_name.'"', DB::select("select column_name from information_schema.columns where table_schema = 'public' and table_name = 'orders_orders' and is_generated = 'NEVER' and column_name not in ('id', 'external_id', 'placed_at')")));
            DB::statement("insert into orders_orders (id, external_id, placed_at, {$columns}) select uuidv7(), '{$source}-' || i, placed_at + i * interval '1 minute', {$columns} from orders_orders, generate_series(1, ?) i where id = ?", [$n, $id]);
        });
        [$store, $chat] = inWs($this->ws, function (): array {
            Store::query()->create(['platform' => Platform::EasyOrders, 'shop_domain' => 'dar-salma.example.test', 'scopes' => '', 'status' => StoreStatus::Active, 'installed_at' => now(), 'backfill' => ['status' => 'done']]);

            return [Order::factory()->confirmed()->create(['source' => 'easyorders', 'placed_at' => CarbonImmutable::parse('2026-12-01T10:00:00Z')])->id,
                Order::factory()->create(['source' => 'chat', 'external_id' => null, 'placed_at' => CarbonImmutable::parse('2026-12-10T10:00:00Z')])->id];
        });
        $copies($store, 999, 'easyorders');
        $steps = startSteps(paAs($this->admin)->getJson($this->url));
        expect($steps['store'])->toMatchArray(['count' => 1000, 'more' => false])->and($steps['first_order'])->toMatchArray(['count' => 1000, 'more' => false])->and($steps['first_order']['at'])->not->toBeNull();

        inWs($this->ws, fn () => Order::factory()->confirmed()->create(['source' => 'easyorders', 'placed_at' => CarbonImmutable::parse('2026-12-05T10:00:00Z')]));
        $steps = startSteps(paAs($this->admin)->getJson($this->url));
        expect($steps['store'])->toMatchArray(['count' => 1000, 'more' => true])->and(strtotime((string) $steps['store']['last_at']))->toBe(strtotime('2026-12-05T10:00:00Z'))
            ->and($steps['first_order'])->toMatchArray(['state' => 'done', 'count' => 1000, 'more' => true, 'at' => null]);

        $copies($chat, 1000, 'chat'); // the newest 1,000 are the shop's own
        expect(startSteps(paAs($this->admin)->getJson($this->url))['store'])->toMatchArray(['count' => 1000, 'more' => true, 'last_at' => null]);
    });
});

it('starts and reads a shop on its own shard', function (): void {
    useSecondShard();
    $before = config('shards.placement');
    try {
        config(['shards.placement' => 2]);
        $far = ownerWithWorkspace('Far Shop')['workspace'];
        expect(shardOf($far)->getName())->toBe('shard_2');
        $this->url = "/v1/admin/workspaces/{$far}/start";
        inWs($far, fn () => Order::factory()->confirmed()->create(['source' => 'easyorders']));
        startShop()->assertOk()->assertJsonPath('data.result.not_on', []);
        expect(startSteps(paAs($this->admin)->getJson($this->url))['first_order'])->toMatchArray(['state' => 'done', 'count' => 1])
            ->and(startSteps(paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/start"))['first_order']['count'])->toBe(0);
    } finally {
        config(['shards.placement' => $before]);
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) { // its rows are committed there: remove them
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});

describe('what the server is connected to', function (): void {
    it('says no to all of it on a server with nothing set, stand-ins included', function (): void {
        config(['whatsapp.providers.360dialog.partner_id' => null, 'commerce.shopify.client_id' => '', 'payments.paymob.enabled' => false, 'trik.couriers.bosta.enabled' => false,
            'commerce.sheets.client_id' => '', 'channels.meta.app_id' => null, 'media.scanner.clamav' => ['socket' => null, 'host' => '127.0.0.1'], 'ai.anthropic.api_key' => null]);
        $list = paAs($this->admin)->getJson($this->url)->assertOk()->json('data.connections');
        expect($list)->toBe(array_map(fn (string $id): array => ['id' => $id, 'ready' => false], ['whatsapp_onboarding', 'shopify', 'payments', 'couriers', 'google_sheets', 'social', 'media_scanner', 'ai']));
    });

    it('says yes as soon as its settings are there, and never what they are', function (string $id, array $settings, array $partly): void {
        config([...$settings, ...$partly]);
        $ready = fn (): array => array_column(paAs(test()->admin)->getJson(test()->url)->assertOk()->json('data.connections'), 'ready', 'id');
        expect($ready()[$id])->toBeFalse();
        config($settings);
        $response = paAs($this->admin)->getJson($this->url);
        expect(array_column($response->json('data.connections'), 'ready', 'id')[$id])->toBeTrue()
            ->and($response->getContent())->not->toContain('sekret');
    })->with([
        ['whatsapp_onboarding', ['whatsapp.onboarding.provider' => '360dialog', 'whatsapp.providers.360dialog.partner_id' => 'sekret-1', 'whatsapp.providers.360dialog.partner_api_key' => 'sekret-2'], ['whatsapp.providers.360dialog.partner_api_key' => '']],
        ['shopify', ['commerce.shopify.client_id' => 'sekret-1', 'commerce.shopify.client_secret' => 'sekret-2'], ['commerce.shopify.client_secret' => '', 'commerce.shopify.previous_client_secret' => '']],
        ['payments', ['payments.paymob.enabled' => true], ['payments.paymob.enabled' => false]],
        ['couriers', ['trik.couriers.bosta.enabled' => true], ['trik.couriers.bosta.enabled' => false]],
        ['google_sheets', ['commerce.sheets.driver' => 'google', 'commerce.sheets.client_id' => 'sekret-1', 'commerce.sheets.client_secret' => 'sekret-2'], ['commerce.sheets.client_secret' => '']],
        ['social', ['channels.meta.client' => 'graph', 'channels.meta.app_id' => 'sekret-1', 'channels.meta.app_secret' => 'sekret-2', 'channels.meta.login_config_id' => 'sekret-3', 'channels.meta.redirect_uri' => 'https://sekret.example.test', 'channels.meta.webhook_verify_token' => 'sekret-4'], ['channels.meta.webhook_verify_token' => null]],
        ['media_scanner', ['media.scanner.driver' => 'clamav', 'media.scanner.clamav.host' => 'sekret-host'], ['media.scanner.clamav.host' => '127.0.0.1', 'media.scanner.clamav.socket' => '']],
        ['ai', ['ai.provider' => 'anthropic', 'ai.anthropic.api_key' => 'sekret-1'], ['ai.provider' => 'none']],
    ]);
});
