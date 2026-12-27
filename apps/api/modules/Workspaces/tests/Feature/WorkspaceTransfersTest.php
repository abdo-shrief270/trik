<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Domain\OrganizationAuditActions;
use Modules\Workspaces\Domain\OrganizationRole;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Http\Middleware\ResolveOrganization;
use Modules\Workspaces\Infrastructure\Models\OrganizationMember;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

function transferAs(User $user, string $orgId, ?string $key = null): TestCase
{
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    return test()->flushHeaders()->withHeaders(array_filter([
        'Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken,
        ResolveOrganization::HEADER => $orgId,
        'Idempotency-Key' => $key,
    ]));
}

beforeEach(function (): void {
    $this->seller = User::factory()->create();
    $this->ws = app(CreateWorkspace::class)->forUser('Brand A', $this->seller->id);
    app(CreateWorkspace::class)->forUser('Brand B', $this->seller->id);
    $this->from = $this->ws->organizationId;
    $this->agent = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $this->agent->id, 'role' => WorkspaceRole::Agent]);

    $this->buyer = User::factory()->create();
    $this->to = app(CreateWorkspace::class)->forUser('Buyer HQ', $this->buyer->id)->organizationId;
});

it('moves a workspace when both owners agree, keeping its people', function (): void {
    $t = transferAs($this->seller, $this->from, (string) Str::uuid())->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'keep'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.direction', 'outgoing')->assertJsonPath('data.workspace.name', 'Brand A')->json('data.id');
    transferAs($this->seller, $this->from, (string) Str::uuid())->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'keep'])
        ->assertConflict()->assertJsonPath('code', 'transfer-open');

    // the asking side can't accept its own request; the other side sees it as incoming
    transferAs($this->seller, $this->from)->postJson("/v1/organization/transfers/{$t}/accept")->assertNotFound();
    transferAs($this->buyer, $this->to)->getJson('/v1/organization/transfers')->assertOk()->assertJsonPath('data.0.direction', 'incoming');
    transferAs($this->buyer, $this->to)->postJson("/v1/organization/transfers/{$t}/accept")->assertOk()->assertJsonPath('data.status', 'accepted');

    expect(Catalog::table('workspaces')->where('id', $this->ws->id)->value('organization_id'))->toBe($this->to)
        ->and(WorkspaceMember::query()->where('workspace_id', $this->ws->id)->where('user_id', $this->buyer->id)->value('role'))->toBe(WorkspaceRole::Owner)
        ->and(WorkspaceMember::query()->where('workspace_id', $this->ws->id)->where('user_id', $this->agent->id)->exists())->toBeTrue()
        ->and(OrganizationMember::query()->where('organization_id', $this->to)->where('user_id', $this->agent->id)->value('role'))->toBe(OrganizationRole::Member)
        ->and(OrganizationMember::query()->where('organization_id', $this->to)->where('user_id', $this->seller->id)->value('role'))->toBe(OrganizationRole::Member);

    // both organization logs, and the workspace's own
    foreach ([[$this->seller, $this->from], [$this->buyer, $this->to]] as [$user, $org]) {
        $actions = collect(transferAs($user, $org)->getJson('/v1/organization/audit?workspace='.$this->ws->id)->assertOk()->json('data'))->pluck('action')
            ->filter(fn (string $a): bool => str_starts_with($a, 'workspace.transfer_'))->values()->all();
        expect($actions)->toBe(['workspace.transfer_accepted', 'workspace.transfer_requested']);
    }
    expect(inWs($this->ws->id, fn () => Catalog::table('workspaces_audit_events')->where('action', 'workspace.transferred')->count()))->toBe(1);
    transferAs($this->buyer, $this->to)->postJson("/v1/organization/transfers/{$t}/accept")->assertConflict()->assertJsonPath('code', 'transfer-closed');
});

it('can take the people out, be declined, cancelled, or expire', function (): void {
    $ask = fn (string $memberships) => transferAs($this->seller, $this->from, (string) Str::uuid())->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => $this->to, 'memberships' => $memberships])->assertCreated()->json('data.id');
    $t1 = $ask('keep');
    transferAs($this->buyer, $this->to)->deleteJson("/v1/organization/transfers/{$t1}")->assertOk()->assertJsonPath('data.status', 'declined');
    $t2 = $ask('keep');
    transferAs($this->seller, $this->from)->deleteJson("/v1/organization/transfers/{$t2}")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $t3 = $ask('keep');
    $this->travel(8)->days();
    transferAs($this->buyer, $this->to)->postJson("/v1/organization/transfers/{$t3}/accept")->assertConflict()->assertJsonPath('code', 'transfer-expired');
    expect(collect(transferAs($this->seller, $this->from)->getJson('/v1/organization/transfers')->json('data'))->firstWhere('id', $t3)['status'])->toBe('expired');

    $t4 = $ask('remove');
    transferAs($this->buyer, $this->to)->postJson("/v1/organization/transfers/{$t4}/accept")->assertOk();
    expect(WorkspaceMember::query()->where('workspace_id', $this->ws->id)->pluck('user_id')->all())->toBe([$this->buyer->id]);
});

it('is for owners of the two organizations only, and refuses what cannot move', function (): void {
    $admin = User::factory()->create();
    OrganizationMember::query()->create(['organization_id' => $this->from, 'user_id' => $admin->id, 'role' => OrganizationRole::Admin]);
    transferAs($admin, $this->from, 'k1')->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'keep'])->assertForbidden();
    transferAs($admin, $this->from)->getJson('/v1/organization/transfers')->assertForbidden();

    // another organization's workspace, an unknown or the same organization, a bad memberships value, no key
    $outsiderWs = app(CreateWorkspace::class)->forUser('Theirs', $this->buyer->id, $this->to);
    transferAs($this->seller, $this->from, 'k2')->postJson("/v1/organization/workspaces/{$outsiderWs->id}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'keep'])->assertNotFound();
    transferAs($this->seller, $this->from, 'k3')->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => (string) Str::uuid7(), 'memberships' => 'keep'])->assertUnprocessable();
    transferAs($this->seller, $this->from, 'k4')->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => $this->from, 'memberships' => 'keep'])->assertUnprocessable();
    transferAs($this->seller, $this->from, 'k5')->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'all'])->assertUnprocessable();
    transferAs($this->seller, $this->from)->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'keep'])->assertStatus(400);

    // a third organization's owner can't see or answer it
    $t = transferAs($this->seller, $this->from, 'k6')->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'keep'])->assertCreated()->json('data.id');
    $third = User::factory()->create();
    $thirdOrg = app(CreateWorkspace::class)->forUser('Third', $third->id)->organizationId;
    transferAs($third, $thirdOrg)->postJson("/v1/organization/transfers/{$t}/accept")->assertNotFound();
    transferAs($third, $thirdOrg)->deleteJson("/v1/organization/transfers/{$t}")->assertNotFound();
    transferAs($third, $thirdOrg)->getJson('/v1/organization/transfers')->assertOk()->assertJsonCount(0, 'data');
    transferAs($third, $this->to)->getJson('/v1/organization/transfers')->assertForbidden(); // not in that organization

    // the target organization's workspace limit
    config(['trik.limits.max_workspaces_per_organization' => 1]);
    transferAs($this->buyer, $this->to)->postJson("/v1/organization/transfers/{$t}/accept")->assertForbidden()->assertJsonPath('code', 'workspace-limit');
});

it('keeps an organization on one shard', function (): void {
    if (! secondShardIsConfigured()) {
        useSecondShard();
    }
    try {
        $mine = (int) Catalog::table('workspaces')->where('id', $this->ws->id)->value('shard');
        Catalog::table('workspaces')->where('organization_id', $this->to)->update(['shard' => $mine === 1 ? 2 : 1]);
        transferAs($this->seller, $this->from, 'k1')->postJson("/v1/organization/workspaces/{$this->ws->id}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'keep'])
            ->assertConflict()->assertJsonPath('code', 'transfer-cross-shard');
    } finally {
        leaveSecondShard();
    }
});

it('filters the organization log, and labels every action it can hold', function (): void {
    transferAs($this->seller, $this->from)->getJson('/v1/organization/audit?workspace='.$this->ws->id)->assertOk()
        ->assertJsonPath('data.0.workspace_id', $this->ws->id);
    transferAs($this->seller, $this->from)->getJson('/v1/organization/audit?action=bad action')->assertUnprocessable();
    transferAs($this->seller, $this->from)->getJson('/v1/organization/audit?from=2026-12-10&to=2026-12-01')->assertUnprocessable();
    transferAs($this->seller, $this->from)->getJson('/v1/organization/audit?actor='.$this->buyer->id)->assertOk()->assertJsonCount(0, 'data');

    $labels = collect(transferAs($this->seller, $this->from)->getJson('/v1/organization/audit/actions')->assertOk()->json('data'))->keyBy('action');
    expect($labels['workspace.transfer_requested']['label'])->toHaveKeys(['ar', 'en']);

    // every action written to an organization log in the code is labelled
    $written = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('modules'))) as $file) {
        if (str_ends_with((string) $file, '.php') && str_contains((string) $file, '/src/')) {
            preg_match_all("/->(?:organization|workspaceOrganization)\\([^,]+, '([a-z_.]+)'\\s*[,)]/", (string) file_get_contents((string) $file), $m);
            array_push($written, ...$m[1]);
        }
    }
    expect($written)->toContain('billing.plan_chosen', 'workspace.transfer_requested', 'organization.renamed');
    foreach (array_unique($written) as $action) {
        expect(OrganizationAuditActions::has($action))->toBeTrue("unlabelled organization audit action {$action}");
    }
});

it('leaves the previous owners no way in when it moves without its people', function (): void {
    $ws = $this->ws->id;
    inWs($ws, function () use ($ws): void {
        Catalog::table('workspaces_invitations')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'email' => 'friend@example.test', 'role' => 'agent',
            'token_hash' => str_repeat('a', 64), 'invited_by' => $this->seller->id, 'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('developer_api_keys')->insert([
            'id' => $key = (string) Str::uuid7(), 'workspace_id' => $ws, 'name' => 'ERP', 'prefix' => 'trk_live_x', 'key_hash' => str_repeat('b', 64), 'created_by' => $this->seller->id,
        ]);
        DB::table('developer_webhook_subscriptions')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'url' => 'https://hooks.example.test/a', 'secret' => encrypt('s'), 'events' => '["order.created"]', 'created_by' => $this->seller->id,
        ]);
    });

    $t = transferAs($this->seller, $this->from, (string) Str::uuid())->postJson("/v1/organization/workspaces/{$ws}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'remove'])->assertCreated()->json('data.id');
    app()->instance(Realtime::class, $rt = new RecordingRealtime);
    transferAs($this->buyer, $this->to)->postJson("/v1/organization/transfers/{$t}/accept")->assertOk();

    // nor an open tab that goes on hearing what happens in the shop
    expect(array_column($rt->left, 1, 0)[$this->seller->id] ?? [])->toContain("workspace:{$ws}", "inbox:{$ws}", "workspace:{$ws}:orders");

    inWs($ws, function (): void {
        expect(Catalog::table('workspaces_invitations')->whereNull('revoked_at')->whereNull('accepted_at')->count())->toBe(0)
            ->and(DB::table('developer_api_keys')->whereNull('revoked_at')->count())->toBe(0)
            ->and(DB::table('developer_webhook_subscriptions')->where('active', true)->count())->toBe(0);
    });
});

it('keeps keys and webhooks when the people stay', function (): void {
    $ws = $this->ws->id;
    inWs($ws, fn () => DB::table('developer_api_keys')->insert([
        'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'name' => 'ERP', 'prefix' => 'trk_live_y', 'key_hash' => str_repeat('c', 64), 'created_by' => $this->seller->id,
    ]));
    $t = transferAs($this->seller, $this->from, (string) Str::uuid())->postJson("/v1/organization/workspaces/{$ws}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'keep'])->assertCreated()->json('data.id');
    transferAs($this->buyer, $this->to)->postJson("/v1/organization/transfers/{$t}/accept")->assertOk();

    expect(inWs($ws, fn () => DB::table('developer_api_keys')->whereNull('revoked_at')->count()))->toBe(1);
});

it('refuses to move a suspended workspace or one being deleted', function (): void {
    $ws = $this->ws->id;
    $ask = fn (string $key) => transferAs($this->seller, $this->from, $key)->postJson("/v1/organization/workspaces/{$ws}/transfer", ['to_organization_id' => $this->to, 'memberships' => 'keep']);

    // asked while it could move, then suspended: the acceptance is refused too
    $t = $ask('s1')->assertCreated()->json('data.id');
    Catalog::table('workspaces')->where('id', $ws)->update(['suspended_at' => now()]);
    transferAs($this->buyer, $this->to)->postJson("/v1/organization/transfers/{$t}/accept")->assertConflict()->assertJsonPath('code', 'workspace-suspended');
    transferAs($this->seller, $this->from)->deleteJson("/v1/organization/transfers/{$t}")->assertOk();
    $ask('s2')->assertConflict()->assertJsonPath('code', 'workspace-suspended');
    Catalog::table('workspaces')->where('id', $ws)->update(['suspended_at' => null]);

    Catalog::table('platform_workspace_deletions')->insert([
        'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'workspace_name' => 'Brand A', 'status' => 'scheduled', 'reason' => 'asked by the seller',
        'requested_by' => (string) Str::uuid7(), 'requested_by_email' => 'staff@example.test', 'requested_at' => now(), 'run_after' => now()->addDay(),
    ]);
    $ask('s3')->assertConflict()->assertJsonPath('code', 'workspace-deletion-pending');
    expect(Catalog::table('workspaces')->where('id', $ws)->value('organization_id'))->toBe($this->from);
});
