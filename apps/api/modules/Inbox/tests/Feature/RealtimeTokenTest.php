<?php

declare(strict_types=1);

use App\Support\Realtime\Live;
use App\Support\Realtime\Realtime;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

const RT_SECRET = 'test-centrifugo-secret-at-least-32-characters';

beforeEach(function (): void {
    config(['services.centrifugo.token_secret' => RT_SECRET]);
});

/** Verifies a token the way Centrifugo does (HS256) and returns its claims. */
function rtClaims(string $jwt): array
{
    [$h, $p, $s] = explode('.', $jwt);
    $b64 = fn (string $x): string => (string) base64_decode(strtr($x, '-_', '+/').str_repeat('=', (4 - strlen($x) % 4) % 4));
    expect(json_decode($b64($h), true))->toBe(['alg' => 'HS256', 'typ' => 'JWT'])
        ->and(hash_equals(hash_hmac('sha256', "{$h}.{$p}", RT_SECRET, true), $b64($s)))->toBeTrue();

    return json_decode($b64($p), true);
}

it('gives a signed, short-lived token for the person and the workspace inbox', function (): void {
    $owner = ownerWithWorkspace();

    $res = inboxAs($owner['headers'])->postJson('/v1/realtime/token')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $claims = rtClaims((string) $res->json('data.token'));
    expect($claims['sub'])->toBe($owner['user']->id)
        ->and($claims['channels'])->toBe(["user:{$owner['user']->id}", 'workspace:everyone', "workspace:{$owner['workspace']}", "inbox:{$owner['workspace']}",
            // the owner sees every area; one without permissions is on the workspace's own channel
            ...array_values(array_map(fn (string $area): string => "workspace:{$owner['workspace']}:{$area}", array_keys(array_filter(config('live.areas')))))])
        ->and($claims['exp'] - $claims['iat'])->toBe(600)
        ->and($res->json('data.expires_at'))->toBe($claims['exp'])
        ->and($res->json('data.channels'))->toBe($claims['channels']);
});

it('leaves out the inbox channel for someone who can see neither conversations nor orders', function (): void {
    $owner = ownerWithWorkspace();
    $agent = teammate($owner['workspace'], WorkspaceRole::Agent);
    $role = inWs($owner['workspace'], fn () => CustomRole::query()->create(['name' => 'Billing only', 'permissions' => ['workspace.members.view']]));
    $limited = teammate($owner['workspace'], WorkspaceRole::Custom);
    WorkspaceMember::query()->where('user_id', $limited['user']->id)->update(['custom_role_id' => $role->id]);

    $a = rtClaims((string) inboxAs($agent['headers'])->postJson('/v1/realtime/token')->assertOk()->json('data.token'));
    expect($a['channels'])->toContain("inbox:{$owner['workspace']}");

    $l = rtClaims((string) inboxAs($limited['headers'])->postJson('/v1/realtime/token')->assertOk()->json('data.token'));
    expect($l['channels'])->toBe(["user:{$limited['user']->id}", 'workspace:everyone', "workspace:{$owner['workspace']}", "workspace:{$owner['workspace']}:members"]);
});

it('opens to a role only what it can see: one half of the inbox channel, and the areas of its permissions', function (): void {
    $ws = ($owner = ownerWithWorkspace())['workspace'];
    $channels = function (array $permissions) use ($ws): array {
        $role = inWs($ws, fn () => CustomRole::query()->create(['name' => 'Role '.count($permissions).$permissions[0], 'permissions' => $permissions]));
        $member = teammate($ws, WorkspaceRole::Custom);
        WorkspaceMember::query()->where('user_id', $member['user']->id)->update(['custom_role_id' => $role->id]);

        return array_slice(rtClaims((string) inboxAs($member['headers'])->postJson('/v1/realtime/token')->assertOk()->json('data.token'))['channels'], 3);
    };
    expect($channels(['orders.orders.view']))->toBe(["orders:{$ws}", "workspace:{$ws}:orders"])
        ->and($channels(['inbox.conversations.view']))->toBe(["inbox:{$ws}:chats", "workspace:{$ws}:inbox_tools"])
        ->and($channels(['inbox.conversations.view', 'orders.orders.view']))->toBe(["inbox:{$ws}", "workspace:{$ws}:orders", "workspace:{$ws}:inbox_tools"])
        ->and($channels(['campaigns.*']))->toBe(["workspace:{$ws}:campaigns"]);

    $agent = teammate($ws, WorkspaceRole::Agent);
    $open = rtClaims((string) inboxAs($agent['headers'])->postJson('/v1/realtime/token')->json('data.token'))['channels'];
    foreach (['campaigns', 'billing', 'costs', 'profit', 'developer', 'store_tools', 'settlements', 'order_exports'] as $area) {
        expect($open)->not->toContain("workspace:{$ws}:{$area}");
    }
});

it('tells a member whose role changed, and takes their open connections off what it no longer opens', function (): void {
    $owner = ownerWithWorkspace();
    $ws = $owner['workspace'];
    $agent = teammate($ws, WorkspaceRole::Agent);
    $other = teammate($ws, WorkspaceRole::Agent);
    app()->instance(Realtime::class, $rt = new RecordingRealtime);

    inboxAs($owner['headers'])->patchJson("/v1/workspace/members/{$agent['user']->id}", ['role' => 'marketer'])->assertOk();
    expect($rt->live)->toContain(['channel' => 'user:'.$agent['user']->id, 'data' => ['type' => 'changed', 'area' => 'access']])
        ->and($rt->left)->toHaveCount(1)->and($rt->left[0][0])->toBe($agent['user']->id)
        ->and($rt->left[0][1])->toContain("inbox:{$ws}", "workspace:{$ws}:calls", "workspace:{$ws}:billing")
        ->and($rt->left[0][1])->not->toContain("workspace:{$ws}", "workspace:{$ws}:campaigns");

    // removed: nothing of this workspace is left
    $rt->left = [];
    inboxAs($owner['headers'])->deleteJson("/v1/workspace/members/{$agent['user']->id}")->assertSuccessful();
    expect($rt->left[0][1])->toContain("workspace:{$ws}", "workspace:{$ws}:campaigns", "orders:{$ws}");

    // somebody joins, outside the workspace: the team page shows them
    $rt->live = [];
    $this->travel(3)->seconds(); // not in the burst of the changes above
    app()->forgetInstance(Live::class);
    WorkspaceMember::query()->create(['workspace_id' => $ws, 'user_id' => ownerWithWorkspace('Elsewhere')['user']->id, 'role' => WorkspaceRole::Agent]);
    expect(array_column($rt->live, 'channel'))->toContain("workspace:{$ws}:members");

    // a custom role that changes changes for everybody who has it, and for nobody else
    $role = inboxAs($owner['headers'])->postJson('/v1/workspace/roles', ['name' => 'Packing', 'permissions' => ['orders.orders.view', 'inbox.conversations.view']])->assertCreated()->json('data');
    inboxAs($owner['headers'])->patchJson("/v1/workspace/members/{$other['user']->id}", ['role' => 'custom', 'custom_role_id' => $role['id']])->assertOk();
    $rt->left = [];
    inboxAs($owner['headers'])->patchJson("/v1/workspace/roles/{$role['id']}", ['permissions' => ['orders.orders.view']])->assertOk();
    expect($rt->left)->toHaveCount(1)->and($rt->left[0][0])->toBe($other['user']->id)
        ->and($rt->left[0][1])->toContain("inbox:{$ws}")->not->toContain("orders:{$ws}");
});

it('refuses another workspace, and anyone signed out', function (): void {
    $mine = ownerWithWorkspace();
    $theirs = ownerWithWorkspace();

    inboxAs([...$mine['headers'], 'X-Workspace-Id' => $theirs['workspace']])->postJson('/v1/realtime/token')->assertForbidden();

    app('auth')->forgetGuards();
    test()->flushHeaders()->postJson('/v1/realtime/token')->assertUnauthorized();
});

it('says real time is unavailable without a proper secret (clients keep polling)', function (): void {
    $owner = ownerWithWorkspace();

    config(['services.centrifugo.token_secret' => null]);
    inboxAs($owner['headers'])->postJson('/v1/realtime/token')->assertStatus(503)->assertJsonPath('code', 'realtime-unavailable');

    config(['services.centrifugo.token_secret' => 'too-short']);
    inboxAs($owner['headers'])->postJson('/v1/realtime/token')->assertStatus(503);
});

it('has a limit of its own: what the screens read by themselves never uses up the live connection', function (): void {
    $owner = ownerWithWorkspace('Nour');
    // the profit of each order somebody looks at is read again with every change of it; without a name of its own such a limit counts with all others
    foreach (range(1, 31) as $_) {
        inboxAs($owner['headers'])->getJson('/v1/profit/orders/'.str()->uuid7())->assertNotFound();
    }
    foreach (['realtime/token', 'team/agents/me/heartbeat'] as $path) {
        inboxAs($owner['headers'])->postJson("/v1/{$path}")->assertOk();
    }
    inboxAs($owner['headers'])->putJson('/v1/team/agents/me/status', ['status' => 'away'])->assertOk();
});
