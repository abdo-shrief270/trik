<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Domain\WorkspaceRole;

beforeEach(function (): void {
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
});

it('starts in Cairo time and Egyptian pounds', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);

    inboxAs($agent['headers'])->getJson('/v1/workspace/settings')->assertOk()->assertExactJson(['data' => ['timezone' => 'Africa/Cairo', 'currency' => 'EGP']]);
});

it('lets owners and admins change the time zone and currency, audited', function (): void {
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['timezone' => 'Asia/Riyadh', 'currency' => 'SAR'])->assertOk()
        ->assertExactJson(['data' => ['timezone' => 'Asia/Riyadh', 'currency' => 'SAR']]);
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['currency' => 'SAR'])->assertOk(); // no change, no audit

    $audit = inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('action', 'workspace.settings_changed')->get());
    expect($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]->data, true))->toEqual(['from' => ['timezone' => 'Africa/Cairo', 'currency' => 'EGP'], 'to' => ['timezone' => 'Asia/Riyadh', 'currency' => 'SAR']])
        ->and(app(WorkspaceLocale::class)->timezone($this->ws))->toBe('Asia/Riyadh')
        ->and(WorkspaceLocale::money(95000, 'SAR'))->toBe('950 ر.س')
        ->and(WorkspaceLocale::money(95050, 'EGP', 'en'))->toBe('950.50 EGP');
});

it('refuses unknown zones and currencies, and agents', function (): void {
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['timezone' => 'Mars/Olympus'])->assertUnprocessable();
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['currency' => 'BTC'])->assertUnprocessable();
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['timezone' => ['x']])->assertUnprocessable();

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->patchJson('/v1/workspace/settings', ['currency' => 'USD'])->assertForbidden();

    $other = ownerWithWorkspace('Other');
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->patchJson('/v1/workspace/settings', ['currency' => 'USD'])->assertForbidden();
    expect(app(WorkspaceLocale::class)->get($this->ws)['currency'])->toBe('EGP');
});

it('copies the settings to the workspace\'s shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2]);
    try {
        $owner = User::factory()->create();
        $ws = app(CreateWorkspace::class)->handle('Shard Two', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws];

        inboxAs($headers)->patchJson('/v1/workspace/settings', ['timezone' => 'Asia/Dubai', 'currency' => 'AED'])->assertOk();

        expect((array) DB::connection('shard_2')->table('workspaces')->where('id', $ws)->first(['timezone', 'currency']))->toBe(['timezone' => 'Asia/Dubai', 'currency' => 'AED']);
        inWs($ws, fn () => expect(app(WorkspaceLocale::class)->get($ws))->toBe(['timezone' => 'Asia/Dubai', 'currency' => 'AED']));
    } finally {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});
