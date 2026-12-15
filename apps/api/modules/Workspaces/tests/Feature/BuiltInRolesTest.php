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
    config(['trik.features.campaigns' => 'all', 'trik.features.commerce' => 'all', 'trik.features.risk' => 'all']);
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
});

it('gives read-only every view permission and nothing else', function (): void {
    // except customers' personal data in clear (#85): read-only sees phones masked
    $views = array_values(array_filter(array_keys(app(PermissionRegistry::class)->all()), fn (string $k): bool => str_ends_with($k, '.view') && $k !== 'contacts.pii.view'));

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
    'write an internal note' => ['POST', '/v1/inbox/conversations/{id}/notes', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'manage inbox tags' => ['POST', '/v1/inbox/tags', [], ['owner', 'admin', 'supervisor']],
    'share a quick reply' => ['POST', '/v1/inbox/quick-replies', ['title' => 'x', 'shortcut' => 'x', 'body_ar' => 'x', 'shared' => true], ['owner', 'admin', 'supervisor']],
    'act on conversations in bulk' => ['POST', '/v1/inbox/conversations/bulk', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'read the reports' => ['GET', '/v1/analytics/confirmation', [], ['owner', 'admin', 'supervisor', 'marketer', 'read_only']],
    'see campaigns' => ['GET', '/v1/campaigns', [], ['owner', 'admin', 'supervisor', 'marketer', 'read_only']],
    'create a campaign' => ['POST', '/v1/campaigns', [], ['owner', 'admin', 'marketer']],
    'record consent' => ['PUT', '/v1/contacts/{id}/consent', [], ['owner', 'admin', 'marketer']],
    'see contacts' => ['GET', '/v1/contacts', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only']],
    'see confirmation settings' => ['GET', '/v1/confirmation/settings', [], ['owner', 'admin', 'supervisor', 'agent', 'read_only']],
    'change confirmation settings' => ['PUT', '/v1/confirmation/settings', [], ['owner', 'admin', 'supervisor']],
    'work the call queue' => ['GET', '/v1/calls', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'release a held order' => ['POST', '/v1/orders/{id}/hold/release', [], ['owner', 'admin', 'supervisor']],
    'waive a deposit' => ['POST', '/v1/orders/{id}/deposit/waive', [], ['owner', 'admin', 'supervisor']],
    'mark a deposit received' => ['POST', '/v1/orders/{id}/deposit/received', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'change workspace settings' => ['PATCH', '/v1/workspace/settings', [], ['owner', 'admin']],
    'read the audit log' => ['GET', '/v1/workspace/audit', [], ['owner', 'admin', 'read_only']],
    'change a member' => ['PATCH', '/v1/workspace/members/{id}', ['role' => 'agent'], ['owner', 'admin']],
    'disconnect a number' => ['DELETE', '/v1/whatsapp/numbers/{id}', [], ['owner', 'admin']],
    'see stores' => ['GET', '/v1/commerce/stores', [], ['owner', 'admin', 'supervisor', 'read_only']],
    // the rest of the privilege boundary: team, settings, money and personal data stay with owners and admins
    'invite someone' => ['POST', '/v1/workspace/invitations', ['email' => 'new@example.com', 'role' => 'agent'], ['owner', 'admin']],
    'see invitations' => ['GET', '/v1/workspace/invitations', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only']],
    'remove a member' => ['DELETE', '/v1/workspace/members/{id}', [], ['owner', 'admin']],
    'create a role' => ['POST', '/v1/workspace/roles', [], ['owner', 'admin']],
    'see support access' => ['GET', '/v1/workspace/support-access', [], ['owner', 'admin']],
    'read the audit actions' => ['GET', '/v1/workspace/audit/actions', [], ['owner', 'admin', 'read_only']],
    'cancel an order' => ['POST', '/v1/orders/{id}/cancel', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'confirm orders in bulk' => ['POST', '/v1/confirmation/bulk', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'create an order' => ['POST', '/v1/orders', [], ['owner', 'admin', 'supervisor', 'agent']],
    'book a shipment' => ['POST', '/v1/orders/{id}/shipment', [], ['owner', 'admin']],
    'send a campaign' => ['POST', '/v1/campaigns/{id}/send', [], ['owner', 'admin', 'marketer']],
    'import consent' => ['POST', '/v1/contacts/consent/imports', [], ['owner', 'admin', 'marketer']],
    'send a WhatsApp message' => ['POST', '/v1/whatsapp/numbers/{id}/messages', [], ['owner', 'admin', 'supervisor', 'agent']],
    'read the message log' => ['GET', '/v1/whatsapp/numbers/{id}/messages', [], ['owner', 'admin', 'supervisor', 'agent', 'read_only']],
    'manage templates' => ['POST', '/v1/whatsapp/numbers/{id}/templates', [], ['owner', 'admin']],
    'see privacy requests' => ['GET', '/v1/compliance/requests', [], ['owner', 'admin', 'read_only']],
    'export a customer\'s data' => ['GET', '/v1/compliance/requests/{id}/export', [], ['owner', 'admin']],
    'see risk settings' => ['GET', '/v1/risk/settings', [], ['owner', 'admin', 'supervisor', 'read_only']],
    'change risk settings' => ['PUT', '/v1/risk/settings', [], ['owner', 'admin']],
    'change courier settings' => ['PUT', '/v1/couriers/settings', [], ['owner', 'admin']],
    'change pilot targets' => ['PUT', '/v1/analytics/pilot', [], ['owner', 'admin']],
    'connect a store' => ['POST', '/v1/commerce/shopify/install', [], ['owner', 'admin']],
    // teams, working hours and the inbox rules (#84, #59, #58, #132, #231)
    'see the inbox rules' => ['GET', '/v1/team/rules', [], ['owner', 'admin', 'supervisor', 'read_only']],
    'change the inbox rules' => ['PATCH', '/v1/team/rules', [], ['owner', 'admin']],
    'see teams' => ['GET', '/v1/team/teams', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'read_only']],
    'see the inbox rules' => ['GET', '/v1/team/rules', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'read_only']],
    'see one\'s own status and load' => ['GET', '/v1/team/agents/me', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only']],
    'create a team' => ['POST', '/v1/team/teams', [], ['owner', 'admin']],
    'see the team panel' => ['GET', '/v1/team/agents', [], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only']],
    'set one\'s own status' => ['PUT', '/v1/team/agents/me/status', ['status' => 'away'], ['owner', 'admin', 'supervisor', 'agent', 'confirmation_agent']],
    'change an agent' => ['PATCH', '/v1/team/agents/{id}', [], ['owner', 'admin']],
    'read response times' => ['GET', '/v1/team/response-times', [], ['owner', 'admin', 'supervisor', 'marketer', 'read_only']],
]);

it('lets no new role change its own role, or make anyone an owner or admin', function (WorkspaceRole $role): void {
    $member = teammate($this->ws, $role);
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $as = function () use ($member): TestCase {
        app('auth')->forgetGuards();
        app(PermissionGate::class)->forget();

        return test()->flushHeaders()->withHeaders($member['headers']);
    };

    $as()->patchJson("/v1/workspace/members/{$member['user']->id}", ['role' => 'admin'])->assertForbidden();
    $as()->patchJson("/v1/workspace/members/{$agent['user']->id}", ['role' => 'admin'])->assertForbidden();
    $as()->postJson('/v1/workspace/invitations', ['email' => 'boss@example.com', 'role' => 'owner'])->assertForbidden();
    $as()->postJson('/v1/workspace/roles', ['name' => 'Boss', 'permissions' => ['*']])->assertForbidden();
    $as()->getJson('/v1/workspace/permissions')->assertJsonPath('data.role', $role->value);
})->with([WorkspaceRole::Supervisor, WorkspaceRole::ConfirmationAgent, WorkspaceRole::Marketer, WorkspaceRole::ReadOnly]);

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
