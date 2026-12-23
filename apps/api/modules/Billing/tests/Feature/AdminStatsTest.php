<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardMirror;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Platform\Domain\PlatformRole;

require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

/* Figures for Trik HQ's plans and coupons screens (ui-refresh H15, H16). */

beforeEach(function (): void {
    Notification::fake();
    $this->owner = paSignIn(paUser(PlatformRole::Owner));
});

function bsSubscription(string $ws, string $plan, string $status, string $interval = 'month', int $monthly = 149900, int $discount = 20, string $currency = 'EGP'): void
{
    inWs($ws, fn () => DB::table('billing_subscriptions')->insert([
        'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'plan' => $plan, 'status' => $status, 'interval' => $interval, 'currency' => $currency,
        'anchor_at' => now(), 'period_start' => now()->subDays(3), 'period_end' => now()->addDays(27), 'term_ends_at' => now()->addDays(27),
        'terms' => json_encode(['key' => $plan, 'name_en' => ucfirst($plan), 'name_ar' => $plan, 'monthly_price' => $monthly, 'annual_discount_percent' => $discount]),
    ]));
}

it('adds subscriptions and monthly revenue per plan, yearly at its discounted twelfth, lab workspaces left out', function (): void {
    bsSubscription(ownerWithWorkspace('A')['workspace'], 'growth', 'active');
    bsSubscription(ownerWithWorkspace('B')['workspace'], 'growth', 'active', 'year');
    bsSubscription(ownerWithWorkspace('C')['workspace'], 'growth', 'trialing');
    bsSubscription(ownerWithWorkspace('D')['workspace'], 'growth', 'past_due', currency: 'SAR', monthly: 13900);
    $lab = ownerWithWorkspace('Lab');
    Catalog::table('workspaces')->where('id', $lab['workspace'])->update(['sandbox' => true]);
    app(ShardMirror::class)->workspace($lab['workspace']); // the shard's copy too (ADR 0015)
    bsSubscription($lab['workspace'], 'growth', 'active');

    $res = paAs($this->owner)->getJson('/v1/admin/billing/plans')->assertOk();
    $growth = collect($res->json('data'))->firstWhere('key', 'growth');
    expect($growth['subscriptions'])->toMatchArray(['active' => 2, 'trialing' => 1, 'past_due' => 1, 'cancelled' => 0])
        ->and($growth['monthly_revenue'])->toBe(['EGP' => 149900 + 119920, 'SAR' => 13900])
        ->and(collect($res->json('data'))->firstWhere('key', 'pro')['subscriptions']['active'])->toBe(0)
        ->and($res->json('meta'))->toBe(['workspaces' => 4, 'monthly_revenue' => ['EGP' => 269820, 'SAR' => 13900]]);
});

it('lists the latest coupon uses with who applied them, for billing staff only', function (): void {
    $coupon = paAs($this->owner)->postJson('/v1/admin/billing/coupons', ['code' => 'WINTER20', 'kind' => 'percent', 'value' => 20, 'duration' => 'once', 'reason' => 'winter'])
        ->assertCreated()->json('data');
    $seller = ownerWithWorkspace('Laila Fashion');
    inWs($seller['workspace'], fn () => Catalog::table('billing_coupon_redemptions')->insert([
        'id' => (string) Str::uuid7(), 'coupon_id' => $coupon['id'], 'workspace_id' => $seller['workspace'], 'redeemed_at' => now(),
    ]));

    $uses = paAs($this->owner)->getJson('/v1/admin/billing/coupons/uses')->assertOk()->json('data');
    expect($uses)->toHaveCount(1)
        ->and($uses[0])->toMatchArray(['code' => 'WINTER20', 'workspace_id' => $seller['workspace'], 'workspace_name' => 'Laila Fashion', 'applied_by_staff' => null]);
    paAs($this->owner)->getJson('/v1/admin/billing/coupons/uses?limit=500')->assertUnprocessable();
    $support = paSignIn(paUser(PlatformRole::Support));
    paAs($support)->getJson('/v1/admin/billing/coupons/uses')->assertForbidden();
});
