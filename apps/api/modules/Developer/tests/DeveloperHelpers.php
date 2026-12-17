<?php

declare(strict_types=1);

/* Helpers shared by the developer platform's tests (required, not a test file). */

use App\Support\Http\HostResolver;
use App\Support\Http\StaticHostResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/** Turns the platform on, fakes DNS for webhook hosts and clears the per-address failure counter. */
function devSetUp(): void
{
    config(['trik.features.developer_api' => 'all']);
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['93.184.216.34'], 'internal.dev.example' => ['10.0.0.5']]));
    RateLimiter::clear('developer-api-failures:127.0.0.1');
    // midday in Cairo: marketing sends never meet quiet hours, whenever the suite runs
    Carbon::setTestNow(CarbonImmutable::now('Africa/Cairo')->setTime(12, 0)->utc());
}

/**
 * A developer key made in Settings → Developers by this member: [id, full key].
 *
 * @param  list<string>  $scopes
 * @param  array<string, mixed>  $extra
 * @return array{0: string, 1: string}
 */
function devKey(array $member, array $scopes, array $extra = []): array
{
    $res = inboxAs($member['headers'])->postJson('/v1/developer/keys', ['name' => 'Integration', 'scopes' => $scopes, ...$extra])->assertCreated();

    return [(string) $res->json('data.id'), (string) $res->json('data.key')];
}

/** A public API call with a key (no member session). */
function devApi(string $key, string $method, string $path, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$key, ...$headers])->json($method, '/v1/public/'.ltrim($path, '/'), $body);
}

/**
 * A member with a custom role holding exactly these permissions.
 *
 * @param  list<string>  $permissions
 * @return array{user: User, headers: array<string, string>}
 */
function devCustomMember(string $ws, array $permissions): array
{
    $role = inWs($ws, fn () => CustomRole::query()->create(['name' => 'Dev '.Str::random(6), 'permissions' => $permissions]));
    $user = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $ws, 'user_id' => $user->id, 'role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);

    return ['user' => $user, 'headers' => ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws]];
}
