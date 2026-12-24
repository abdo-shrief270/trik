<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use App\Support\Http\Problem;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Commerce\Application\DisconnectStore;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreApiKey;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderStats;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\StorePages\Application\StoreLimits;
use Modules\WhatsApp\Application\DisconnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

require_once dirname(__DIR__).'/StorePagesHelpers.php';

function approvedConfirmation(string $name, string $language = 'ar', string $status = 'approved', int $buttons = 3): Template
{
    return new Template($name, $language, $status, 'utility', [
        ['type' => 'BODY', 'text' => 'أهلاً {{1}} طلبك {{2}} بـ {{3}}'],
        ['type' => 'BUTTONS', 'buttons' => array_map(fn (int $i): array => ['type' => 'QUICK_REPLY', 'text' => ['تأكيد', 'تغيير حاجة', 'إلغاء'][$i]], range(0, $buttons - 1))],
    ]);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    config(['trik.features.commerce' => 'all', 'trik.features.commerce_woocommerce' => 'all', 'trik.features.store_pages' => 'all', 'trik.features.risk' => 'all']);
    $shop = confirmationWorkspace('Beit El Otn', ['reminder_after_minutes' => 120, 'escalate_after_minutes' => 120]);
    [$this->owner, $this->ws, $this->number] = [$shop['owner'], $shop['ws'], $shop['number']];
    [$this->store, $this->key] = pagesStore($this->ws);
});

describe('who may call', function (): void {
    it('is the store with its key: no key, a member, a forged or a revoked key get the same 401', function (): void {
        storePages($this->key, 'GET', 'summary')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        app('auth')->forgetGuards();
        $this->flushHeaders()->getJson('/v1/store-pages/summary')->assertUnauthorized()->assertJsonPath('code', 'invalid-store-credential');
        inboxAs($this->owner['headers'])->getJson('/v1/store-pages/summary')->assertUnauthorized();
        storePages('trk_live_00000000_'.Str::random(40), 'GET', 'summary')->assertUnauthorized();
        storePages('trk_live_x', 'GET', 'summary')->assertUnauthorized();

        inWs($this->ws, fn () => StoreApiKey::query()->update(['revoked_at' => now()]));
        storePages($this->key, 'GET', 'summary')->assertUnauthorized();
    });

    it('ends at once when the store is disconnected', function (): void {
        inWs($this->ws, fn () => app(DisconnectStore::class)->handle($this->store->id));
        storePages($this->key, 'GET', 'summary')->assertUnauthorized();
        storePages($this->key, 'GET', 'shopper/confirm-link?order=1041')->assertUnauthorized();
    });

    it('answers 404 where the pages, the store connection or the connector are off, and 423 when suspended', function (string $flag): void {
        config(["trik.features.{$flag}" => 'none']);
        foreach ([['GET', 'summary'], ['GET', 'settings'], ['PUT', 'settings'], ['POST', 'orders/lookup'], ['POST', 'orders/1041/send-again'], ['POST', 'test-message'], ['GET', 'shopper/confirm-link?order=1']] as [$method, $path]) {
            storePages($this->key, $method, $path)->assertNotFound()->assertJsonPath('code', 'not-found');
        }
    })->with(['store_pages', 'commerce', 'commerce_woocommerce', 'orders']);

    it('needs the scope of what it does', function (): void {
        [, $carts] = pagesStore($this->ws, 'old.example', ['carts:write']); // an install from before this release
        storePages($carts, 'GET', 'summary')->assertForbidden()->assertJsonPath('code', 'insufficient-scope');
        storePages($carts, 'GET', 'shopper/confirm-link?order=1')->assertForbidden();
        [, $read] = pagesStore($this->ws, 'read.example', ['pages:read']);
        storePages($read, 'GET', 'settings')->assertOk();
        storePages($read, 'PUT', 'settings', ['expected_revision' => 'x'])->assertForbidden();
        storePages($read, 'POST', 'orders/1/send-again', [], sendAgainKey())->assertForbidden();
        storePages($read, 'POST', 'test-message', ['phone' => '01012345678'], sendAgainKey())->assertForbidden();
    });

    it('limits each store, each address and wrong credentials', function (): void {
        config(['store_pages.store_requests_per_minute' => 2]);
        [, $other] = pagesStore($this->ws, 'other.example');
        storePages($this->key, 'GET', 'settings')->assertOk();
        storePages($this->key, 'GET', 'settings')->assertOk();
        storePages($this->key, 'GET', 'settings')->assertStatus(429)->assertJsonPath('code', 'rate-limited')->assertHeader('Retry-After');
        storePages($other, 'GET', 'settings')->assertOk();                                 // another store has its own count
        storePages($this->key, 'GET', 'shopper/confirm-link?order=1041')->assertOk();      // and so have the shoppers

        config(['store_pages.address_requests_per_minute' => 1]);
        storePages($other, 'GET', 'settings')->assertStatus(429);
        config(['store_pages.address_requests_per_minute' => 1000, 'store_pages.failures_per_minute' => 2]);
        storePages('trk_live_1', 'GET', 'summary')->assertUnauthorized();
        storePages('trk_live_2', 'GET', 'summary')->assertUnauthorized();
        storePages('trk_live_3', 'GET', 'summary')->assertStatus(429);
    });

    it('counts a try before it lets it through: many at once stay within the limit', function (): void {
        // another request of the same moment counted between this one's look and its own count
        RateLimiter::swap(new class(Cache::store()) extends Illuminate\Cache\RateLimiter
        {
            public function tooManyAttempts($key, $maxAttempts): bool
            {
                return false;
            }
        });
        StoreLimits::hit('race', 1, 60);
        expect(fn () => StoreLimits::hit('race', 1, 60))->toThrow(Problem::class);
    });

    it('is given only by a member who may do in the app what the key does, and where the pages are on', function (): void {
        $url = "/v1/commerce/stores/{$this->store->id}/api-keys";
        $role = inboxAs($this->owner['headers'])->postJson('/v1/workspace/roles', ['name' => 'Integrations', 'permissions' => ['commerce.stores.view', 'commerce.stores.manage']])->assertCreated()->json('data.id');
        $user = User::factory()->create();
        WorkspaceMember::query()->create(['workspace_id' => $this->ws, 'user_id' => $user->id, 'role' => WorkspaceRole::Agent, 'custom_role_id' => $role]);
        inboxAs($this->owner['headers'])->patchJson("/v1/workspace/members/{$user->id}", ['role' => 'custom', 'custom_role_id' => $role])->assertOk();
        $keys = ['headers' => ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, ResolveWorkspace::HEADER => $this->ws]];
        inboxAs($keys['headers'])->postJson($url, ['name' => 'x', 'scopes' => ['orders:write']])->assertCreated();
        inboxAs($keys['headers'])->postJson($url, ['name' => 'x', 'scopes' => ['pages:read']])->assertForbidden();
        inboxAs($keys['headers'])->postJson($url, ['name' => 'x', 'scopes' => ['orders:write', 'pages:write']])->assertForbidden();
        // nor by replacing a key that has them: the new key's secret would be theirs
        $id = inWs($this->ws, fn () => StoreApiKey::query()->where('store_id', $this->store->id)->whereJsonContains('scopes', 'pages:write')->sole()->id);
        inboxAs($keys['headers'])->postJson("{$url}/{$id}/rotate")->assertForbidden();

        inboxAs($this->owner['headers'])->postJson("{$url}/{$id}/rotate")->assertCreated()->assertJsonPath('data.scopes', ['pages:read', 'pages:write']);
        inboxAs($this->owner['headers'])->postJson($url, ['name' => 'x', 'scopes' => ['pages:read', 'pages:write']])->assertCreated();
        config(['trik.features.store_pages' => 'none']);
        inboxAs($this->owner['headers'])->postJson($url, ['name' => 'x', 'scopes' => ['pages:read']])->assertUnprocessable()->assertJsonStructure(['errors' => ['scopes']]);
        inboxAs($this->owner['headers'])->postJson($url, ['name' => 'x', 'scopes' => ['orders:write']])->assertCreated();
    });
});

describe('the day', function (): void {
    it('has the numbers of the reports and the board, for this store only', function (): void {
        $confirmed = storeOrder($this->ws, $this->store, '1040', '01012345670');
        $agent = storeOrder($this->ws, $this->store, '1041', '01012345671');
        $call = storeOrder($this->ws, $this->store, '1042', '01012345672');
        $cancelled = storeOrder($this->ws, $this->store, '1043', '01012345673', price: 137000);
        storeOrder($this->ws, $this->store, '1044', '01012345674');
        storeOrder($this->ws, $this->store, '1045', '01012345675', 'prepaid');
        storeOrder($this->ws, $this->store, '1030', '01012345676', placedAt: now()->subDays(3));
        // a second store of the same workspace, with the same order number
        [$second, $secondKey] = pagesStore($this->ws, 'second.example');
        $elsewhere = storeOrder($this->ws, $second, '1041', '01012345677');

        inWs($this->ws, function () use ($confirmed, $agent, $call, $cancelled, $elsewhere): void {
            $manage = app(ManageOrder::class);
            $manage->moveById($confirmed, OrderStatus::Confirmed, null, 'whatsapp');
            $manage->moveById($agent, OrderStatus::Confirmed, null, 'agent');
            $manage->markNeedsCall($call, 'no_reply', null);
            $manage->markNeedsCall($elsewhere, 'no_reply', null);
            $manage->moveById($cancelled, OrderStatus::Cancelled, null, 'whatsapp', null, CancelReason::CustomerCancelled);
        });

        $r = storePages($this->key, 'GET', 'summary')->assertOk();
        $r->assertJsonPath('data.numbers.cod_orders', 5)
            ->assertJsonPath('data.numbers.confirmed', 2)
            ->assertJsonPath('data.numbers.confirmed_without_agent', 1)
            ->assertJsonPath('data.numbers.needs_call', 1)
            ->assertJsonPath('data.numbers.cancelled_before_shipping', 1)
            ->assertJsonPath('data.numbers.cancelled_amount', ['amount' => 142000, 'currency' => 'EGP', 'text' => ['ar' => '1,420 ج.م', 'en' => 'EGP 1,420']])
            ->assertJsonCount(1, 'data.needs_call')
            ->assertJsonPath('data.needs_call.0.external_id', '1042')
            ->assertJsonPath('data.needs_call.0.number', '#1042')
            ->assertJsonPath('data.needs_call.0.reason', ['code' => 'no_reply', 'label' => ['ar' => 'مردش', 'en' => 'No reply']]);
        expect($r->json('data.numbers.oldest_needs_call_at'))->not->toBeNull()
            ->and($r->getContent())->not->toContain('0101234567')->not->toContain('20101234567'); // no customer's phone

        // one definition: with both stores together they are the app's own report and board
        $both = storePages($secondKey, 'GET', 'summary')->assertOk()->json('data.numbers');
        $board = inboxAs($this->owner['headers'])->getJson('/v1/orders/board?stage=needs_call')->assertOk()->json('counts');
        $today = now('Africa/Cairo');
        $report = inWs($this->ws, fn () => app(OrderStats::class)->period($today->copy()->startOfDay()->utc(), $today->copy()->addDay()->startOfDay()->utc()));
        expect($both['needs_call'] + $r->json('data.numbers.needs_call'))->toBe($board['needs_call'])
            ->and($both['cod_orders'] + $r->json('data.numbers.cod_orders'))->toBe($report['placed'])
            ->and($both['confirmed'] + $r->json('data.numbers.confirmed'))->toBe($report['confirmed'])
            ->and($both['cancelled_before_shipping'] + $r->json('data.numbers.cancelled_before_shipping'))->toBe($report['cancelled']);
    });

    it("follows the shop's own day", function (): void {
        Carbon::setTestNow('2026-12-23 21:30:00'); // 23:30 in Cairo
        storeOrder($this->ws, $this->store, '1', placedAt: Carbon::parse('2026-12-23 21:00:00'));
        storeOrder($this->ws, $this->store, '2', '01012345679', placedAt: Carbon::parse('2026-12-22 21:59:00')); // the day before
        storePages($this->key, 'GET', 'summary')->assertOk()->assertJsonPath('data.date', '2026-12-23')->assertJsonPath('data.numbers.cod_orders', 1);
        Carbon::setTestNow('2026-12-23 22:01:00'); // past midnight there
        storePages($this->key, 'GET', 'summary')->assertOk()->assertJsonPath('data.date', '2026-12-24')->assertJsonPath('data.numbers.cod_orders', 0);
    });

    it('says what is connected, what waits and what is left to set up', function (): void {
        inWs($this->ws, fn () => $this->number->forceFill(['display_phone_number' => '+20 10 1234 5678', 'quality_rating' => 'GREEN'])->save());
        storePages($this->key, 'GET', 'summary')->assertOk()
            ->assertJsonPath('data.connection.whatsapp', ['status' => 'connected', 'number' => '+20 10 1234 5678', 'quality' => 'good', 'disconnected_at' => null])
            ->assertJsonPath('data.connection.automatic_confirmation', true)
            ->assertJsonPath('data.connection.waiting_orders', 0)
            ->assertJsonPath('data.connection.needs_call_after', 240)
            ->assertJsonPath('data.setup', ['store' => true, 'whatsapp' => true, 'message' => true, 'test' => false])
            ->assertJsonPath('data.app_url', config('app.frontend_url').'/')
            ->assertJsonPath('data.carts', null);

        Carbon::setTestNow('2026-12-24 08:42:00');
        inWs($this->ws, fn () => app(DisconnectNumber::class)->handle($this->number->id));
        storeOrder($this->ws, $this->store, '1050');
        storeOrder($this->ws, $this->store, '1051', '01012345679');
        [$second] = pagesStore($this->ws, 'second.example');
        storeOrder($this->ws, $second, '1052', '01012345671');
        storePages($this->key, 'GET', 'summary')->assertOk()
            ->assertJsonPath('data.connection.whatsapp', ['status' => 'disconnected', 'number' => '+20 10 1234 5678', 'quality' => null, 'disconnected_at' => '2026-12-24T08:42:00+00:00'])
            ->assertJsonPath('data.connection.waiting_orders', 2)
            ->assertJsonPath('data.setup.whatsapp', false);
        storePages($this->key, 'POST', 'orders/lookup', ['external_ids' => ['1050']])->assertOk()->assertJsonPath('data.0.confirmation.state', 'waiting_number');
    });

    it('counts the carts left behind this week and the ones that came back', function (): void {
        $cart = fn (string $id, string $status, int $startedMinutesAgo, int $updatedMinutesAgo, ?string $store = null): bool => inWs($this->ws, fn (): bool => DB::table('commerce_carts')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'store_id' => $store ?? $this->store->id, 'external_id' => $id, 'phone' => '201012345678', 'status' => $status,
            'completed_at' => $status === 'open' ? null : now()->subMinutes($updatedMinutesAgo), 'source_updated_at' => now()->subMinutes($updatedMinutesAgo), 'created_at' => now()->subMinutes($startedMinutesAgo),
        ]));
        $cart('left', 'open', 300, 200);
        $cart('filling', 'open', 5, 2);
        $cart('straight', 'completed', 12, 4);
        $cart('back', 'completed', 600, 30);
        $cart('old', 'open', 60 * 24 * 9, 60 * 24 * 9);
        [$second] = pagesStore($this->ws, 'second.example');
        $cart('theirs', 'open', 300, 200, $second->id);
        storePages($this->key, 'GET', 'summary')->assertOk()->assertJsonPath('data.carts', ['left' => 2, 'recovered' => 1]);
    });
});

describe('orders', function (): void {
    it('says where each stands, only for its own', function (): void {
        $mona = storeOrder($this->ws, $this->store, '1041');
        storeOrder($this->ws, $this->store, '1042', '01012345671');
        $call = storeOrder($this->ws, $this->store, '1043', '01012345672');
        $gone = storeOrder($this->ws, $this->store, '1044', '01012345673');
        storeOrder($this->ws, $this->store, '1045', '01012345674', 'prepaid');
        [$second] = pagesStore($this->ws, 'second.example');
        storeOrder($this->ws, $second, '1046', '01012345675');
        $stranger = ownerWithWorkspace('Other shop');
        [$theirs, $theirKey] = pagesStore($stranger['workspace'], 'stranger.example');
        storeOrder($stranger['workspace'], $theirs, '1047');

        Carbon::setTestNow(now('Africa/Cairo')->setTime(12, 32)->utc());
        inWs($this->ws, function () use ($mona, $call, $gone): void {
            $manage = app(ManageOrder::class);
            $manage->moveById($mona, OrderStatus::Confirmed, null, 'whatsapp');
            $manage->markNeedsCall($call, 'not_on_whatsapp', null);
            $manage->moveById($gone, OrderStatus::Cancelled, null, 'whatsapp', null, CancelReason::CustomerCancelled);
            Order::query()->whereKey($mona)->update(['risk_score' => 18, 'address_confidence' => 96]);
        });

        $r = storePages($this->key, 'POST', 'orders/lookup', ['external_ids' => ['1041', '1042', '1043', '1044', '1045', '1046', '1047', '9999']])->assertOk()->json('data');
        expect(array_column($r, 'external_id'))->toBe(['1041', '1042', '1043', '1044', '1045', '1046', '1047', '9999'])
            ->and(array_map(fn (array $o): ?string => $o['confirmation']['state'] ?? null, $r))->toBe(['confirmed', 'waiting', 'needs_call', 'cancelled_by_customer', 'paid_online', null, null, null])
            ->and($r[0]['confirmation'])->toMatchArray(['tone' => 'confirmed', 'label' => ['ar' => "Trik'd ✓", 'en' => "Trik'd ✓"], 'by' => 'customer', 'detail' => ['ar' => 'التأكيد من Mona على WhatsApp، 12:32', 'en' => 'Mona confirmed on WhatsApp, 12:32']])
            ->and($r[0]['risk'])->toMatchArray(['band' => 'low', 'score' => 18, 'label' => ['ar' => 'قليل', 'en' => 'Low']])
            ->and($r[0]['address'])->toBe(['state' => 'clear', 'score' => 96, 'label' => ['ar' => 'واضح', 'en' => 'Clear']])
            ->and($r[0]['can_send_again'])->toBeFalse()
            ->and($r[0]['chat_url'])->toStartWith(config('app.frontend_url').'/')
            ->and($r[2]['reason']['label']['en'])->toBe('Not on WhatsApp')
            ->and($r[2]['can_send_again'])->toBeTrue()
            ->and($r[5])->toBe(['external_id' => '1046', 'found' => false]) // another store of the same workspace
            ->and($r[6])->toBe(['external_id' => '1047', 'found' => false]) // another workspace
            ->and($r[7])->toBe(['external_id' => '9999', 'found' => false]) // nobody's: the same answer
            ->and(json_encode($r))->not->toContain('0101234567')->not->toContain('التحرير'); // no phone, no address
        storePages($theirKey, 'POST', 'orders/lookup', ['external_ids' => ['1047', '1041']])->assertOk()->assertJsonPath('data.0.found', true)->assertJsonPath('data.1.found', false);
    });

    it("counts what the customer did at the door with this store's orders only", function (): void {
        [$second] = pagesStore($this->ws, 'second.example');
        foreach (['1', '2', '3'] as $id) {
            $o = storeOrder($this->ws, $id === '3' ? $second : $this->store, $id);
            inWs($this->ws, fn () => Order::query()->whereKey($o)->update(['status' => $id === '2' ? 'returned' : 'delivered']));
        }
        $open = storeOrder($this->ws, $this->store, '4');
        inWs($this->ws, fn () => Order::query()->whereKey($open)->update(['risk_score' => 40]));
        storePages($this->key, 'POST', 'orders/lookup', ['external_ids' => ['4']])->assertOk()
            ->assertJsonPath('data.0.risk.detail', ['ar' => 'استلم 1 من آخر طلبين', 'en' => 'Accepted 1 of the last 2 orders']);
    });

    it('takes a page of ids in a fixed number of queries, and refuses more or junk', function (): void {
        $ids = [];
        foreach (range(1, 12) as $i) {
            storeOrder($this->ws, $this->store, $ids[] = (string) (2000 + $i), '010123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        }
        $count = function (array $ids): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            storePages($this->key, 'POST', 'orders/lookup', ['external_ids' => $ids])->assertOk();

            return count(DB::getQueryLog());
        };
        $count([$ids[0]]); // warms the caches
        expect($count($ids))->toBe($count([$ids[0]]));

        storePages($this->key, 'POST', 'orders/lookup', ['external_ids' => array_map(strval(...), range(1, 51))])->assertUnprocessable();
        storePages($this->key, 'POST', 'orders/lookup', ['external_ids' => ["1' or 1=1"]])->assertUnprocessable();
        storePages($this->key, 'POST', 'orders/lookup', ['external_ids' => []])->assertUnprocessable();
    });

    it("sends the confirmation again as the board's reminder does, once per key, and says who asked in the audit log", function (): void {
        $order = storeOrder($this->ws, $this->store, '1041');
        $sent = fn (): int => inWs($this->ws, fn (): int => Message::query()->count());
        expect($sent())->toBe(1);

        storePages($this->key, 'POST', 'orders/1041/send-again')->assertStatus(400)->assertJsonPath('code', 'idempotency-key-missing');
        $once = sendAgainKey();
        storePages($this->key, 'POST', 'orders/1041/send-again', [], $once)->assertStatus(202)->assertJsonPath('data.result', 'sent');
        storePages($this->key, 'POST', 'orders/1041/send-again', [], $once)->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true');
        expect($sent())->toBe(2);
        $audit = json_decode((string) auditRow($this->ws, 'commerce.page_sent_again')->data, true);
        expect($audit)->toMatchArray(['store_id' => $this->store->id, 'channel' => 'woocommerce', 'order_id' => $order, 'result' => 'sent'])
            ->and($audit['actor']['type'])->toBe('store_key')->and($audit['actor']['label'])->toBe(substr($this->key, 0, 17))
            ->and(json_encode($audit))->not->toContain($this->key);

        inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order, OrderStatus::Confirmed, null, 'agent'));
        storePages($this->key, 'POST', 'orders/1041/send-again', [], sendAgainKey())->assertStatus(202)->assertJsonPath('data.result', 'skipped');
        expect($sent())->toBe(2);
        storePages($this->key, 'POST', 'orders/1041/send-again', [], sendAgainKey())->assertStatus(202);
        storePages($this->key, 'POST', 'orders/1041/send-again', [], sendAgainKey())->assertStatus(429); // 3 an hour for one order
    });

    it("cannot send for another store's order", function (): void {
        [$second] = pagesStore($this->ws, 'second.example');
        storeOrder($this->ws, $second, '1046');
        storePages($this->key, 'POST', 'orders/1046/send-again', [], sendAgainKey())->assertNotFound()->assertJsonPath('code', 'order-not-found');
        storePages($this->key, 'POST', 'orders/none/send-again', [], sendAgainKey())->assertNotFound()->assertJsonPath('code', 'order-not-found');
    });

    it('stops a key that makes Trik write to everyone', function (): void {
        config(['store_pages.send_again_per_store_hour' => 1]);
        storeOrder($this->ws, $this->store, '1');
        storeOrder($this->ws, $this->store, '2', '01012345679');
        storePages($this->key, 'POST', 'orders/1/send-again', [], sendAgainKey())->assertStatus(202);
        storePages($this->key, 'POST', 'orders/2/send-again', [], sendAgainKey())->assertStatus(429);
    });
});

describe('settings', function (): void {
    beforeEach(function (): void {
        app(FakeWhatsApp::class)->templates = [approvedConfirmation('order_confirmation'), approvedConfirmation('order_confirmation_en', 'en'), approvedConfirmation('no_buttons', buttons: 1), approvedConfirmation('in_review', status: 'pending')];
    });

    it("are the app's own: read, changed and checked in one place", function (): void {
        $now = storePages($this->key, 'GET', 'settings')->assertOk();
        $now->assertJsonPath('data.enabled', true)->assertJsonPath('data.template', 'order_confirmation')->assertJsonPath('data.language', 'ar')
            ->assertJsonPath('data.remind_after', 120)->assertJsonPath('data.needs_call_after', 240)->assertJsonPath('data.quiet_hours', null)
            ->assertJsonPath('data.tag_when_confirmed', true)->assertJsonPath('data.cancel_in_store', null)
            ->assertJsonPath('data.options.templates.*.name', ['order_confirmation', 'order_confirmation_en'])
            ->assertJsonPath('data.options.templates.0.label', ['ar' => 'تأكيد الطلب، عربي', 'en' => 'Order confirmation, Arabic'])
            ->assertJsonPath('data.options.templates.0.buttons', ['تأكيد', 'تغيير حاجة', 'إلغاء']);

        $after = storePages($this->key, 'PUT', 'settings', ['expected_revision' => $now->json('data.revision'), 'remind_after' => 60, 'needs_call_after' => 240, 'quiet_hours' => ['from' => '22:00', 'to' => '09:00'], 'tag_when_confirmed' => false])->assertOk();
        expect($after->json('data.revision'))->not->toBe($now->json('data.revision'));
        inboxAs($this->owner['headers'])->getJson('/v1/confirmation/settings')->assertOk()
            ->assertJsonPath('data.reminder_after_minutes', 60)->assertJsonPath('data.escalate_after_minutes', 180)->assertJsonPath('data.max_reminders', 1)
            ->assertJsonPath('data.ladder', ['quiet_hours' => '22:00-09:00', 'stop_on_reply' => true]);
        expect(inWs($this->ws, fn () => Store::query()->findOrFail($this->store->id)->setting('write_status')))->toBeFalse()
            ->and(inWs($this->ws, fn () => Store::query()->findOrFail($this->store->id)->setting('write_address')))->toBeTrue();
        $audit = json_decode((string) auditRow($this->ws, 'commerce.page_settings_changed')->data, true);
        expect($audit['changed'])->toBe(['remind_after', 'quiet_hours', 'tag_when_confirmed'])->and($audit['channel'])->toBe('woocommerce');

        // no reminder at all, and back
        $r = storePages($this->key, 'PUT', 'settings', ['expected_revision' => $after->json('data.revision'), 'remind_after' => null])->assertOk()->assertJsonPath('data.remind_after', null)->assertJsonPath('data.needs_call_after', 240)->json('data.revision');
        storePages($this->key, 'PUT', 'settings', ['expected_revision' => $r, 'remind_after' => 30, 'template' => 'order_confirmation_en', 'language' => 'en'])->assertOk()->assertJsonPath('data.remind_after', 30)->assertJsonPath('data.template', 'order_confirmation_en');
    });

    it('refuses a change over somebody else\'s: 409 with the settings now', function (): void {
        $seen = storePages($this->key, 'GET', 'settings')->json('data.revision');
        inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['reminder_after_minutes' => 30])->assertOk();
        storePages($this->key, 'PUT', 'settings', ['expected_revision' => $seen, 'enabled' => false])->assertStatus(409)
            ->assertJsonPath('code', 'settings-changed')->assertJsonPath('current.remind_after', 30)->assertJsonPath('current.enabled', true);
        $now = storePages($this->key, 'GET', 'summary')->json('data.settings_revision'); // the switch on the day's page
        storePages($this->key, 'PUT', 'settings', ['expected_revision' => $now, 'enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        storePages($this->key, 'GET', 'summary')->assertOk()->assertJsonPath('data.connection.automatic_confirmation', false);
    });

    it('takes nothing else, and says what is wrong by its own field names', function (array $change, string $field): void {
        $rev = storePages($this->key, 'GET', 'settings')->json('data.revision');
        storePages($this->key, 'PUT', 'settings', ['expected_revision' => $rev, ...$change])->assertUnprocessable()->assertJsonStructure(['errors' => [$field]]);
        storePages($this->key, 'GET', 'settings')->assertJsonPath('data.revision', $rev);
    })->with([
        'a reminder too soon' => [['remind_after' => 1], 'remind_after'],
        'a call before the reminder' => [['remind_after' => 240, 'needs_call_after' => 120], 'needs_call_after'],
        'a template Meta did not approve' => [['template' => 'in_review'], 'template'],
        'a template without the buttons' => [['template' => 'no_buttons'], 'template'],
        'quiet hours that are not hours' => [['quiet_hours' => ['from' => '25:00', 'to' => '09:00']], 'quiet_hours.from'],
        'a switch WooCommerce has no use for' => [['cancel_in_store' => true], 'cancel_in_store'],
        'a setting that stays in Trik' => [['confirmed_reply' => 'x'], 'confirmed_reply'],
        'risk actions' => [['risk_actions' => ['hold_at' => 1]], 'risk_actions'],
        'a word for a switch' => [['enabled' => 'yes'], 'enabled'],
    ]);

    it('checks a template in its language, whatever is known already, and names the errors as this page does', function (): void {
        app(FakeWhatsApp::class)->templates = [approvedConfirmation('order_confirmation'), approvedConfirmation('two_languages'), approvedConfirmation('two_languages', 'en', buttons: 1)];
        $rev = storePages($this->key, 'GET', 'settings')->json('data.revision');
        $put = fn (array $change) => storePages($this->key, 'PUT', 'settings', ['expected_revision' => $rev, ...$change]);
        Cache::flush(); // nobody looked at the list lately
        $put(['language' => 'en'])->assertUnprocessable()->assertJsonStructure(['errors' => ['language']]);
        $put(['template' => 'two_languages', 'language' => 'en'])->assertUnprocessable()->assertJsonStructure(['errors' => ['language']]); // no buttons in English

        inWs($this->ws, fn () => ConfirmationSettings::current()->fill(['enabled' => false, 'template_name' => null])->save());
        $rev = storePages($this->key, 'GET', 'settings')->json('data.revision');
        storePages($this->key, 'PUT', 'settings', ['expected_revision' => $rev, 'enabled' => true])->assertUnprocessable()->assertJsonStructure(['errors' => ['template']])->assertJsonMissingPath('errors.template_name');
    });

    it('never asks WhatsApp while it holds the settings, and not at all for a change that is too late', function (): void {
        $rev = storePages($this->key, 'GET', 'settings')->json('data.revision');
        Cache::flush();
        $level = DB::transactionLevel();
        $during = [];
        Event::listen(function (KeyWritten $e) use (&$during): void { // the list is kept right after it was read
            if (str_ends_with($e->key, ':confirmation')) {
                $during[] = DB::transactionLevel();
            }
        });
        storePages($this->key, 'PUT', 'settings', ['expected_revision' => 'old', 'template' => 'order_confirmation_en', 'language' => 'en'])->assertStatus(409);
        // (the 409 shows the settings now, with the choices: read after the lock too)
        expect($during === [] ? $level : max($during))->toBe($level);
        [$during] = [[], Cache::flush()];
        storePages($this->key, 'PUT', 'settings', ['expected_revision' => $rev, 'template' => 'order_confirmation_en', 'language' => 'en'])->assertOk();
        expect($during)->not->toBeEmpty()->and(max($during))->toBe($level);
    });

    it('needs the revision', function (): void {
        storePages($this->key, 'PUT', 'settings', ['enabled' => false])->assertUnprocessable()->assertJsonStructure(['errors' => ['expected_revision']]);
    });

    it('has the switch to cancel in Shopify, where it exists', function (): void {
        [, $key] = pagesStore($this->ws, 'beit.myshopify.com', platform: Platform::Shopify);
        $rev = storePages($key, 'GET', 'settings')->assertOk()->assertJsonPath('data.cancel_in_store', false)->json('data.revision');
        storePages($key, 'PUT', 'settings', ['expected_revision' => $rev, 'cancel_in_store' => true])->assertOk()->assertJsonPath('data.cancel_in_store', true)->assertJsonPath('data.tag_when_confirmed', true);
    });
});

describe('a test message', function (): void {
    it('goes to the phone given, a few times an hour, and finishes the set-up', function (): void {
        inWs($this->ws, fn () => $this->number->forceFill(['webhook_verified_at' => null])->save());
        storePages($this->key, 'POST', 'test-message', ['phone' => 'nope'], sendAgainKey())->assertUnprocessable()->assertJsonStructure(['errors' => ['phone']]);
        storePages($this->key, 'POST', 'test-message', ['phone' => '01099999999'], sendAgainKey())->assertStatus(202)->assertJsonPath('data.test', false);
        expect(inWs($this->ws, fn () => Message::query()->sole()->contact_phone))->toBe('201099999999')
            ->and((string) auditRow($this->ws, 'commerce.page_test_sent')->data)->not->toContain('1099999999');
        storePages($this->key, 'GET', 'summary')->assertOk()->assertJsonPath('data.setup.test', true);

        foreach (range(1, 3) as $i) {
            storePages($this->key, 'POST', 'test-message', ['phone' => '01099999999'], sendAgainKey())->assertStatus(202);
        }
        storePages($this->key, 'POST', 'test-message', ['phone' => '01099999999'], sendAgainKey())->assertStatus(429); // the junk phone counted too
    });

    it('needs a connected number', function (): void {
        inWs($this->ws, fn () => app(DisconnectNumber::class)->handle($this->number->id));
        storePages($this->key, 'POST', 'test-message', ['phone' => '01099999999'], sendAgainKey())->assertStatus(409)->assertJsonPath('code', 'whatsapp-not-connected');
    });
});
