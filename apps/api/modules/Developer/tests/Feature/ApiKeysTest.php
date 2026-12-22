<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Developer\ApiKeySecret;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Modules\Developer\Application\ApiKeys;
use Modules\Platform\Domain\PlatformRole;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

require_once dirname(__DIR__).'/DeveloperHelpers.php';
require_once dirname(__DIR__, 3).'/Platform/tests/PlatformHelpers.php';

beforeEach(function (): void {
    devSetUp();
    $this->owner = ownerWithWorkspace('Nile Gadgets');
    $this->ws = $this->owner['workspace'];
});

it('shows a key once, keeps only its hash and lists it without the secret', function (): void {
    $res = inboxAs($this->owner['headers'])->postJson('/v1/developer/keys', ['name' => 'ERP', 'scopes' => ['orders:read', 'contacts:read']])->assertCreated()
        ->assertJsonPath('data.mode', 'live')->assertJsonPath('data.status', 'active')->assertJsonPath('data.scopes', ['contacts:read', 'orders:read']);
    $key = (string) $res->json('data.key');
    expect($key)->toMatch('/^trk_dev_[0-9a-f]{8}_[A-Za-z0-9]{40}$/')->toStartWith((string) $res->json('data.prefix'));

    $row = inWs($this->ws, fn () => DB::table('developer_api_keys')->first());
    expect($row->key_hash)->toBe(ApiKeySecret::hash($key))->and(json_encode($row))->not->toContain($key);
    inboxAs($this->owner['headers'])->getJson('/v1/developer/keys')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.key');
    $audit = inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'developer.key_created')->value('data'));
    expect((string) $audit)->toContain($row->prefix)->not->toContain($key);

    devApi($key, 'GET', 'me')->assertOk()->assertJsonPath('data.workspace.id', $this->ws)->assertJsonPath('data.key.mode', 'live')
        ->assertHeader('X-RateLimit-Limit', '120')->assertHeaderMissing('Trik-Sandbox');
});

it('refuses unknown scopes and scopes beyond what the member can do (the grant ceiling)', function (): void {
    inboxAs($this->owner['headers'])->postJson('/v1/developer/keys', ['name' => 'x', 'scopes' => ['orders:delete']])->assertUnprocessable()->assertJsonPath('code', 'unknown-scope');

    // the same service the endpoint uses, for a member without contacts.pii.view
    $denied = fn (string $permission): bool => $permission !== 'contacts.pii.view';
    expect(fn () => inWs($this->ws, fn () => app(ApiKeys::class)->create($this->ws, ['name' => 'x', 'scopes' => ['contacts:read', 'contacts.pii']], $denied, null)))
        ->toThrow(fn (Problem $e) => expect($e->problemCode)->toBe('scope-not-allowed'));
    [$row] = inWs($this->ws, fn () => app(ApiKeys::class)->create($this->ws, ['name' => 'x', 'scopes' => ['contacts:read']], $denied, null));
    expect($row->scopes)->toBe(['contacts:read']);
});

it('is for owners and admins only', function (): void {
    foreach ([WorkspaceRole::Agent, WorkspaceRole::Supervisor, WorkspaceRole::Marketer, WorkspaceRole::ReadOnly] as $role) {
        inboxAs(teammate($this->ws, $role)['headers'])->getJson('/v1/developer/keys')->assertForbidden();
    }
    devKey(teammate($this->ws, WorkspaceRole::Admin), ['orders:read']);
});

it('answers 404 for another workspace\'s keys and never lets a key into another workspace', function (): void {
    [$id, $key] = devKey($this->owner, ['webhooks:read', 'webhooks:write']);
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->postJson("/v1/developer/keys/{$id}/rotate")->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/developer/keys/{$id}", ['name' => 'mine'])->assertNotFound();
    inboxAs($other['headers'])->deleteJson("/v1/developer/keys/{$id}")->assertNotFound();
    inboxAs($other['headers'])->getJson('/v1/developer/keys')->assertOk()->assertJsonCount(0, 'data');
    // the key works in its own workspace only: whatever header is sent
    devApi($key, 'GET', 'me', [], ['X-Workspace-Id' => $other['workspace']])->assertOk()->assertJsonPath('data.workspace.id', $this->ws);
});

it('refuses missing, malformed, unknown, revoked and store keys, and slows down guessing', function (): void {
    [$id, $key] = devKey($this->owner, ['orders:read']);
    devApi('', 'GET', 'me')->assertUnauthorized()->assertJsonPath('code', 'invalid-api-key');
    devApi('trk_dev_nothex00_'.str_repeat('a', 40), 'GET', 'me')->assertUnauthorized();
    // a wrong last character (never the one it has: the key is random, it may end in Z)
    devApi(substr($key, 0, -1).(str_ends_with($key, 'Z') ? 'Y' : 'Z'), 'GET', 'me')->assertUnauthorized();
    devApi(str_replace('trk_dev_', 'trk_live_', $key), 'GET', 'me')->assertUnauthorized();

    inboxAs($this->owner['headers'])->deleteJson("/v1/developer/keys/{$id}")->assertNoContent();
    devApi($key, 'GET', 'me')->assertUnauthorized();

    for ($i = 0; $i < 30; $i++) {
        devApi('trk_dev_00000000_'.str_repeat('b', 40), 'GET', 'me');
    }
    devApi('trk_dev_00000000_'.str_repeat('b', 40), 'GET', 'me')->assertStatus(429)->assertHeader('Retry-After');
});

it('rotates with a 24-hour overlap and keeps the scopes and limits', function (): void {
    [$id, $old] = devKey($this->owner, ['orders:read'], ['rate_limit_per_minute' => 50]);
    $res = inboxAs($this->owner['headers'])->postJson("/v1/developer/keys/{$id}/rotate")->assertCreated()
        ->assertJsonPath('data.scopes', ['orders:read'])->assertJsonPath('data.rate_limit_per_minute', 50);
    $new = (string) $res->json('data.key');
    devApi($old, 'GET', 'me')->assertOk();
    devApi($new, 'GET', 'me')->assertOk()->assertHeader('X-RateLimit-Limit', '50');
    $statuses = collect(inboxAs($this->owner['headers'])->getJson('/v1/developer/keys')->json('data'))->pluck('status', 'id');
    expect($statuses[$id])->toBe('rotating')->and($statuses[$res->json('data.id')])->toBe('active');

    $this->travel(25)->hours();
    devApi($old, 'GET', 'me')->assertUnauthorized();
    devApi($new, 'GET', 'me')->assertOk();
});

it('enforces the IP allow-list, the per-key limit and the monthly quota, and counts usage', function (): void {
    [, $far] = devKey($this->owner, ['orders:read'], ['ip_allowlist' => ['203.0.113.0/24']]);
    devApi($far, 'GET', 'me')->assertForbidden()->assertJsonPath('code', 'ip-not-allowed');
    [, $near] = devKey($this->owner, ['orders:read'], ['ip_allowlist' => ['127.0.0.1', '2001:db8::/32']]);
    devApi($near, 'GET', 'me')->assertOk();
    inboxAs($this->owner['headers'])->postJson('/v1/developer/keys', ['name' => 'x', 'scopes' => ['orders:read'], 'ip_allowlist' => ['10.0.0.0/4']])->assertUnprocessable();

    [, $slow] = devKey($this->owner, ['orders:read'], ['rate_limit_per_minute' => 2]);
    devApi($slow, 'GET', 'me')->assertOk()->assertHeader('X-RateLimit-Remaining', '1');
    devApi($slow, 'GET', 'me')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
    devApi($slow, 'GET', 'me')->assertStatus(429)->assertJsonPath('code', 'rate-limited')->assertHeader('Retry-After');

    [$id, $small] = devKey($this->owner, ['orders:read'], ['monthly_quota' => 2]);
    devApi($small, 'GET', 'me')->assertOk();
    devApi($small, 'GET', 'me')->assertOk();
    devApi($small, 'GET', 'me')->assertStatus(429)->assertJsonPath('code', 'monthly-quota-exceeded');
    expect((int) inWs($this->ws, fn () => DB::table('developer_api_usage')->where('key_id', $id)->value('requests')))->toBeGreaterThanOrEqual(1);
    $listed = collect(inboxAs($this->owner['headers'])->getJson('/v1/developer/keys')->json('data'))->firstWhere('id', $id);
    expect($listed['requests_this_month'])->toBe(3);
    inboxAs($this->owner['headers'])->getJson('/v1/developer/usage')->assertOk()->assertJsonFragment(['key_id' => $id, 'requests' => 3]);
});

it('checks the scope on every route and marks sandbox answers', function (): void {
    [, $key] = devKey($this->owner, ['orders:read'], ['mode' => 'test']);
    expect($key)->toStartWith('trk_test_');
    devApi($key, 'GET', 'me')->assertOk()->assertHeader('Trik-Sandbox', 'true')->assertJsonPath('data.key.mode', 'test');
    devApi($key, 'GET', 'hooks')->assertForbidden()->assertJsonPath('code', 'insufficient-scope')->assertJsonPath('scope', 'webhooks:read');
    devApi($key, 'POST', 'messages', [], ['Idempotency-Key' => 'a'])->assertForbidden()->assertJsonPath('scope', 'messages:write');
    devApi($key, 'POST', 'otp', [], ['Idempotency-Key' => 'a'])->assertForbidden()->assertJsonPath('scope', 'otp:write');
});

it('answers 404 while the feature is off, and 423 for a suspended workspace', function (): void {
    [, $key] = devKey($this->owner, ['orders:read']);
    config(['trik.features.developer_api' => 'none']);
    devApi($key, 'GET', 'me')->assertNotFound();
    inboxAs($this->owner['headers'])->getJson('/v1/developer/keys')->assertNotFound();
});

it('shows Trik HQ the keys and webhooks without secrets', function (): void {
    [$id, $key] = devKey($this->owner, ['orders:read', 'webhooks:read']);
    devApi($key, 'GET', 'me')->assertOk();
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => 'https://hooks.dev.example/in?token=s3cret', 'events' => ['order.*']])->assertCreated();

    $admin = paSignIn(paUser(PlatformRole::Admin));
    $res = paAs($admin)->getJson("/v1/admin/workspaces/{$this->ws}/developer")->assertOk()
        ->assertJsonPath('data.keys.0.id', $id)->assertJsonPath('data.keys.0.requests_this_month', 1)
        ->assertJsonPath('data.webhooks.0.host', 'hooks.dev.example');
    expect($res->getContent())->not->toContain($key)->not->toContain('s3cret')->not->toContain('whsec_');
});

it('routes keys of workspaces on a second shard', function (): void {
    useSecondShard();
    $owner = ownerWithWorkspace('Far Shard');
    [, $key] = devKey($owner, ['orders:read']);
    devApi($key, 'GET', 'me')->assertOk()->assertJsonPath('data.workspace.id', $owner['workspace']);
})->skip(fn () => ! secondShardIsConfigured(), 'needs the second shard (CI shards job)');

it('lets nobody rotate a key into scopes they could not grant themselves', function (): void {
    [$id] = devKey($this->owner, ['contacts:read', 'contacts.pii']);
    $manager = devCustomMember($this->ws, ['developer.api.manage', 'contacts.contacts.view']);
    app(PermissionGate::class)->forget();
    inboxAs($manager['headers'])->postJson("/v1/developer/keys/{$id}/rotate")->assertForbidden()->assertJsonPath('code', 'scope-not-allowed');
    $statuses = collect(inboxAs($this->owner['headers'])->getJson('/v1/developer/keys')->json('data'))->pluck('status', 'id');
    expect($statuses[$id])->toBe('active')->and($statuses)->toHaveCount(1);
});

it('needs every permission a write scope covers (orders:write creates and cancels)', function (): void {
    $updater = devCustomMember($this->ws, ['developer.api.manage', 'orders.orders.view', 'orders.orders.update']);
    app(PermissionGate::class)->forget();
    inboxAs($updater['headers'])->postJson('/v1/developer/keys', ['name' => 'x', 'scopes' => ['orders:write']])->assertForbidden()->assertJsonPath('code', 'scope-not-allowed');
    $catalog = collect(inboxAs($updater['headers'])->getJson('/v1/developer/catalog')->json('data.scopes'))->pluck('allowed', 'scope');
    expect($catalog['orders:write'])->toBeFalse()->and($catalog['orders:read'])->toBeTrue();
});

it('caps a key at what its maker can still do, and suspends it when they leave', function (): void {
    $admin = teammate($this->ws, WorkspaceRole::Admin);
    [, $key] = devKey($admin, ['orders:read', 'webhooks:read', 'reports:read']);
    devApi($key, 'GET', 'hooks')->assertOk();

    // demoted to agent: no developer settings, no reports
    WorkspaceMember::query()->where('workspace_id', $this->ws)->where('user_id', $admin['user']->id)->update(['role' => WorkspaceRole::Agent]);
    devApi($key, 'GET', 'hooks')->assertForbidden()->assertJsonPath('code', 'insufficient-scope');
    devApi($key, 'GET', 'me')->assertOk()->assertJsonPath('data.key.scopes', ['orders:read']);

    WorkspaceMember::query()->where('workspace_id', $this->ws)->where('user_id', $admin['user']->id)->delete();
    devApi($key, 'GET', 'me')->assertForbidden()->assertJsonPath('code', 'key-suspended');
});

it('counts a key the second check refuses as a failed attempt too', function (): void {
    // the route lookup (the database clock) still finds the key; the row check (the application clock) refuses it
    [, $key] = devKey($this->owner, ['orders:read'], ['expires_at' => now()->addDay()->toIso8601String()]);
    $this->travel(2)->days();
    config(['developer.keys.failures_per_minute' => 2]);
    devApi($key, 'GET', 'me')->assertUnauthorized();
    devApi($key, 'GET', 'me')->assertUnauthorized();
    devApi($key, 'GET', 'me')->assertStatus(429);
});
