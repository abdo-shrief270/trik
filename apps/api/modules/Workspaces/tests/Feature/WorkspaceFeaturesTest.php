<?php

declare(strict_types=1);

use App\Support\Features\Features;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Workspaces\Domain\WorkspaceRole;

/** GET /v1/workspace/features (#32): what the app shows, by the same rules as the routes' "feature:" gate. */
function overrideFeature(string $ws, string $feature, ?bool $enabled): void
{
    Catalog::transaction(function () use ($ws, $feature, $enabled): void {
        $enabled === null
            ? Catalog::table('workspace_features')->where('workspace_id', $ws)->where('feature', $feature)->delete()
            : Catalog::table('workspace_features')->upsert([['workspace_id' => $ws, 'feature' => $feature, 'enabled' => $enabled, 'reason' => 'test', 'updated_at' => now()]], ['workspace_id', 'feature'], ['enabled']);
        Features::invalidate($ws);
    });
}

beforeEach(function (): void {
    config(['trik.features.inbox' => 'all', 'trik.features.orders' => 'all', 'trik.features.campaigns' => 'none', 'trik.features.commerce' => 'none', 'trik.features.commerce_woocommerce' => 'none', 'trik.features.commerce_sheets' => 'none', 'trik.features.commerce_custom' => 'none', 'trik.features.risk' => 'none']);
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
});

it('lists every feature for any member, by the server defaults', function (): void {
    $reader = teammate($this->ws, WorkspaceRole::ReadOnly);

    inboxAs($reader['headers'])->getJson('/v1/workspace/features')->assertOk()
        ->assertJsonPath('data.features', ['inbox' => true, 'orders' => true, 'commerce' => false, 'commerce_woocommerce' => false, 'commerce_sheets' => false, 'commerce_custom' => false, 'risk' => false, 'campaigns' => false, 'billing' => false, 'contacts' => true, 'whatsapp_onboarding' => true, 'reports' => true,
            // the confirmation power-ups: on outside production by default (none in production)
            'confirmation_ladder' => true, 'call_queue' => true, 'risk_actions' => true, 'deposits' => true, 'deposit_links' => true, 'order_checks' => true, 'upsell' => true, 'outbox' => false, 'go_dispatcher' => false,
            // automations (WP21): on outside production by default (none in production)
            'automations' => true, 'couriers' => true, 'payment_links' => true,
            // organisations, privacy and localisation (WP28): on outside production by default (none in production)
            'branches' => true, 'data_requests' => true, 'retention' => true, 'gulf' => true,
            'media' => true, 'interactive_messages' => true,
            // selling in chat (WP23): the same
            'chat_commerce' => true,
            // the developer platform (WP24): the same
            'developer_api' => true, 'profit' => true, 'ad_spend' => true,
            // CRM depth and supervision (WP27): on outside production by default (none in production)
            'crm' => true, 'supervision' => true,
            // the AI assistant and agent (WP22): the same
            'ai_assist' => true, 'ai_agent' => true,
            // more channels (WP26): the same
            'instagram' => true, 'messenger' => true, 'webchat' => true,
            // the UI refresh's seller APIs: the notifications feed and the command bar, the same
            'notifications' => true, 'command_bar' => true, 'order_exports' => true, 'customer_pages' => true,
            // Trik's pages inside a store: the same
            'store_pages' => true,
            // a number on the seller's own Meta app: the same
            'own_meta_app' => true]);
});

it('agrees with the routes it hides, and follows an HQ override at once', function (): void {
    inboxAs($this->owner['headers'])->getJson('/v1/campaigns')->assertNotFound();
    expect(inboxAs($this->owner['headers'])->getJson('/v1/workspace/features')->json('data.features.campaigns'))->toBeFalse();

    overrideFeature($this->ws, 'campaigns', true);
    inboxAs($this->owner['headers'])->getJson('/v1/campaigns')->assertOk();
    expect(inboxAs($this->owner['headers'])->getJson('/v1/workspace/features')->json('data.features.campaigns'))->toBeTrue();

    // an override off beats a default on
    overrideFeature($this->ws, 'orders', false);
    inboxAs($this->owner['headers'])->getJson('/v1/orders')->assertNotFound();
    expect(inboxAs($this->owner['headers'])->getJson('/v1/workspace/features')->json('data.features.orders'))->toBeFalse();

    overrideFeature($this->ws, 'orders', null);
    expect(inboxAs($this->owner['headers'])->getJson('/v1/workspace/features')->json('data.features.orders'))->toBeTrue();
});

it('names workspaces in a config list, and turns everything on in the System Lab', function (): void {
    $other = ownerWithWorkspace('Other');
    config(['trik.features.risk' => "{$other['workspace']}, 00000000-0000-0000-0000-000000000000"]);

    expect(inboxAs($this->owner['headers'])->getJson('/v1/workspace/features')->json('data.features.risk'))->toBeFalse()
        ->and(inboxAs($other['headers'])->getJson('/v1/workspace/features')->json('data.features.risk'))->toBeTrue();

    Catalog::transaction(function (): void {
        Catalog::table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]);
        Features::invalidate($this->ws);
    });
    expect(array_unique(array_values(inboxAs($this->owner['headers'])->getJson('/v1/workspace/features')->json('data.features'))))->toBe([true]);
});

it('reads the cache once per request, the same answer as each feature alone', function (): void {
    overrideFeature($this->ws, 'commerce', true);
    $all = Features::all($this->ws);

    foreach (Features::known() as $feature) {
        expect($all[$feature])->toBe(Features::enabled($feature, $this->ws));
    }
});

it("never answers for a workspace you don't belong to", function (): void {
    $other = ownerWithWorkspace('Other');
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->getJson('/v1/workspace/features')->assertForbidden();
    inboxAs(['X-Workspace-Id' => $this->ws])->getJson('/v1/workspace/features')->assertUnauthorized();
});

it('works for a workspace on a second shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2]);
    try {
        $owner2 = ownerWithWorkspace('Shard Two');
        expect(shardOf($owner2['workspace'])->getName())->toBe('shard_2');
        overrideFeature($owner2['workspace'], 'campaigns', true);

        inboxAs($owner2['headers'])->getJson('/v1/workspace/features')->assertOk()->assertJsonPath('data.features.campaigns', true);
        inboxAs($owner2['headers'])->getJson('/v1/campaigns')->assertOk();
    } finally {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});
