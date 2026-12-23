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

    inboxAs($agent['headers'])->getJson('/v1/workspace/settings')->assertOk()->assertExactJson(['data' => ['timezone' => 'Africa/Cairo', 'currency' => 'EGP', 'country' => 'EG', 'calendar' => 'gregorian', 'calling_code' => '20', 'currency_minor_digits' => 2, 'without_store' => false]]);
});

it('lets owners and admins change the time zone and currency, audited', function (): void {
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['timezone' => 'Asia/Riyadh', 'currency' => 'SAR'])->assertOk()
        ->assertExactJson(['data' => ['timezone' => 'Asia/Riyadh', 'currency' => 'SAR', 'country' => 'EG', 'calendar' => 'gregorian', 'calling_code' => '20', 'currency_minor_digits' => 2, 'without_store' => false]]);
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['currency' => 'SAR'])->assertOk(); // no change, no audit

    $audit = inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('action', 'workspace.settings_changed')->get());
    expect($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]->data, true))->toEqual(['from' => ['timezone' => 'Africa/Cairo', 'currency' => 'EGP'], 'to' => ['timezone' => 'Asia/Riyadh', 'currency' => 'SAR']])
        ->and(app(WorkspaceLocale::class)->timezone($this->ws))->toBe('Asia/Riyadh')
        ->and(WorkspaceLocale::money(95000, 'SAR'))->toBe('950 ر.س')
        ->and(WorkspaceLocale::money(95050, 'EGP', 'en'))->toBe('950.50 EGP');
});

it('remembers that a shop has no store, audited once', function (): void {
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['without_store' => true])->assertOk()->assertJsonPath('data.without_store', true)->assertJsonPath('data.currency', 'EGP');
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['without_store' => true])->assertOk(); // no change, no audit
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['without_store' => 'maybe'])->assertUnprocessable();
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->patchJson('/v1/workspace/settings', ['without_store' => false])->assertForbidden();
    inboxAs($agent['headers'])->getJson('/v1/workspace/settings')->assertOk()->assertJsonPath('data.without_store', true);

    $audit = inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('action', 'workspace.settings_changed')->get());
    expect($audit)->toHaveCount(1)->and(json_decode((string) $audit[0]->data, true))->toBe(['to' => ['without_store' => true], 'from' => ['without_store' => false]]);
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

        inboxAs($headers)->patchJson('/v1/workspace/settings', ['country' => 'AE', 'calendar' => 'hijri'])->assertOk()->assertJsonPath('data.calling_code', '971');

        expect((array) DB::connection('shard_2')->table('workspaces')->where('id', $ws)->first(['timezone', 'currency', 'country', 'calendar']))
            ->toBe(['timezone' => 'Asia/Dubai', 'currency' => 'AED', 'country' => 'AE', 'calendar' => 'hijri']);
        inWs($ws, fn () => expect(app(WorkspaceLocale::class)->get($ws))->toBe(['timezone' => 'Asia/Dubai', 'currency' => 'AED', 'country' => 'AE', 'calendar' => 'hijri']));
    } finally {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});

it('sets a Gulf country and the Hijri calendar behind the gulf flag (#296)', function (): void {
    $h = $this->owner['headers'];
    inboxAs($h)->patchJson('/v1/workspace/settings', ['country' => 'SA', 'currency' => 'SAR', 'timezone' => 'Asia/Riyadh', 'calendar' => 'hijri'])->assertOk()
        ->assertExactJson(['data' => ['timezone' => 'Asia/Riyadh', 'currency' => 'SAR', 'country' => 'SA', 'calendar' => 'hijri', 'calling_code' => '966', 'currency_minor_digits' => 2, 'without_store' => false]]);
    inboxAs($h)->patchJson('/v1/workspace/settings', ['currency' => 'KWD'])->assertOk()->assertJsonPath('data.currency_minor_digits', 3);
    inboxAs($h)->patchJson('/v1/workspace/settings', ['country' => 'JO'])->assertUnprocessable();
    inboxAs($h)->patchJson('/v1/workspace/settings', ['calendar' => 'julian'])->assertUnprocessable();

    // a Saudi workspace reads local numbers as Saudi ones
    inboxAs([...$h, 'Idempotency-Key' => 'o-1'])->postJson('/v1/orders', [
        'customer_phone' => '0501234567', 'customer_name' => 'Sara', 'items' => [['title' => 'x', 'quantity' => 1, 'unit_price' => 1000]],
    ])->assertCreated()->assertJsonPath('data.customer.phone', '966501234567');

    // Kuwait, Qatar, Bahrain and Oman: local numbers are 8 bare digits
    foreach (['KW' => ['965', '50012345'], 'QA' => ['974', '33123456'], 'BH' => ['973', '36001234'], 'OM' => ['968', '92123456']] as $country => [$code, $local]) {
        inboxAs($h)->patchJson('/v1/workspace/settings', ['country' => $country])->assertOk()->assertJsonPath('data.calling_code', $code);
        inboxAs([...$h, 'Idempotency-Key' => "o-{$country}"])->postJson('/v1/orders', [
            'customer_phone' => $local, 'customer_name' => 'Sara', 'items' => [['title' => 'x', 'quantity' => 1, 'unit_price' => 1000]],
        ])->assertCreated()->assertJsonPath('data.customer.phone', $code.$local);
    }

    // the flag off: only the defaults
    config(['trik.features.gulf' => 'none']);
    inboxAs($h)->patchJson('/v1/workspace/settings', ['country' => 'AE'])->assertForbidden()->assertJsonPath('code', 'feature-disabled');
    inboxAs($h)->patchJson('/v1/workspace/settings', ['country' => 'EG', 'calendar' => 'gregorian'])->assertOk();
});
