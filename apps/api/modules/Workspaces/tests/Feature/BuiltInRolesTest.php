<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Authorization\PermissionRegistry;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Str;
use Modules\Workspaces\Domain\WorkspaceRole;

/** The built-in roles (#83): what each one may do, on representative endpoints of every area. */
function roleMember(string $workspace, WorkspaceRole $role): TestCase
{
    $member = teammate($workspace, $role);
    app('auth')->forgetGuards();
    app(PermissionGate::class)->forget();

    return test()->flushHeaders()->withHeaders($member['headers']);
}

beforeEach(function (): void {
    config(['trik.features.campaigns' => 'all', 'trik.features.commerce' => 'all']);
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
});

it('gives read-only every view permission and nothing else', function (): void {
    $views = array_values(array_filter(array_keys(app(PermissionRegistry::class)->all()), fn (string $k): bool => str_ends_with($k, '.view')));

    expect(app(PermissionRegistry::class)->expand(WorkspaceRole::ReadOnly->grants()))->toBe($views);
});

it('only allows registered permissions in every built-in role', function (): void {
    $registry = app(PermissionRegistry::class);
    foreach (WorkspaceRole::cases() as $role) {
        foreach (array_filter($role->grants(), fn (string $g): bool => ! str_starts_with($g, '!')) as $grant) {
            expect($registry->isValidGrant($grant))->toBeTrue("{$role->value}: {$grant}");
        }
    }
    // a supervisor can do everything an agent can
    expect(array_diff($registry->expand(WorkspaceRole::Agent->grants()), $registry->expand(WorkspaceRole::Supervisor->grants())))->toBe([]);
});

it('lists the built-in roles with names and descriptions in Arabic and English', function (): void {
    $agent = roleMember($this->ws, WorkspaceRole::Agent);
    $roles = collect($agent->getJson('/v1/workspace/roles')->assertOk()->json('data'))->keyBy('id');

    expect($roles->where('built_in', true)->keys()->all())->toBe(['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only'])
        ->and($roles['confirmation_agent']['label'])->toBe(['ar' => 'موظف تأكيد', 'en' => 'Confirmation agent'])
        ->and($roles['read_only']['descriptions']['en'])->toBe('Sees everything, changes nothing.')
        ->and($roles['marketer']['permissions'])->toContain('campaigns.campaigns.send');
});

it('enforces each role on representative endpoints', function (string $method, string $path, array $body, array $allowed): void {
    $path = str_replace('{id}', (string) Str::uuid(), $path);

    foreach (WorkspaceRole::cases() as $role) {
        if ($role === WorkspaceRole::Custom) {
            continue;
        }
        $status = roleMember($this->ws, $role)->json($method, $path, $body)->status();
        $may = in_array($role->value, $allowed, true);

        expect($status === 403)->toBe(! $may, "{$role->value} {$method} {$path}: {$status}");
    }
})->with([
    'see orders' => ['GET', '/v1/orders', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only']],
    'confirm an order' => ['POST', '/v1/orders/{id}/confirm', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'fix an order' => ['PATCH', '/v1/orders/{id}', ['note' => 'x'], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'create an order from chat' => ['GET', '/v1/inbox/conversations/{id}/order-draft', [], ['owner', 'admin', 'supervisor', 'agent']],
    'read the inbox' => ['GET', '/v1/inbox/conversations', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'read_only']],
    'reply in the inbox' => ['PATCH', '/v1/inbox/conversations/{id}', ['status' => 'closed'], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'read the reports' => ['GET', '/v1/analytics/confirmation', [], ['owner', 'admin', 'supervisor', 'marketer', 'read_only']],
    'see campaigns' => ['GET', '/v1/campaigns', [], ['owner', 'admin', 'supervisor', 'marketer', 'read_only']],
    'create a campaign' => ['POST', '/v1/campaigns', [], ['owner', 'admin', 'marketer']],
    'record consent' => ['PUT', '/v1/contacts/{id}/consent', [], ['owner', 'admin', 'marketer']],
    'see contacts' => ['GET', '/v1/contacts', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only']],
    'see confirmation settings' => ['GET', '/v1/confirmation/settings', [], ['owner', 'admin', 'supervisor', 'agent', 'read_only']],
    'change confirmation settings' => ['PUT', '/v1/confirmation/settings', [], ['owner', 'admin']],
    'change workspace settings' => ['PATCH', '/v1/workspace/settings', [], ['owner', 'admin']],
    'read the audit log' => ['GET', '/v1/workspace/audit', [], ['owner', 'admin', 'read_only']],
    'change a member' => ['PATCH', '/v1/workspace/members/{id}', ['role' => 'agent'], ['owner', 'admin']],
    'disconnect a number' => ['DELETE', '/v1/whatsapp/numbers/{id}', [], ['owner', 'admin']],
    'see stores' => ['GET', '/v1/commerce/stores', [], ['owner', 'admin', 'supervisor', 'read_only']],
]);

it('lets an admin invite and assign the new roles, within their own permissions', function (): void {
    $admin = teammate($this->ws, WorkspaceRole::Admin);
    $person = teammate($this->ws, WorkspaceRole::Agent);

    foreach (['supervisor', 'confirmation_agent', 'marketer', 'read_only'] as $role) {
        app('auth')->forgetGuards();
        app(PermissionGate::class)->forget();
        test()->flushHeaders()->withHeaders($admin['headers'])
            ->patchJson("/v1/workspace/members/{$person['user']->id}", ['role' => $role])
            ->assertOk()->assertJsonPath('data.role', $role);

        app('auth')->forgetGuards();
        app(PermissionGate::class)->forget();
        test()->flushHeaders()->withHeaders($person['headers'])->getJson('/v1/workspace/permissions')
            ->assertJsonPath('data.role', $role)
            ->assertJsonPath('data.permissions', app(PermissionRegistry::class)->expand(WorkspaceRole::from($role)->grants()));
    }

    // a supervisor manages nobody's role
    app('auth')->forgetGuards();
    app(PermissionGate::class)->forget();
    test()->flushHeaders()->withHeaders($person['headers'])->getJson('/v1/workspace/permissions')->assertJsonPath('data.role', 'read_only');
    $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
    app('auth')->forgetGuards();
    app(PermissionGate::class)->forget();
    test()->flushHeaders()->withHeaders($supervisor['headers'])
        ->patchJson("/v1/workspace/members/{$person['user']->id}", ['role' => 'agent'])->assertForbidden();
});

it('keeps a role to its own workspace', function (): void {
    $other = ownerWithWorkspace('Other');
    $reader = teammate($other['workspace'], WorkspaceRole::ReadOnly);

    app('auth')->forgetGuards();
    app(PermissionGate::class)->forget();
    test()->flushHeaders()->withHeaders([...$reader['headers'], 'X-Workspace-Id' => $this->ws])
        ->getJson('/v1/orders')->assertForbidden();
});
