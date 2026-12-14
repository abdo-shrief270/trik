<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Billing\Infrastructure\Notifications\BillingNotice;

require_once __DIR__.'/../BillingHelpers.php';

/* The hourly cycle across workspaces and shards (ADR 0015). */

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'sanctum.expiration' => null]);
});

it('starts trials and ends them from the scheduler, only where billing is on, never in lab or suspended workspaces', function (): void {
    if (secondShardIsConfigured()) {
        $this->markTestSkipped('The two-shard run covers the command below.');
    }
    // the command reads across workspaces on the owner connection: here the test's own connection, as the owner role,
    // so it sees this test's (uncommitted) workspaces
    DB::statement('set local role '.DB::selectOne('select session_user as u')->u);
    config(['shards.shards' => [1 => ['app' => 'pgsql', 'owner' => 'pgsql']]]);
    $on = ownerWithWorkspace('On');
    $off = ownerWithWorkspace('Off');
    $lab = ownerWithWorkspace('Lab');
    $suspended = ownerWithWorkspace('Suspended');
    Catalog::table('workspaces')->where('id', $lab['workspace'])->update(['sandbox' => true]);
    Catalog::table('workspaces')->where('id', $suspended['workspace'])->update(['suspended_at' => now()]);
    config(['trik.features.billing' => implode(',', [$on['workspace'], $lab['workspace'], $suspended['workspace']])]);

    $this->artisan('billing:cycle')->assertSuccessful();
    $subs = fn (): array => DB::table('billing_subscriptions')->pluck('status', 'workspace_id')->all();
    expect($subs())->toBe([$on['workspace'] => 'trialing']);

    $this->travel(15)->days();
    $this->artisan('billing:cycle')->assertSuccessful();
    expect($subs())->toBe([$on['workspace'] => 'expired']);
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n): bool => $n->kind === 'trial_ended' && $n->workspace === 'On');
});

describe('two shards', function (): void {
    beforeEach(function (): void {
        $this->shard2 = useSecondShard();
        config(['shards.placement' => 2]);
        $this->seller = ownerWithWorkspace('Shard Two');
        $this->ws = $this->seller['workspace'];
        $this->h = $this->seller['headers'];
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it('keeps subscriptions, usage, invoices and payments on the workspace\'s shard, and routes the gateway\'s webhook there', function (): void {
        // one second for the order and the payment: timestamps are stored to the second, and the usage period starts at
        // the payment, so an order in the second before it wouldn't count (a flake on slower runs)
        $this->freezeSecond();
        expect(shardOf($this->ws)->getName())->toBe('shard_2');
        billOrder($this->ws, 'S2-1');
        $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
        billWebhook(['payment_id' => $r['checkout']['payment_id'], 'status' => 'paid', 'save_method' => true])->assertOk();

        expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('active')
            ->and(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data.used'))->toBe(1);
        foreach (['billing_subscriptions', 'billing_usage', 'billing_invoices', 'billing_payments', 'billing_payment_methods'] as $table) {
            expect(inWs($this->ws, fn () => $this->shard2->table($table)->where('workspace_id', $this->ws)->count()))->toBeGreaterThan(0)
                ->and(DB::connection('owner')->table($table)->where('workspace_id', $this->ws)->count())->toBe(0);
        }

        // the cycle finds it there a month on
        $this->travel(1)->months();
        secondShardIsConfigured() ? billCycle($this->ws) : $this->artisan('billing:cycle')->assertSuccessful();
        expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data'))->toHaveCount(2);
    });
});
