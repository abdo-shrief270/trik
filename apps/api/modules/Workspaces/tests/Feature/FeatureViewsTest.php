<?php

declare(strict_types=1);

use App\Support\Features\Features;
use App\Support\Features\Memo;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Billing\Application\AccessCache;
use Modules\Billing\Application\Plans;
use Modules\Billing\Application\Subscriptions;
use Modules\Billing\Domain\Plan;
use Modules\Platform\Application\Features\FeatureRules;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Domain\PlatformRole;
use Modules\Workspaces\Application\FeatureViews;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Notifications\FeatureNoticeMail;

require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

/** Feature flags v2, the seller's side: what the screens show, the marks, "ask the owner" and "hide from my team". */
function sellerRules(): FeatureRules
{
    $staff = paUser(PlatformRole::Admin);
    app(StaffContext::class)->set((string) $staff['user']->id, PlatformRole::Admin, (string) $staff['user']->email, 1);

    return app(FeatureRules::class);
}

/** @return array<string, array<string, mixed>> feature => item */
function sellerItems(array $headers): array
{
    return collect(inboxAs($headers)->getJson('/v1/workspace/features')->assertOk()->json('data.items'))->keyBy('feature')->all();
}

beforeEach(function (): void {
    config(['trik.features.campaigns' => 'none', 'trik.features.upsell' => 'none', 'trik.features.instagram' => 'none', 'trik.features.crm' => 'none', 'trik.features.automations' => 'all']);
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
    $this->rules = sellerRules();
    $this->rules->change('upsell', ['state' => 'plans', 'plans' => ['pro'], 'seller_view' => 'locked'], 'pro only');
    $this->rules->change('instagram', ['state' => 'picked', 'seller_view' => 'coming_soon', 'expected_at' => '2027-01-19T08:00:00Z'], 'pilot');
    $this->rules->change('crm', ['state' => 'off'], 'not announced');
    $this->rules->change('automations', ['state' => 'everyone', 'stage' => 'beta'], 'beta');
    Memo::flush();
});

it('shows on, locked and coming soon, and never a hidden feature, a rule, a percent or a reason', function (): void {
    $items = sellerItems($this->agent['headers']);

    expect($items['automations'])->toMatchArray(['view' => 'on', 'badge' => 'beta', 'seen' => false, 'hidden_for_team' => false])
        ->and($items['automations']['new_since'])->not->toBeNull()
        ->and($items['upsell'])->toMatchArray(['view' => 'locked', 'plan' => 'pro', 'badge' => null])
        // the plan's name, as sellers read it; only next to a lock
        ->and($items['upsell']['plan_names'])->toBe(collect(app(Plans::class)->all())->where('key', 'pro')->map(fn (Plan $p): array => ['ar' => $p->nameAr, 'en' => $p->name])->first())
        ->and($items['automations']['plan_names'])->toBeNull()
        ->and($items['instagram'])->toMatchArray(['view' => 'coming_soon', 'expected_at' => '2027-01-19T08:00:00Z'])
        ->and($items)->not->toHaveKeys(['crm', 'campaigns']); // off and hidden; no rule: today's flags, simply absent

    $json = json_encode(inboxAs($this->agent['headers'])->getJson('/v1/workspace/features')->json());
    foreach (['rule', 'percent', 'reason', 'not_in_plan', 'picked', 'workspaces', 'pro only', 'not announced'] as $secret) {
        expect($json)->not->toContain("\"{$secret}\"");
    }
    // the shape it had stays: every feature and a boolean
    expect(inboxAs($this->agent['headers'])->getJson('/v1/workspace/features')->json('data.features.upsell'))->toBeFalse();
});

it('marks a feature seen for this person only', function (): void {
    inboxAs($this->agent['headers'])->postJson('/v1/workspace/features/automations/seen')->assertNoContent();
    inboxAs($this->agent['headers'])->postJson('/v1/workspace/features/automations/seen')->assertNoContent();
    inboxAs($this->agent['headers'])->postJson('/v1/workspace/features/crm/seen')->assertNotFound(); // hidden: unknown to sellers
    inboxAs($this->agent['headers'])->postJson('/v1/workspace/features/teleport/seen')->assertNotFound();

    expect(sellerItems($this->agent['headers'])['automations']['seen'])->toBeTrue()
        ->and(sellerItems($this->owner['headers'])['automations']['seen'])->toBeFalse();
});

it('tells the person once when a coming-soon feature turns on for the shop', function (): void {
    Notification::fake();
    inboxAs($this->agent['headers'])->postJson('/v1/workspace/features/upsell/notify')->assertStatus(409)->assertJsonPath('code', 'feature-not-coming');
    inboxAs($this->agent['headers'])->postJson('/v1/workspace/features/instagram/notify')->assertOk()->assertJsonPath('data.notify', true);
    expect(sellerItems($this->agent['headers'])['instagram']['notify'])->toBeTrue();

    Artisan::call('platform:features-tick');
    Notification::assertNothingSent(); // not on yet

    $this->rules->pick('instagram', $this->ws, 'pilot seller');
    Artisan::call('platform:features-tick');
    Artisan::call('platform:features-tick');
    Notification::assertSentTimes(FeatureNoticeMail::class, 1);
    Notification::assertSentTo(new AnonymousNotifiable, FeatureNoticeMail::class, fn (FeatureNoticeMail $mail, array $channels, AnonymousNotifiable $to): bool => $mail->kind === 'ready'
        && $mail->feature === 'instagram' && $to->routes['mail'] === $this->agent['user']->email);
});

it('asks the owners to upgrade, once a week per person, and never for an owner', function (): void {
    Notification::fake();
    $ask = fn (array $headers, string $feature = 'upsell') => inboxAs($headers)->withHeader('Idempotency-Key', 'ask-'.Str::random(8))->postJson("/v1/workspace/features/{$feature}/upgrade-request");

    $ask($this->owner['headers'])->assertStatus(409)->assertJsonPath('code', 'owner-can-upgrade');
    $ask($this->agent['headers'], 'instagram')->assertStatus(409)->assertJsonPath('code', 'feature-not-locked');
    inboxAs($this->agent['headers'])->postJson('/v1/workspace/features/upsell/upgrade-request')->assertStatus(400); // an Idempotency-Key

    $ask($this->agent['headers'])->assertStatus(202)->assertJsonPath('data.sent', true);
    $ask($this->agent['headers'])->assertStatus(202)->assertJsonPath('data.sent', false);
    Notification::assertSentTimes(FeatureNoticeMail::class, 1);
    Notification::assertSentTo(new AnonymousNotifiable, FeatureNoticeMail::class, fn (FeatureNoticeMail $mail, array $channels, AnonymousNotifiable $to): bool => $mail->kind === 'upgrade'
        && $mail->plan === 'pro' && $to->routes['mail'] === $this->owner['user']->email);

    expect(sellerItems($this->agent['headers'])['upsell']['upgrade_requested'])->toBeTrue();

    $this->travel(8)->days();
    expect(sellerItems($this->agent['headers'])['upsell']['upgrade_requested'])->toBeFalse(); // the button is back with the week over
    $ask($this->agent['headers'])->assertStatus(202)->assertJsonPath('data.sent', true);
    expect(sellerItems($this->agent['headers'])['upsell']['upgrade_requested'])->toBeTrue();
});

it('lets an owner hide a feature from the team (display only), audited, never the inbox', function (): void {
    inboxAs($this->agent['headers'])->putJson('/v1/workspace/features/automations/team-visibility', ['hidden' => true])->assertForbidden();
    inboxAs($this->owner['headers'])->putJson('/v1/workspace/features/inbox/team-visibility', ['hidden' => true])
        ->assertUnprocessable()->assertJsonPath('code', 'feature-always-shown');
    inboxAs($this->owner['headers'])->putJson('/v1/workspace/features/crm/team-visibility', ['hidden' => true])->assertNotFound();

    inboxAs($this->owner['headers'])->putJson('/v1/workspace/features/automations/team-visibility', ['hidden' => true])->assertOk()
        ->assertJsonPath('data.features.automations', true); // nothing stops
    expect(sellerItems($this->agent['headers'])['automations']['hidden_for_team'])->toBeTrue();
    inboxAs(teammate($this->ws, WorkspaceRole::Admin)['headers'])->getJson('/v1/automations')->assertOk();
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'workspace.feature_hidden')->count()))->toBe(1);

    inboxAs($this->owner['headers'])->putJson('/v1/workspace/features/automations/team-visibility', ['hidden' => false])->assertOk();
    expect(sellerItems($this->agent['headers'])['automations']['hidden_for_team'])->toBeFalse();
});

it('keeps each workspace\'s marks to itself', function (): void {
    $other = ownerWithWorkspace('Other Shop');
    inboxAs($this->owner['headers'])->putJson('/v1/workspace/features/automations/team-visibility', ['hidden' => true])->assertOk();
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->postJson('/v1/workspace/features/automations/seen')->assertForbidden();
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->putJson('/v1/workspace/features/automations/team-visibility', ['hidden' => false])->assertForbidden();

    expect(sellerItems($other['headers'])['automations']['hidden_for_team'])->toBeFalse()
        ->and(sellerItems($this->agent['headers'])['automations']['hidden_for_team'])->toBeTrue();
});

it('shows an override\'s end date while it is on', function (): void {
    Catalog::transaction(function (): void {
        Catalog::table('workspace_features')->insert(['workspace_id' => $this->ws, 'feature' => 'campaigns', 'enabled' => true, 'reason' => 'deposit pilot', 'ends_at' => CarbonImmutable::parse('2027-01-15T00:00:00Z')]);
        Features::invalidate($this->ws);
    });
    $this->travelTo(CarbonImmutable::parse('2027-01-01T00:00:00Z'));
    expect(sellerItems($this->owner['headers'])['campaigns'])->toMatchArray(['view' => 'on', 'until' => '2027-01-15T00:00:00Z']);
});

it('never offers a plan the shop is already on, nor a plan that is no longer sold', function (): void {
    app(TenantContext::class)->run($this->ws, function (): void {
        app(Subscriptions::class)->ensure();
        DB::table('billing_subscriptions')->where('workspace_id', $this->ws)->update(['status' => 'active', 'plan' => 'pro', 'trial_ends_at' => null]);
        AccessCache::invalidate($this->ws);
    });
    $this->rules->change('upsell', ['percent' => 0], 'in steps'); // in its plan, but outside the step
    expect(sellerItems($this->agent['headers']))->not->toHaveKey('upsell');

    Catalog::table('billing_plans')->where('key', 'starter')->update(['active' => false]);
    Plans::invalidate();
    $this->rules->change('crm', ['state' => 'plans', 'plans' => ['starter', 'growth'], 'seller_view' => 'locked'], 'by plan');
    expect(sellerItems($this->agent['headers'])['crm']['plan'])->toBe('growth');
});

it('tells everyone whose feature is on, however many wait for another one', function (): void {
    Notification::fake();
    $this->rules->change('crm', ['state' => 'picked', 'seller_view' => 'coming_soon'], 'soon');
    foreach (['crm', 'instagram'] as $feature) {
        inboxAs($this->agent['headers'])->postJson("/v1/workspace/features/{$feature}/notify")->assertOk();
    }
    $this->rules->pick('instagram', $this->ws, 'pilot seller');
    expect(app(FeatureViews::class)->sendReadyNotices('https://app.test', 1))->toBe(1); // crm asked first and still waits
});
