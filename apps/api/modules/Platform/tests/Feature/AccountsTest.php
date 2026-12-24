<?php

declare(strict_types=1);

use App\Support\Cache\Generational;
use App\Support\Features\Features;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;
use Modules\Identity\Infrastructure\Notifications\QueuedVerifyEmail;
use Modules\Platform\Application\AccountActions;
use Modules\Platform\Domain\PlatformRole;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Tests\TestCase;

require_once __DIR__.'/../PlatformHelpers.php';

beforeEach(function (): void {
    $this->staff = paUser(PlatformRole::Admin);
    $this->admin = paSignIn($this->staff);
    $this->seller = ownerWithWorkspace('Laila Store');
    $this->number = app(TenantContext::class)->run($this->seller['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-L', ['api_key' => 'secret-api-key']));
    deliver($this->number, customerWrites(text: 'عنواني ١٢ شارع التحرير'));
});

/** As the seller, in their workspace. */
function asSeller(array $seller): TestCase
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($seller['headers']);
}

describe('feature flags in the database (#422)', function (): void {
    it('overrides the config default per workspace, on and off, and back to the default', function (): void {
        $ws = $this->seller['workspace'];
        config(['trik.features.commerce' => 'none', 'trik.features.inbox' => 'all']);
        asSeller($this->seller)->getJson('/v1/commerce/stores')->assertNotFound();

        paAs($this->admin)->putJson("/v1/admin/workspaces/{$ws}/features/commerce", ['enabled' => true, 'reason' => 'pilot week 1'])
            ->assertOk()->assertJsonFragment(['feature' => 'commerce', 'enabled' => true, 'source' => 'override', 'default' => false]);
        asSeller($this->seller)->getJson('/v1/commerce/stores')->assertOk(); // no waiting for a cache to expire

        paAs($this->admin)->putJson("/v1/admin/workspaces/{$ws}/features/inbox", ['enabled' => false, 'reason' => 'abuse report #12'])->assertOk();
        asSeller($this->seller)->getJson('/v1/inbox/conversations')->assertNotFound(); // an override beats 'all' too

        paAs($this->admin)->putJson("/v1/admin/workspaces/{$ws}/features/commerce", ['enabled' => null, 'reason' => 'pilot over'])
            ->assertOk()->assertJsonFragment(['feature' => 'commerce', 'enabled' => false, 'source' => 'default']);
        asSeller($this->seller)->getJson('/v1/commerce/stores')->assertNotFound();

        $audit = Catalog::table('platform_audit_events')->where('action', 'flags.changed')->orderBy('at')->get();
        expect($audit)->toHaveCount(3)
            ->and(json_decode($audit[0]->data, true))->toMatchArray(['feature' => 'commerce', 'before' => false, 'override' => true, 'after' => true])
            ->and($audit[0]->reason)->toBe('pilot week 1')
            ->and($audit[0]->workspace_id)->toBe($ws);
    });

    it('reads through a shared cache that every change clears', function (): void {
        $ws = $this->seller['workspace'];
        config(['trik.features.risk' => 'none']);
        expect(Features::enabled('risk', $ws))->toBeFalse()
            ->and(Cache::has(Generational::dataKey('features-v2', $ws, Generational::generation('features-v2', $ws))))->toBeTrue();

        Catalog::table('workspace_features')->insert(['workspace_id' => $ws, 'feature' => 'risk', 'enabled' => true, 'reason' => 'x']);
        expect(Features::enabled('risk', $ws))->toBeFalse(); // cached: a direct write isn't seen…
        Features::forget($ws);
        expect(Features::enabled('risk', $ws))->toBeTrue(); // …until the cache is cleared, which every change does
    });

    it('needs the flags permission, a reason, a known feature and a fresh code', function (): void {
        $ws = $this->seller['workspace'];
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$ws}/features/commerce", ['enabled' => true])->assertUnprocessable();
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$ws}/features/teleport", ['enabled' => true, 'reason' => 'why not'])->assertNotFound();
        paAs($this->admin)->putJson('/v1/admin/workspaces/'.Str::uuid().'/features/commerce', ['enabled' => true, 'reason' => 'x x x'])->assertNotFound();

        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->putJson("/v1/admin/workspaces/{$ws}/features/commerce", ['enabled' => true, 'reason' => 'pilot'])->assertForbidden();
        paAs($support)->getJson("/v1/admin/workspaces/{$ws}")->assertOk(); // support may look, not change

        $this->travel(11)->minutes();
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$ws}/features/commerce", ['enabled' => true, 'reason' => 'pilot'])
            ->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
    });
});

describe('viewing (#419, #420)', function (): void {
    it('gives the overview without lab workspaces', function (): void {
        $before = paAs($this->admin)->getJson('/v1/admin/overview')->assertOk()->json('data');
        expect($before['numbers_active'])->toBe(1)
            ->and($before['messages_24h']['received'])->toBe(1)
            ->and($before['signups'])->not->toBeEmpty();

        // a lab environment adds a number and messages that no figure may count
        paAs($this->admin)->postJson('/v1/admin/lab/environments', ['name' => 'Lab'])->assertCreated();
        Cache::forget('platform:overview:14'); // the overview is cached for 5 minutes
        $after = paAs($this->admin)->getJson('/v1/admin/overview')->assertOk()->json('data');
        expect($after['numbers_active'])->toBe(1)->and($after['workspaces'])->toBe($before['workspaces']);
    });

    // production's API and workers have no owner credentials: the overview answered 500 there, never here
    it('gives the overview and the real webhook backlog without the owner connection', function (): void {
        $store = fn (string $ws, int $attempts = 0, bool $done = false): bool => app(TenantContext::class)->run($ws, fn (): bool => DB::table('whatsapp_webhook_events')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'number_id' => WhatsAppNumber::query()->value('id'), 'provider' => 'fake', 'payload' => '{}',
            'attempts' => $attempts, 'processed_at' => $done ? now() : null, 'created_at' => now(),
        ]));
        paAs($this->admin)->postJson('/v1/admin/lab/environments', ['name' => 'Lab'])->assertCreated();
        $store($this->seller['workspace']);
        $store($this->seller['workspace'], attempts: 5); // parked: still not processed
        $store($this->seller['workspace'], done: true);
        $store((string) Catalog::table('workspaces')->where('sandbox', true)->value('id')); // a lab workspace's are never real

        $owner = config('database.connections.owner');
        config(['database.connections.owner' => [...$owner, 'username' => 'nobody_here', 'password' => 'x']]);
        DB::purge('owner');
        try {
            Cache::forget('platform:overview:14');
            expect(paAs($this->admin)->getJson('/v1/admin/overview')->assertOk()->json('data.webhook_backlog'))->toBe(2);
        } finally {
            config(['database.connections.owner' => $owner]);
            DB::purge('owner');
        }
    });

    it('finds workspaces by name, member email, number digits or id, and leaves lab ones out', function (): void {
        $ws = $this->seller['workspace'];
        $other = ownerWithWorkspace('Nour Fashion');
        $find = fn (string $q): array => paAs($this->admin)->getJson('/v1/admin/workspaces?q='.urlencode($q))->assertOk()->json('data.*.id');

        expect($find('laila'))->toBe([$ws])
            ->and($find($this->seller['user']->email))->toBe([$ws])
            ->and($find('1000000'))->toBe([$ws]) // the fake number is +20 100 000 0000
            ->and($find($other['workspace']))->toBe([$other['workspace']])
            ->and($find('%'))->toBe([]); // LIKE wildcards are escaped

        $row = collect(paAs($this->admin)->getJson('/v1/admin/workspaces')->json('data'))->firstWhere('id', $ws);
        expect($row)->toMatchArray(['name' => 'Laila Store', 'numbers_active' => 1, 'members' => 1, 'lab' => false])
            ->and($row['owner_email'])->toBe($this->seller['user']->email)
            ->and($row['last_message_at'])->not->toBeNull();

        paAs($this->admin)->postJson('/v1/admin/lab/environments', ['name' => 'Lab'])->assertCreated();
        expect(collect(paAs($this->admin)->getJson('/v1/admin/workspaces')->json('data'))->where('lab', true))->toBeEmpty()
            ->and(collect(paAs($this->admin)->getJson('/v1/admin/workspaces?include_lab=1')->json('data'))->where('lab', true))->toHaveCount(1);
    });

    it('shows a workspace as metadata: never customer content, credentials or secrets', function (): void {
        $ws = $this->seller['workspace'];
        $res = paAs($this->admin)->getJson("/v1/admin/workspaces/{$ws}")->assertOk();
        $d = $res->json('data');

        expect($d['members'][0]['role'])->toBe('owner')
            ->and($d['numbers'][0])->toMatchArray(['provider' => 'fake', 'status' => 'active', 'webhook_backlog' => 0])
            ->and($d['numbers'][0]['last_message_at'])->not->toBeNull()
            ->and($d['checklist'])->toMatchArray(['whatsapp' => true, 'store' => false, 'team' => false])
            ->and($d['inbox']['open'])->toBe(1)
            ->and(collect($d['features'])->pluck('feature')->all())->toBe(Features::known());

        // what a customer wrote, the provider credential and the webhook secret never appear
        $json = $res->getContent();
        expect($json)->not->toContain('شارع التحرير')
            ->and($json)->not->toContain('secret-api-key')
            ->and($json)->not->toContain((string) $this->number->webhookSecret())
            ->and($json)->not->toContain('201012345678'); // the customer's number
        paAs($this->admin)->getJson('/v1/admin/workspaces/'.Str::uuid())->assertNotFound();
        paAs($this->admin)->getJson('/v1/admin/workspaces/not-a-uuid')->assertNotFound();
    });

    it('shows users without secrets, and only to those allowed', function (): void {
        $user = $this->seller['user'];
        $found = paAs($this->admin)->getJson('/v1/admin/users?q='.urlencode($user->email))->assertOk()->json('data');
        expect($found)->toHaveCount(1)->and($found[0])->toMatchArray(['id' => $user->id, 'two_factor' => false, 'workspaces' => 1]);

        $res = paAs($this->admin)->getJson("/v1/admin/users/{$user->id}")->assertOk();
        expect($res->json('data.workspaces.0.role'))->toBe('owner')
            ->and($res->json('data.tokens.0.name'))->toBe('test')
            ->and($res->json('data.staff_role'))->toBeNull()
            ->and($res->json('data.sign_in.locked'))->toBeFalse();
        $json = $res->getContent();
        expect($json)->not->toContain((string) $user->password)
            ->and($json)->not->toContain('"token"')
            ->and($json)->not->toContain('two_factor_secret');

        $finance = paSignIn(paUser(PlatformRole::Finance));
        paAs($finance)->getJson("/v1/admin/workspaces/{$this->seller['workspace']}")->assertOk(); // finance: workspaces and users view
        paAs($finance)->getJson("/v1/admin/users/{$user->id}")->assertOk();
    });
});

describe('timeline and diagnostics (#421)', function (): void {
    it('tells the story of a workspace: milestones, team events and staff actions', function (): void {
        $ws = $this->seller['workspace'];
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$ws}/features/risk", ['enabled' => true, 'reason' => 'pilot week 1'])->assertOk();

        $timeline = paAs($this->admin)->getJson("/v1/admin/workspaces/{$ws}/timeline")->assertOk()->json('data');
        $kinds = array_column($timeline, 'kind');
        expect($kinds)->toContain('workspace.created', 'owner.signed_up', 'number.connected', 'staff.flags.changed')
            ->and(collect($timeline)->firstWhere('kind', 'staff.flags.changed')['detail']['reason'])->toBe('pilot week 1')
            ->and(array_column($timeline, 'at'))->toBe(collect($timeline)->pluck('at')->sortDesc()->values()->all()) // newest first
            ->and(collect($timeline)->where('kind', 'team.workspace.created'))->toBeEmpty(); // no duplicate of the milestone
    });

    it('shows a number\'s recent sends with the recipient masked and never the text', function (): void {
        $ws = $this->seller['workspace'];
        asSeller($this->seller)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/v1/whatsapp/numbers/{$this->number->id}/messages", ['to' => '01012345678', 'type' => 'text', 'text' => 'شحنتك هتوصل بكرة الساعة ٥'])
            ->assertSuccessful();

        $res = paAs($this->admin)->getJson("/v1/admin/workspaces/{$ws}/diagnostics")->assertOk();
        $send = $res->json('data.numbers.0.sends.0');
        expect($send)->toMatchArray(['type' => 'text', 'recipient' => '+2010•• ••• 678'])
            ->and($send['status'])->not->toBeNull();
        $json = $res->getContent();
        expect($json)->not->toContain('شحنتك')
            ->and($json)->not->toContain('201012345678')
            ->and($json)->not->toContain('عنواني'); // the customer's own message from beforeEach
    });

    it('shows a store\'s problem deliveries without their payload, and confirmation problems', function (): void {
        $ws = $this->seller['workspace'];
        $store = inWs($ws, fn () => Store::query()->create([
            'platform' => Platform::Shopify, 'shop_domain' => 'laila.myshopify.com', 'access_token' => 'shpat_secret_token',
            'scopes' => 'read_orders', 'status' => StoreStatus::Active, 'installed_at' => now(),
        ]));
        inWs($ws, fn () => DB::table('commerce_webhook_events')->insert([
            'id' => (string) Str::uuid(), 'workspace_id' => $ws, 'store_id' => $store->id, 'topic' => 'orders/create', 'delivery_id' => 'd-1',
            'payload' => json_encode(['customer' => ['phone' => '01099998888', 'first_name' => 'Mona']]), 'attempts' => 3,
            'last_error' => str_repeat('Shopify 502 Bad Gateway. ', 30), 'created_at' => now(),
        ]));

        $res = paAs($this->admin)->getJson("/v1/admin/workspaces/{$ws}/diagnostics")->assertOk();
        $problem = $res->json('data.stores.0.problems.0');
        expect($problem)->toMatchArray(['topic' => 'orders/create', 'attempts' => 3])
            ->and(mb_strlen($problem['error']))->toBe(200)
            ->and($res->getContent())->not->toContain('01099998888')
            ->and($res->getContent())->not->toContain('shpat_secret_token')
            ->and($res->json('data.confirmation_problems'))->toBeArray();

        $timeline = paAs($this->admin)->getJson("/v1/admin/workspaces/{$ws}/timeline")->json('data');
        expect(array_column($timeline, 'kind'))->toContain('store.connected', 'store.problems');
    });

    it('never mixes workspaces, and diagnostics need their own permission', function (): void {
        $other = ownerWithWorkspace('Nour Fashion');
        app(TenantContext::class)->run($other['workspace'], fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-N', ['api_key' => 'k']));

        $mine = paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->seller['workspace']}/diagnostics")->json('data.numbers');
        expect(array_column($mine, 'id'))->toBe([$this->number->id]);
        // a number can't be read through another workspace (the functions check both ids)
        $leak = DB::selectOne('select admin_number_sends(?, ?, 10) as j', [$other['workspace'], $this->number->id])->j;
        expect(json_decode($leak, true))->toBe([]);

        $finance = paSignIn(paUser(PlatformRole::Finance));
        paAs($finance)->getJson("/v1/admin/workspaces/{$this->seller['workspace']}/timeline")->assertOk();
        paAs($finance)->getJson("/v1/admin/workspaces/{$this->seller['workspace']}/diagnostics")->assertForbidden();
        paAs($this->admin)->getJson('/v1/admin/workspaces/'.Str::uuid().'/diagnostics')->assertNotFound();
    });
});

describe('control (#423, #424)', function (): void {
    it('suspends a workspace: its routes answer 423, nothing is sent, incoming messages are still stored; reactivating undoes it', function (): void {
        $ws = $this->seller['workspace'];
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/suspend", [])->assertUnprocessable(); // a reason is required
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/suspend", ['reason' => 'Meta spam complaints #2291'])
            ->assertOk()->assertJsonPath('data.suspended_reason', 'Meta spam complaints #2291');

        asSeller($this->seller)->getJson('/v1/inbox/conversations')->assertStatus(423)->assertJsonPath('code', 'workspace-suspended');
        expect(fn () => inWs($ws, fn () => app(ProviderRegistry::class)->for($this->number->toConnected())))
            ->toThrow(ProviderRequestFailed::class, 'suspended');
        deliver($this->number, customerWrites(text: 'لسه مستني', id: 'wamid.A2')); // inbound keeps working
        expect(inWs($ws, fn () => DB::table('whatsapp_messages')->where('direction', 'in')->count()))->toBe(2);

        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/reactivate", ['reason' => 'resolved with Meta'])->assertOk()->assertJsonPath('data.suspended_at', null);
        asSeller($this->seller)->getJson('/v1/inbox/conversations')->assertOk();
        expect(Catalog::table('platform_audit_events')->whereIn('action', ['workspace.suspended', 'workspace.reactivated'])->pluck('reason')->sort()->values()->all())
            ->toBe(['Meta spam complaints #2291', 'resolved with Meta']);
    });

    it('suspends a user: signed out everywhere, sign-in refused; reactivating lets them back', function (): void {
        $user = $this->seller['user'];
        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/suspend", ['reason' => 'chargeback fraud'])->assertOk()->assertJsonPath('data.suspended_reason', 'chargeback fraud');

        asSeller($this->seller)->getJson('/v1/auth/me')->assertUnauthorized(); // the token is gone
        app('auth')->forgetGuards();
        test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])
            ->assertForbidden()->assertJsonPath('code', 'account-suspended');
        app('auth')->forgetGuards();
        test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $user->email, 'password' => 'wrong-password', 'device_name' => 'phone'])
            ->assertUnprocessable(); // a wrong password still says nothing about suspension

        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/reactivate", ['reason' => 'cleared'])->assertOk();
        app('auth')->forgetGuards();
        test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->assertSuccessful();
    });

    it('signs a user out everywhere, resends verification, resets 2FA only after both identity checks, changes the email', function (): void {
        Notification::fake();
        $user = $this->seller['user'];
        $revoked = paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/revoke-sessions", ['reason' => 'lost phone'])->assertOk()->json('result.revoked');
        expect($revoked)->toBeGreaterThanOrEqual(1);
        asSeller($this->seller)->getJson('/v1/auth/me')->assertUnauthorized();

        $user->forceFill(['email_verified_at' => null])->save();
        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/resend-verification", ['reason' => 'never got it'])->assertOk()->assertJsonPath('result.sent', true);
        Notification::assertSentTo($user, QueuedVerifyEmail::class);

        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => ['a']])->save();
        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/reset-two-factor", ['reason' => 'new phone', 'identity_checks' => ['email_code' => true, 'whatsapp_code' => false]])
            ->assertUnprocessable()->assertJsonValidationErrors('identity_checks');
        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/reset-two-factor", ['reason' => 'new phone', 'identity_checks' => ['email_code' => true, 'whatsapp_code' => true]])
            ->assertOk()->assertJsonPath('data.two_factor', false);
        Notification::assertSentTo($user, AccountNotice::class, fn (AccountNotice $n) => $n->kind === 'two_factor_reset');

        $old = $user->email;
        $other = ownerWithWorkspace('Nour');
        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/change-email", ['reason' => 'typo', 'email' => $other['user']->email])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/change-email", ['reason' => 'typo at sign-up', 'email' => 'Laila.Store@Example.com'])
            ->assertOk()->assertJsonPath('data.email', 'laila.store@example.com')->assertJsonPath('data.email_verified_at', null);
        Notification::assertSentOnDemand(AccountNotice::class, fn (AccountNotice $n, array $channels, object $notifiable) => $notifiable->routes['mail'] === $old);
        expect(json_decode((string) Catalog::table('platform_audit_events')->where('action', 'user.email_changed')->value('data'), true))
            ->toMatchArray(['from' => $old, 'to' => 'laila.store@example.com']);
    });

    it('resend-verification: not your own account, staff only as owner, throttled', function (): void {
        Notification::fake();
        $admin = $this->staff;
        $support = paUser(PlatformRole::Support);
        $support['user']->forceFill(['email_verified_at' => null])->save();
        $seller = User::factory()->unverified()->create();

        paAs($this->admin)->postJson("/v1/admin/users/{$admin['user']->id}/resend-verification", ['reason' => 'own'])->assertStatus(409)->assertJsonPath('code', 'own-account');
        paAs($this->admin)->postJson("/v1/admin/users/{$support['user']->id}/resend-verification", ['reason' => 'staff'])->assertForbidden()->assertJsonPath('code', 'staff-account');

        $statuses = [];
        foreach (range(1, 10) as $i) {
            $r = paAs($this->admin)->postJson("/v1/admin/users/{$seller->id}/resend-verification", ['reason' => "ticket {$i}"]);
            $statuses[] = $r->status();
        }
        expect($statuses)->toBe([...array_fill(0, AccountActions::RESEND_PER_HOUR, 200), ...array_fill(0, 10 - AccountActions::RESEND_PER_HOUR, 429)]);
        $r->assertJsonPath('code', 'resend-throttled')->assertHeader('Retry-After');
        Notification::assertSentToTimes($seller, QueuedVerifyEmail::class, AccountActions::RESEND_PER_HOUR);
        expect(Catalog::table('platform_audit_events')->where('action', 'user.verification_resent')->count())->toBe(AccountActions::RESEND_PER_HOUR);

        // per target, whoever asks: another staff member hits the same wall; another account has its own
        $other = paSignIn(paUser(PlatformRole::Admin));
        paAs($other)->postJson("/v1/admin/users/{$seller->id}/resend-verification", ['reason' => 'again'])->assertStatus(429);
        $next = User::factory()->unverified()->create();
        paAs($other)->postJson("/v1/admin/users/{$next->id}/resend-verification", ['reason' => 'first'])->assertOk();

        // the owner may act on another staff member's account
        $owner = paSignIn(paUser(PlatformRole::Owner));
        paAs($owner)->postJson("/v1/admin/users/{$support['user']->id}/resend-verification", ['reason' => 'staff member asked'])->assertOk()->assertJsonPath('result.sent', true);
    });

    it('force-disconnects a number or a store through the seller\'s own code paths', function (): void {
        $ws = $this->seller['workspace'];
        $store = inWs($ws, fn () => Store::query()->create([
            'platform' => Platform::Shopify, 'shop_domain' => 'laila.myshopify.com', 'access_token' => 'shpat_x',
            'scopes' => 'read_orders', 'status' => StoreStatus::Active, 'installed_at' => now(),
        ]));
        $d = paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/numbers/{$this->number->id}/disconnect", ['reason' => 'banned by Meta'])->assertOk()->json('data');
        expect($d['numbers'][0]['status'])->toBe('disconnected');
        $d = paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/stores/{$store->id}/disconnect", ['reason' => 'seller asked'])->assertOk()->json('data');
        expect($d['stores'][0]['status'])->toBe('disconnected')
            ->and(inWs($ws, fn () => $store->fresh()->access_token))->toBeNull();

        // another workspace's number can't be reached through this one
        $other = ownerWithWorkspace('Nour');
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$other['workspace']}/numbers/{$this->number->id}/disconnect", ['reason' => 'x x x'])->assertNotFound();
    });

    it('guards who can do what: permissions, a fresh code, never your own account, staff only by the owner', function (): void {
        $ws = $this->seller['workspace'];
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->postJson("/v1/admin/workspaces/{$ws}/suspend", ['reason' => 'x x x'])->assertForbidden();
        paAs($support)->postJson("/v1/admin/users/{$this->seller['user']->id}/revoke-sessions", ['reason' => 'x x x'])->assertForbidden();

        paAs($this->admin)->postJson("/v1/admin/users/{$this->staff['user']->id}/suspend", ['reason' => 'x x x'])->assertStatus(409)->assertJsonPath('code', 'own-account');
        $otherStaff = paUser(PlatformRole::Engineer);
        paAs($this->admin)->postJson("/v1/admin/users/{$otherStaff['user']->id}/revoke-sessions", ['reason' => 'x x x'])
            ->assertForbidden()->assertJsonPath('code', 'staff-account');
        $owner = paSignIn(paUser(PlatformRole::Owner));
        paAs($owner)->postJson("/v1/admin/users/{$otherStaff['user']->id}/revoke-sessions", ['reason' => 'left the company'])->assertOk();

        $this->travel(11)->minutes();
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/suspend", ['reason' => 'x x x'])->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
    });
});

it('sends a map without entries as {}, never as [] (the contract says object)', function (): void {
    $ws = $this->seller['workspace'];
    $data = fn (string $path): mixed => json_decode((string) paAs($this->admin)->getJson("/v1/admin/workspaces/{$ws}{$path}")->assertOk()->getContent())->data;

    $detail = $data('');
    expect($detail->numbers[0]->failure_codes_24h)->toBeObject()
        ->and($detail->orders->by_status)->toBeObject()
        ->and($detail->confirmations_30d)->toBeObject()
        ->and($data('/diagnostics')->confirmations_30d)->toBeObject();

    $timeline = $data('/timeline');
    expect($timeline)->not->toBeEmpty();
    foreach ($timeline as $event) {
        expect($event->detail)->toBeObject();
    }
});
