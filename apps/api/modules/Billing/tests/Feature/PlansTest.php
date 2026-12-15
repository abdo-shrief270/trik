<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Notification;
use Modules\Billing\Application\Plans;
use Modules\Platform\Domain\PlatformRole;

require_once __DIR__.'/../BillingHelpers.php';
require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

/*
 * Plans in the catalog, edited in Trik HQ by owner staff. The rule: a change applies to new subscriptions and from each
 * subscription's next renewal, never to a running term (the subscription keeps a copy of its plan's terms).
 */

function planInvoices(array $h): array
{
    return inboxAs($h)->getJson('/v1/billing/invoices')->assertOk()->json('data');
}

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'sanctum.expiration' => null]);
    $this->owner = paSignIn(paUser(PlatformRole::Owner));
    $this->seller = ownerWithWorkspace('Plan Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
});

it('seeds the launch prices and limits', function (): void {
    $plans = paAs($this->owner)->getJson('/v1/admin/billing/plans')->assertOk()->json('data');
    expect(array_column($plans, 'key'))->toBe(['starter', 'growth', 'pro'])
        ->and(array_map(fn (array $p): array => [$p['monthly_price'], $p['included_orders'], $p['overage_price'], $p['seats'], $p['numbers'], $p['daily_broadcast_limit'], $p['annual_discount_percent']], $plans))
        ->toBe([[49_900, 300, 150, 1, 1, 10_000, 15], [149_900, 1_500, 100, 5, 2, 50_000, 15], [399_900, 5_000, 75, 50, 5, 250_000, 15]])
        ->and($plans[0])->toMatchArray(['names' => ['ar' => 'البداية', 'en' => 'Starter'], 'active' => true, 'version' => 1, 'updated_by' => null]);
});

it('lets only owner staff read and change plans', function (): void {
    foreach ([PlatformRole::Finance, PlatformRole::Admin, PlatformRole::Support] as $role) {
        $hq = paSignIn(paUser($role));
        paAs($hq)->getJson('/v1/admin/billing/plans')->assertForbidden();
        paAs($hq)->patchJson('/v1/admin/billing/plans/starter', ['monthly_price' => 1, 'reason' => 'cheap'])->assertForbidden();
    }
    // a seller never reaches HQ (the admin API does not advertise itself)
    inboxAs($this->h)->getJson('/v1/admin/billing/plans')->assertNotFound();
    inboxAs($this->h)->patchJson('/v1/admin/billing/plans/starter', ['monthly_price' => 1, 'reason' => 'cheap'])->assertNotFound();
    expect(Catalog::table('billing_plans')->where('key', 'starter')->value('monthly_price'))->toBe(49_900);
});

it('needs a fresh step-up to change a plan', function (): void {
    $this->travel(11)->minutes(); // signing in counted as a step-up; it's stale now
    paAs($this->owner)->getJson('/v1/admin/billing/plans')->assertOk(); // reading needs none
    paAs($this->owner)->patchJson('/v1/admin/billing/plans/starter', ['monthly_price' => 1, 'reason' => 'cheap'])
        ->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
    expect(Catalog::table('billing_plans')->where('key', 'starter')->value('monthly_price'))->toBe(49_900)
        ->and(Catalog::table('platform_audit_events')->where('action', 'billing.plan_changed')->count())->toBe(0);
});

it('changes only the fields sent, audits before and after, and serves the change at once', function (): void {
    paAs($this->owner)->patchJson('/v1/admin/billing/plans/growth', ['monthly_price' => 159_900, 'daily_broadcast_limit' => 60_000, 'name_ar' => 'النمو بلس', 'reason' => 'new prices 2027'])
        ->assertOk()->assertJsonPath('data.monthly_price', 159_900)->assertJsonPath('data.annual_price', intdiv(159_900 * 12 * 85, 100))
        ->assertJsonPath('data.names.ar', 'النمو بلس')->assertJsonPath('data.version', 2)->assertJsonPath('data.included_orders', 1_500);
    $audit = Catalog::table('platform_audit_events')->where('action', 'billing.plan_changed')->first();
    expect($audit->reason)->toBe('new prices 2027')->and($audit->target_id)->toBe('growth')
        ->and(json_decode((string) $audit->data, true))->toMatchArray([
            'plan' => 'growth', 'version' => 2,
            'before' => ['name_ar' => 'النمو', 'monthly_price' => 149_900, 'daily_broadcast_limit' => 50_000],
            'after' => ['name_ar' => 'النمو بلس', 'monthly_price' => 159_900, 'daily_broadcast_limit' => 60_000],
        ]);
    app('auth')->forgetGuards();
    expect(test()->flushHeaders()->getJson('/v1/billing/plans')->json('data.1'))->toMatchArray(['monthly_price' => 159_900, 'daily_broadcast_limit' => 60_000]);

    // the same values again: no new version, nothing audited
    paAs($this->owner)->patchJson('/v1/admin/billing/plans/growth', ['monthly_price' => 159_900, 'reason' => 'again'])->assertOk()->assertJsonPath('data.version', 2);
    expect(Catalog::table('platform_audit_events')->where('action', 'billing.plan_changed')->count())->toBe(1);
});

it('refuses forged fields, strings for numbers, out-of-range values and unknown plans', function (): void {
    $patch = fn (array $body, string $plan = 'starter') => paAs($this->owner)->patchJson("/v1/admin/billing/plans/{$plan}", ['reason' => 'test change', ...$body]);
    $patch(['version' => 99])->assertUnprocessable();
    $patch(['key' => 'free'])->assertUnprocessable();
    $patch(['updated_by' => '00000000-0000-0000-0000-000000000000'])->assertUnprocessable();
    $patch(['monthly_price' => '1000'])->assertUnprocessable();
    $patch(['monthly_price' => 10.5])->assertUnprocessable();
    $patch(['monthly_price' => -1])->assertUnprocessable();
    $patch(['annual_discount_percent' => 101])->assertUnprocessable();
    $patch(['seats' => 0])->assertUnprocessable();
    $patch(['active' => 'false'])->assertUnprocessable();
    $patch(['name_en' => '   '])->assertUnprocessable();
    paAs($this->owner)->patchJson('/v1/admin/billing/plans/starter', ['monthly_price' => 1])->assertUnprocessable(); // a reason is required
    $patch(['monthly_price' => 1], 'enterprise')->assertNotFound();
    $patch(['active' => false], 'growth')->assertStatus(409)->assertJsonPath('code', 'plan-trial-hidden');
    expect(Catalog::table('billing_plans')->where('key', 'starter')->value('version'))->toBe(1);
});

it('hides a plan from new subscribers, while those on it keep it', function (): void {
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'pro'])->assertOk();
    paAs($this->owner)->patchJson('/v1/admin/billing/plans/pro', ['active' => false, 'reason' => 'retired'])->assertOk()->assertJsonPath('data.active', false);

    app('auth')->forgetGuards();
    expect(array_column(test()->flushHeaders()->getJson('/v1/billing/plans')->json('data'), 'key'))->toBe(['starter', 'growth']);
    $other = ownerWithWorkspace('New Store');
    billPost($other['headers'], '/v1/billing/subscription', ['plan' => 'pro'])->assertUnprocessable();
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.plan.key'))->toBe('pro');
});

it('never changes a running term: the new price and bundle apply from the next renewal', function (): void {
    $r = billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    billPost($this->h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();

    // mid-term: dearer, a smaller bundle and dearer overage
    $this->travel(10)->days();
    // (HQ staff sessions expire after an hour of travel: the change as HQ's PlanEditor makes it)
    setPlan('starter', ['monthly_price' => 59_900, 'included_orders' => 1, 'overage_price' => 500, 'version' => 2]);
    foreach (['A', 'B', 'C'] as $id) {
        billOrder($this->ws, $id);
    }
    // the running term keeps its terms: the bundle is still 300
    expect(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data'))->toMatchArray(['included' => 300, 'overage_orders' => 0])
        ->and(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.plan'))->toMatchArray(['monthly_price' => 49_900, 'included_orders' => 300]);

    // the renewal bills the new price for the next term, and the month that ended at its old terms (no overage)
    $this->travel(21)->days();
    billCycle($this->ws);
    $invoice = planInvoices($this->h)[0];
    expect($invoice['kind'])->toBe('subscription')->and(array_column($invoice['lines'], 'type'))->toBe(['plan'])->and($invoice['total'])->toBe(59_900)
        ->and(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.plan'))->toMatchArray(['monthly_price' => 59_900, 'included_orders' => 1, 'overage_price' => 500]);

    // from now on the new terms count
    billOrder($this->ws, 'D');
    billOrder($this->ws, 'E');
    $this->travel(1)->months();
    billCycle($this->ws);
    expect(planInvoices($this->h)[0]['lines'][1])->toMatchArray(['type' => 'overage', 'quantity' => 1, 'unit_amount' => 500]);
});

it('gives a trial the trial plan\'s terms and a chosen plan its terms when the first term starts', function (): void {
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter'])->assertOk();
    setPlan('starter', ['monthly_price' => 69_900]);
    $this->travel(15)->days();
    billCycle($this->ws);
    // the first term is a new subscription: the price as it is when it starts
    expect(planInvoices($this->h)[0])->toMatchArray(['kind' => 'subscription', 'plan' => 'starter', 'total' => 69_900]);
});

it('reads the catalogue through a cache that an edit refreshes at once', function (): void {
    expect(app(Plans::class)->get('pro')->monthlyPrice)->toBe(399_900);
    paAs($this->owner)->patchJson('/v1/admin/billing/plans/pro', ['monthly_price' => 299_900, 'reason' => 'promo'])->assertOk();
    expect(app(Plans::class)->get('pro')->monthlyPrice)->toBe(299_900);
    // a direct write (no generation bump) is not seen until the cache is invalidated: reads are cached
    Catalog::table('billing_plans')->where('key', 'pro')->update(['monthly_price' => 1]);
    expect(app(Plans::class)->get('pro')->monthlyPrice)->toBe(299_900);
    Plans::invalidate();
    expect(app(Plans::class)->get('pro')->monthlyPrice)->toBe(1);
});
