<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use App\Support\Authorization\PermissionGate;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\TestCase;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/** Adds a user to a workspace with a role and returns request headers for them. */
function memberOf(string $workspace, WorkspaceRole $role, ?string $customRoleId = null): array
{
    $user = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $workspace, 'user_id' => $user->id, 'role' => $role, 'custom_role_id' => $customRoleId]);

    return [
        'user' => $user,
        'headers' => ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, ResolveWorkspace::HEADER => $workspace],
    ];
}

function as_(array $member): TestCase
{
    app('auth')->forgetGuards();
    app(PermissionGate::class)->forget();

    return test()->flushHeaders()->withHeaders($member['headers']);
}

beforeEach(function (): void {
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
});

it('tells each member what they can do', function (): void {
    $agent = memberOf($this->ws, WorkspaceRole::Agent);

    as_($agent)->getJson('/v1/workspace/permissions')
        ->assertOk()
        ->assertJsonPath('data.role', 'agent')
        ->assertJsonPath('data.permissions', ['ai.assist.use', 'analytics.performance.view', 'channels.comments.reply', 'channels.comments.view', 'channels.identities.link', 'commerce.catalog.view', 'confirmation.calls.work', 'confirmation.settings.view', 'contacts.consent.view', 'contacts.contacts.block', 'contacts.contacts.update', 'contacts.contacts.view', 'contacts.deals.manage', 'contacts.deals.view', 'contacts.pii.view', 'contacts.tasks.manage', 'contacts.tasks.view', 'couriers.returns.request', 'couriers.settings.view', 'inbox.conversations.reply', 'inbox.conversations.view', 'inbox.notes.create', 'orders.orders.confirm', 'orders.orders.create', 'orders.orders.update', 'orders.orders.view', 'payments.deposits.record', 'payments.links.create', 'selling.carts.manage', 'whatsapp.messages.send', 'whatsapp.messages.view', 'whatsapp.numbers.view', 'whatsapp.templates.view', 'workspace.branches.view', 'workspace.members.view', 'workspace.teams.view']);

    $perms = as_($this->owner)->getJson('/v1/workspace/permissions')->json('data.permissions');
    expect($perms)->toContain('workspace.workspace.delete', 'whatsapp.numbers.manage');

    $admin = memberOf($this->ws, WorkspaceRole::Admin);
    expect(as_($admin)->getJson('/v1/workspace/permissions')->json('data.permissions'))
        ->toContain('workspace.members.manage')->not->toContain('workspace.workspace.delete');
});

it('lists the permission catalogue by module', function (): void {
    $catalog = collect(as_($this->owner)->getJson('/v1/workspace/permissions/catalog')->assertOk()->json('data'))->keyBy('module');

    expect($catalog->keys()->all())->toContain('WhatsApp', 'Workspaces')
        ->and(collect($catalog['WhatsApp']['permissions'])->pluck('key')->all())->toContain('whatsapp.messages.send');
});

it('stops an agent from connecting numbers but lets them send', function (): void {
    $agent = memberOf($this->ws, WorkspaceRole::Agent);

    as_($agent)->postJson('/v1/whatsapp/numbers', ['provider' => 'fake', 'external_id' => 'x', 'credentials' => ['api_key' => 'k']])
        ->assertForbidden()
        ->assertJsonPath('code', 'missing-permission')
        ->assertJsonPath('detail', 'You need the whatsapp.numbers.manage permission in this workspace.');

    $number = as_($this->owner)->postJson('/v1/whatsapp/numbers', ['provider' => 'fake', 'external_id' => 'x', 'credentials' => ['api_key' => 'k']])->json('data.id');

    as_($agent)->withHeader('Idempotency-Key', 'a-1')
        ->postJson("/v1/whatsapp/numbers/{$number}/messages", ['to' => '01012345678', 'type' => 'text', 'text' => 'hi'])
        ->assertAccepted();
});

it('applies a role only in its own workspace', function (): void {
    $other = ownerWithWorkspace('Other');
    // the owner of "Other" is only an agent here
    WorkspaceMember::query()->create(['workspace_id' => $this->ws, 'user_id' => $other['user']->id, 'role' => WorkspaceRole::Agent]);

    as_(['headers' => [...$other['headers'], ResolveWorkspace::HEADER => $this->ws]])
        ->postJson('/v1/workspace/roles', ['name' => 'x', 'permissions' => ['whatsapp.messages.view']])
        ->assertForbidden();
});

it('creates custom roles from the catalogue and assigns them', function (): void {
    $role = as_($this->owner)->postJson('/v1/workspace/roles', [
        'name' => 'Confirmation team',
        'permissions' => ['whatsapp.messages.*', 'whatsapp.numbers.view'],
    ])->assertCreated()->json('data');

    $person = memberOf($this->ws, WorkspaceRole::Agent);
    as_($this->owner)->patchJson("/v1/workspace/members/{$person['user']->id}", ['role' => 'custom', 'custom_role_id' => $role['id']])
        ->assertOk()->assertJsonPath('data.role', 'custom');

    as_($person)->getJson('/v1/workspace/permissions')
        ->assertJsonPath('data.role', 'custom')
        ->assertJsonPath('data.permissions', ['whatsapp.messages.send', 'whatsapp.messages.view', 'whatsapp.numbers.view']);

    as_($person)->getJson('/v1/workspace/members')->assertForbidden(); // the custom role has no team access

    as_($this->owner)->deleteJson("/v1/workspace/roles/{$role['id']}")->assertConflict()->assertJsonPath('code', 'role-in-use');
});

it('rejects unknown and owner-only grants in custom roles', function (): void {
    as_($this->owner)->postJson('/v1/workspace/roles', ['name' => 'Bad', 'permissions' => ['orders.everything', '*']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['permissions.0', 'permissions.1']);
});

it('keeps team rules: no self-promotion, owners managed by owners, always one owner', function (): void {
    $admin = memberOf($this->ws, WorkspaceRole::Admin);
    $agent = memberOf($this->ws, WorkspaceRole::Agent);
    $ownerId = $this->owner['user']->id;

    as_($admin)->patchJson("/v1/workspace/members/{$admin['user']->id}", ['role' => 'owner'])->assertForbidden()->assertJsonPath('code', 'cannot-change-own-role');
    as_($admin)->patchJson("/v1/workspace/members/{$agent['user']->id}", ['role' => 'owner'])->assertForbidden()->assertJsonPath('code', 'owner-only');
    as_($admin)->patchJson("/v1/workspace/members/{$ownerId}", ['role' => 'agent'])->assertForbidden()->assertJsonPath('code', 'owner-only');
    as_($admin)->deleteJson("/v1/workspace/members/{$ownerId}")->assertForbidden();
    as_($admin)->patchJson("/v1/workspace/members/{$agent['user']->id}", ['role' => 'admin'])->assertOk();

    as_($this->owner)->deleteJson("/v1/workspace/members/{$ownerId}")->assertConflict()->assertJsonPath('code', 'last-owner');

    as_($this->owner)->patchJson("/v1/workspace/members/{$admin['user']->id}", ['role' => 'owner'])->assertOk();
    as_($this->owner)->deleteJson("/v1/workspace/members/{$ownerId}")->assertNoContent(); // now they can leave
});

it('lets any member leave, but not remove others without permission', function (): void {
    $a = memberOf($this->ws, WorkspaceRole::Agent);
    $b = memberOf($this->ws, WorkspaceRole::Agent);

    as_($a)->deleteJson("/v1/workspace/members/{$b['user']->id}")->assertForbidden();
    as_($a)->deleteJson("/v1/workspace/members/{$a['user']->id}")->assertNoContent();
});

it('lists the team with names and roles, a page at a time', function (): void {
    foreach (range(1, 3) as $_) {
        memberOf($this->ws, WorkspaceRole::Agent);
    }

    $first = as_($this->owner)->getJson('/v1/workspace/members?per_page=2')->assertOk();
    expect($first->json('data'))->toHaveCount(2)
        ->and($first->json('data.0.role'))->toBe('owner')
        ->and($first->json('data.0.email'))->toBe($this->owner['user']->email)
        ->and($first->json('meta.next_cursor'))->toBeString();

    $second = as_($this->owner)->getJson('/v1/workspace/members?per_page=2&cursor='.$first->json('meta.next_cursor'))->assertOk();
    expect($second->json('data'))->toHaveCount(2)->and($second->json('meta.next_cursor'))->toBeNull();
});

it('reads custom roles under row-level security', function (): void {
    $role = as_($this->owner)->postJson('/v1/workspace/roles', ['name' => 'Ops', 'permissions' => ['whatsapp.*']])->json('data.id');
    $elsewhere = ownerWithWorkspace('Elsewhere');

    $seen = app(TenantContext::class)->run($elsewhere['workspace'], fn () => CustomRole::query()->whereKey($role)->exists());
    expect($seen)->toBeFalse();
});

it('shows every agent\'s targets and commission only with team.commission.view_all (owners, admins, supervisors)', function (): void {
    $agent = memberOf($this->ws, WorkspaceRole::Agent);
    $admin = memberOf($this->ws, WorkspaceRole::Admin);
    $supervisor = memberOf($this->ws, WorkspaceRole::Supervisor);
    $readOnly = memberOf($this->ws, WorkspaceRole::ReadOnly);
    $marketer = memberOf($this->ws, WorkspaceRole::Marketer);
    $role = as_($this->owner)->postJson('/v1/workspace/roles', ['name' => 'Coach', 'permissions' => ['team.targets.view']])->assertCreated()->json('data.id');
    $coach = memberOf($this->ws, WorkspaceRole::Custom, $role);
    as_($this->owner)->putJson("/v1/team/targets/{$agent['user']->id}/2030-01", ['confirmed_orders' => 3, 'commission_per_delivered' => 500])->assertOk();

    foreach ([$this->owner, $admin, $supervisor] as $member) {
        $rows = as_($member)->getJson('/v1/team/targets?month=2030-01')->assertOk()->assertJsonPath('meta.scope', 'all')->json('data');
        expect(array_column($rows, 'user_id'))->toContain($agent['user']->id);
    }
    // read-only and a custom role with team.targets.view but not view_all: their own row only, whatever they ask for
    foreach ([$readOnly, $coach] as $member) {
        $rows = as_($member)->getJson("/v1/team/targets?month=2030-01&user_id={$agent['user']->id}&scope=all")->assertOk()->assertJsonPath('meta.scope', 'own')->json('data');
        expect(array_column($rows, 'user_id'))->toBe([$member['user']->id]);
    }
    // agents read their own at /team/me/targets; the list is not theirs, nor a marketer's
    as_($agent)->getJson('/v1/team/me/targets?month=2030-01')->assertOk()->assertJsonPath('data.user_id', $agent['user']->id)
        ->assertJsonPath('data.targets.confirmed_orders', 3)->assertJsonPath('data.commission.per_delivered', 500);
    as_($agent)->getJson('/v1/team/targets?month=2030-01')->assertForbidden();
    as_($marketer)->getJson('/v1/team/targets?month=2030-01')->assertForbidden();

    expect(WorkspaceRole::Supervisor->grants())->toContain('team.commission.view_all');
    foreach ([WorkspaceRole::Agent, WorkspaceRole::ConfirmationAgent, WorkspaceRole::Marketer, WorkspaceRole::ReadOnly, WorkspaceRole::Custom] as $r) {
        expect($r->grants())->not->toContain('team.commission.view_all');
    }
});

it('answers setting another agent\'s target without their results or commission to a role without team.commission.view_all', function (): void {
    $agent = memberOf($this->ws, WorkspaceRole::Agent);
    $admin = memberOf($this->ws, WorkspaceRole::Admin);
    $role = as_($this->owner)->postJson('/v1/workspace/roles', ['name' => 'Target setter', 'permissions' => ['team.targets.manage']])->assertCreated()->json('data.id');
    $setter = memberOf($this->ws, WorkspaceRole::Custom, $role);

    // a custom role that may set targets: what it set comes back, never what the agent achieved or earns
    $row = as_($setter)->putJson("/v1/team/targets/{$agent['user']->id}/2030-01", ['confirmed_orders' => 3, 'commission_per_delivered' => 500, 'commission_rate_bp' => 100])
        ->assertOk()->json('data');
    expect($row['user_id'])->toBe($agent['user']->id)
        ->and($row['targets']['confirmed_orders'])->toBe(3)
        ->and($row['commission'])->toBe(['per_delivered' => 500, 'rate_bp' => 100, 'amount' => null])
        ->and($row['results'])->toBeNull()
        ->and($row['progress'])->toBeNull();

    // owners and admins (team.targets.manage with team.commission.view_all) get the whole row
    foreach ([$this->owner, $admin] as $member) {
        $full = as_($member)->putJson("/v1/team/targets/{$agent['user']->id}/2030-01", ['confirmed_orders' => 4])->assertOk()->json('data');
        expect($full['results'])->toBeArray()->toHaveKey('delivered_value')
            ->and($full['commission']['amount'])->toBeInt();
    }
});

it('clears a custom role\'s description, and leaves it alone when it isn\'t sent', function (): void {
    $role = as_($this->owner)->postJson('/v1/workspace/roles', ['name' => 'Packers', 'description' => 'They pack', 'permissions' => ['orders.orders.view']])->assertCreated()->json('data.id');
    $patch = fn (array $body) => as_($this->owner)->patchJson("/v1/workspace/roles/{$role}", $body)->assertOk();
    $patch(['name' => 'Packing'])->assertJsonPath('data.description', 'They pack');
    $patch(['description' => null])->assertJsonPath('data.description', null);
    $patch(['description' => 'Back'])->assertJsonPath('data.description', 'Back');
    $patch(['description' => ''])->assertJsonPath('data.description', null);
});

it('reads a custom role in its own workspace only, wherever the check is made', function (): void {
    $other = ownerWithWorkspace('Other')['workspace'];
    $role = fn (string $ws, string $name, array $permissions): string => inWs($ws, fn (): string => CustomRole::query()->create(['name' => $name, 'permissions' => $permissions])->id);
    $member = memberOf($this->ws, WorkspaceRole::Custom, $role($this->ws, 'Reader', ['orders.orders.view']));
    $astray = memberOf($this->ws, WorkspaceRole::Custom, $role($other, 'Everything there', ['commerce.stores.manage'])); // no screen or endpoint makes this
    $id = fn (array $m): string => (string) $m['user']->id;
    $tenant = app(TenantContext::class);
    $permissions = app(WorkspacePermissions::class);
    $grants = fn (array $m, ?string $ws = null): ?array => $permissions->access($ws ?? $this->ws, $id($m))?->grants;

    // as a store's callback asks: in no workspace
    expect($tenant->isActive())->toBeFalse()->and($grants($member))->toBe(['orders.orders.view'])->and($grants($astray))->toBe([])
        ->and($grants($member, $other))->toBeNull()->and($tenant->isActive())->toBeFalse();
    // inside another workspace, which is still the active one afterwards
    $tenant->run($other, function () use ($tenant, $grants, $member, $astray, $other): void {
        expect($grants($member))->toBe(['orders.orders.view'])->and($grants($astray))->toBe([])->and($tenant->require())->toBe($other);
    });
    // and across several (an organization's reports)
    $tenant->runReadOnly([$this->ws, $other], function () use ($grants, $member, $astray): void {
        expect($grants($member))->toBe(['orders.orders.view'])->and($grants($astray))->toBe([]);
    });
});
