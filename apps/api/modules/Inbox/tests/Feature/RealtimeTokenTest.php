<?php

declare(strict_types=1);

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
        ->and($claims['channels'])->toBe(["user:{$owner['user']->id}", 'workspace:everyone', "workspace:{$owner['workspace']}", "inbox:{$owner['workspace']}"])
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
    expect($l['channels'])->toBe(["user:{$limited['user']->id}", 'workspace:everyone', "workspace:{$owner['workspace']}"]);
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
