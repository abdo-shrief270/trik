<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Modules\Billing\Application\BillingCurrencies;
use Modules\Billing\Application\Plans;
use Modules\Billing\Infrastructure\Notifications\BillingNotice;
use Modules\Platform\Domain\PlatformRole;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../BillingHelpers.php';
require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

/*
 * The billing currency follows the workspace's country (#147, owner decision 2026-12-18): never the display currency a
 * seller picks; a country change moves it only until the workspace pays; Trik HQ (owner staff) can override it, from the
 * next term. And a renewal never silently drops a pending plan that isn't sold in the billing currency (#590 follow-up).
 */

function bcPrices(array $hq, string $plan, array $prices): void
{
    paAs($hq)->patchJson("/v1/admin/billing/plans/{$plan}", ['prices' => $prices, 'reason' => 'Gulf launch prices'])->assertOk();
}

function bcSet(string $ws, array $changes): void
{
    app(WorkspaceLocale::class)->update($ws, $changes, null);
}

function bcOverride(array $hq, string $ws, mixed $currency, ?string $reason = 'Moved to the Gulf'): TestResponse
{
    return paAs($hq)->putJson("/v1/admin/workspaces/{$ws}/billing/currency", array_filter(['currency' => $currency, 'reason' => $reason], fn ($v) => $v !== '__omit__'));
}

function bcActive(array $h, string $plan): void
{
    $r = billPost($h, '/v1/billing/subscription', ['plan' => $plan, 'start_now' => true])->assertOk()->json('data');
    billPost($h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();
}

/** @return list<array<string, mixed>> the workspace's audit lines of $action */
function bcAudit(string $ws, string $action): array
{
    return inWs($ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $ws)->where('action', $action)->orderBy('created_at')
        ->pluck('data')->map(fn ($d) => json_decode((string) $d, true))->all());
}

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => false, 'sanctum.expiration' => null]);
    $this->owner = paSignIn(paUser(PlatformRole::Owner));
    $this->seller = ownerWithWorkspace('Jeddah Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
    bcPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50], 'AED' => ['monthly_price' => 13_000, 'overage_price' => 60]]);
});

it('maps countries to plan currencies, USD for the others', function (): void {
    expect(BillingCurrencies::ofCountry('EG'))->toBe('EGP')
        ->and(BillingCurrencies::ofCountry('SA'))->toBe('SAR')
        ->and(BillingCurrencies::ofCountry('ae'))->toBe('AED')
        ->and(BillingCurrencies::ofCountry('KW'))->toBe('USD')
        ->and(BillingCurrencies::ofCountry('OM'))->toBe('USD')
        ->and(BillingCurrencies::ofCountry('XX'))->toBe('USD');
});

it('bills by the country, never by the display currency the seller picks', function (): void {
    // an Egyptian store showing prices in USD (or SAR) is still billed in EGP
    bcSet($this->ws, ['currency' => 'USD']);
    expect(app(Plans::class)->billingCurrency($this->ws))->toBe('EGP');
    $offer = inboxAs($this->h)->getJson('/v1/billing/offer')->assertOk();
    expect($offer->json('meta'))->toBe(['currency' => 'EGP', 'workspace_billing_currency' => 'EGP']);
    bcSet($this->ws, ['currency' => 'SAR']);
    expect(app(Plans::class)->billingCurrency($this->ws))->toBe('EGP');

    // a Saudi store showing EGP is billed in SAR
    bcSet($this->ws, ['country' => 'SA', 'currency' => 'EGP']);
    expect(inboxAs($this->h)->getJson('/v1/billing/offer')->json('meta'))->toBe(['currency' => 'SAR', 'workspace_billing_currency' => 'SAR'])
        ->and(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.billing_currency'))->toBe(['currency' => 'SAR', 'source' => 'country']);
});

it('moves the billing currency with the country during the trial, audited', function (): void {
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk(); // the trial starts (EGP)
    bcSet($this->ws, ['country' => 'AE']);
    expect(app(Plans::class)->billingCurrency($this->ws))->toBe('AED');
    bcSet($this->ws, ['country' => 'SA']);
    expect(app(Plans::class)->billingCurrency($this->ws))->toBe('SAR');
    expect(bcAudit($this->ws, 'billing.currency_changed'))->toEqual([
        ['country' => ['from' => 'EG', 'to' => 'AE'], 'currency' => ['from' => 'EGP', 'to' => 'AED']],
        ['country' => ['from' => 'AE', 'to' => 'SA'], 'currency' => ['from' => 'AED', 'to' => 'SAR']],
    ]);
    // a change that doesn't touch billing (time zone, display currency) is not a billing line
    bcSet($this->ws, ['timezone' => 'Asia/Riyadh', 'currency' => 'USD']);
    expect(bcAudit($this->ws, 'billing.currency_changed'))->toHaveCount(2);

    // the first paid term is billed in it
    bcActive($this->h, 'starter');
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data'))->toMatchArray(['currency' => 'SAR', 'billing_currency' => ['currency' => 'SAR', 'source' => 'locked']]);
});

it('keeps the billing currency once the workspace has paid: a country change no longer moves it, audited', function (): void {
    bcActive($this->h, 'starter'); // EGP, paid: locked
    bcSet($this->ws, ['country' => 'AE']);
    expect(app(Plans::class)->billingCurrency($this->ws))->toBe('EGP')
        ->and(inboxAs($this->h)->getJson('/v1/billing/offer')->json('meta.workspace_billing_currency'))->toBe('EGP')
        ->and(bcAudit($this->ws, 'billing.currency_changed'))->toBe([])
        ->and(bcAudit($this->ws, 'billing.currency_kept'))->toEqual([['country' => ['from' => 'EG', 'to' => 'AE'], 'currency' => 'EGP', 'reason' => 'paid']]);

    // the renewal stays in EGP
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['kind' => 'subscription', 'currency' => 'EGP']);

    // after a cancellation it stays locked: choosing a plan again is in EGP
    billPost($this->h, '/v1/billing/subscription/cancel')->assertOk();
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.status'))->toBe('cancelled')
        ->and(inboxAs($this->h)->getJson('/v1/billing/offer')->json('meta.currency'))->toBe('EGP');
});

it('locks on any paid invoice, and a trial that ended unpaid still follows the country', function (): void {
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
    $this->travel(15)->days();
    billCycle($this->ws); // the trial ends without a plan: expired, nothing paid
    bcSet($this->ws, ['country' => 'SA']);
    expect(app(Plans::class)->billingCurrency($this->ws))->toBe('SAR');

    // a start invoice paid (the plan chosen after the trial): locked in SAR
    bcActive($this->h, 'starter');
    bcSet($this->ws, ['country' => 'EG']);
    expect(app(BillingCurrencies::class)->describe($this->ws))->toMatchArray(['currency' => 'SAR', 'source' => 'locked', 'country' => 'EG', 'country_currency' => 'EGP']);
});

it('lets owner staff override the billing currency from the next term, audited, shown to HQ and the seller', function (): void {
    bcActive($this->h, 'starter'); // EGP, locked
    $show = bcOverride($this->owner, $this->ws, 'SAR')->assertOk()->json('data');
    expect($show['billing_currency'])->toMatchArray(['currency' => 'SAR', 'source' => 'override', 'override' => 'SAR', 'country' => 'EG', 'country_currency' => 'EGP'])
        ->and($show['billing_currency']['override_at'])->not->toBeNull()
        ->and($show['billing_currency']['locked_at'])->not->toBeNull()
        ->and($show['subscription']['currency'])->toBe('EGP'); // the running term keeps its currency
    $audit = Catalog::table('platform_audit_events')->where('action', 'billing.currency_overridden')->sole();
    expect(json_decode((string) $audit->data, true))->toMatchArray(['from' => 'none', 'to' => 'SAR', 'billing_currency' => ['before' => 'EGP', 'after' => 'SAR']])
        ->and($audit->reason)->toBe('Moved to the Gulf')->and($audit->workspace_id)->toBe($this->ws);

    // the seller sees it; an upgrade during the term is still priced in EGP
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.billing_currency'))->toBe(['currency' => 'SAR', 'source' => 'override'])
        ->and(inboxAs($this->h)->getJson('/v1/billing/offer')->json('meta'))->toBe(['currency' => 'EGP', 'workspace_billing_currency' => 'SAR']);

    // the same override again: nothing changes, nothing audited
    bcOverride($this->owner, $this->ws, 'SAR')->assertOk();
    expect(Catalog::table('platform_audit_events')->where('action', 'billing.currency_overridden')->count())->toBe(1);

    // the renewal applies it
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['kind' => 'subscription', 'currency' => 'SAR', 'total' => 12_900])
        ->and(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.currency'))->toBe('SAR');

    // cleared: back to the currency the payment locked (EGP), from the next renewal (a new HQ session: a month passed)
    $this->owner = paSignIn(paUser(PlatformRole::Owner));
    $cleared = bcOverride($this->owner, $this->ws, null)->assertOk()->json('data.billing_currency');
    expect($cleared)->toMatchArray(['currency' => 'EGP', 'source' => 'locked', 'override' => null, 'override_at' => null]);
    expect(json_decode((string) Catalog::table('platform_audit_events')->where('action', 'billing.currency_overridden')->orderByDesc('at')->value('data'), true))
        ->toMatchArray(['from' => 'SAR', 'to' => 'none']);
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0.currency'))->toBe('EGP');
});

it('applies an override set during the trial to the first term', function (): void {
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
    bcOverride($this->owner, $this->ws, 'AED')->assertOk();
    // the override wins over a country change too
    bcSet($this->ws, ['country' => 'SA']);
    expect(app(Plans::class)->billingCurrency($this->ws))->toBe('AED')
        ->and(bcAudit($this->ws, 'billing.currency_kept'))->toEqual([['country' => ['from' => 'EG', 'to' => 'SA'], 'currency' => 'AED', 'reason' => 'set_by_trik']]);
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter'])->assertOk(); // chosen during the trial
    $this->travel(15)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['currency' => 'AED', 'total' => 13_000]);
});

it('refuses the override to anyone but owner staff, forged currencies and unknown workspaces', function (): void {
    // Finance manages money but not the billing currency; Support and Admin see nothing more
    foreach ([PlatformRole::Finance, PlatformRole::Admin, PlatformRole::Support] as $role) {
        bcOverride(paSignIn(paUser($role)), $this->ws, 'SAR')->assertForbidden();
    }
    // a seller (even the owner) never reaches the HQ API
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeaders($this->h)->putJson("/v1/admin/workspaces/{$this->ws}/billing/currency", ['currency' => 'SAR', 'reason' => 'cheaper please'])->assertNotFound();

    // forged values: another currency, a lower-case code, a number, a missing field or reason
    bcOverride($this->owner, $this->ws, 'KWD')->assertUnprocessable();
    bcOverride($this->owner, $this->ws, 'sar')->assertUnprocessable();
    bcOverride($this->owner, $this->ws, 840)->assertUnprocessable();
    bcOverride($this->owner, $this->ws, '__omit__')->assertUnprocessable();
    bcOverride($this->owner, $this->ws, 'SAR', null)->assertUnprocessable();
    paAs($this->owner)->putJson('/v1/admin/workspaces/not-a-uuid/billing/currency', ['currency' => 'SAR', 'reason' => 'x y z'])->assertNotFound();
    paAs($this->owner)->putJson('/v1/admin/workspaces/00000000-0000-0000-0000-000000000000/billing/currency', ['currency' => 'SAR', 'reason' => 'x y z'])->assertNotFound();
    expect(app(BillingCurrencies::class)->describe($this->ws)['override'])->toBeNull()
        ->and(Catalog::table('platform_audit_events')->where('action', 'billing.currency_overridden')->count())->toBe(0);

    // the override is the workspace's own: another workspace keeps its country's currency
    $other = ownerWithWorkspace('Other Store');
    bcOverride($this->owner, $this->ws, 'SAR')->assertOk();
    expect(app(Plans::class)->billingCurrency($other['workspace']))->toBe('EGP');
});

it('needs a fresh step-up to override the billing currency', function (): void {
    $this->travel(11)->minutes(); // signing in counted as a step-up; it's stale now
    bcOverride($this->owner, $this->ws, 'SAR')->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
    expect(app(BillingCurrencies::class)->describe($this->ws)['override'])->toBeNull()
        ->and(Catalog::table('platform_audit_events')->where('action', 'billing.currency_overridden')->count())->toBe(0);
});

it('backfills existing subscriptions with the currency they are billed in today', function (): void {
    // three workspaces as the previous release left them: a trial shown in SAR (billed in SAR then), a paid one shown in
    // KWD (USD then), and an Egyptian trial
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
    bcSet($this->ws, ['currency' => 'SAR']);
    $paid = ownerWithWorkspace('Kuwait Store');
    bcActive($paid['headers'], 'starter');
    bcSet($paid['workspace'], ['currency' => 'KWD']);
    $plain = ownerWithWorkspace('Cairo Store');
    inboxAs($plain['headers'])->getJson('/v1/billing/subscription')->assertOk();
    foreach ([$this->ws, $paid['workspace'], $plain['workspace']] as $ws) {
        inWs($ws, fn () => DB::table('billing_subscriptions')->update(['billing_currency' => null, 'billing_currency_country' => null, 'billing_currency_locked_at' => null]));
    }

    $db = DB::connection();
    $appRole = (string) $db->scalar('select current_user');
    $default = DB::getDefaultConnection();
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    DB::setDefaultConnection($db->getName());
    $migration = require base_path('modules/Billing/database/migrations/2026_12_31_000300_billing_currency_country.php');
    try {
        $migration->up();
        $migration->up(); // a re-run changes nothing
    } finally {
        $db->statement('set role "'.$appRole.'"');
        DB::setDefaultConnection($default);
    }

    expect(app(BillingCurrencies::class)->describe($this->ws))->toMatchArray(['currency' => 'SAR', 'source' => 'previous', 'locked_at' => null])
        ->and(app(BillingCurrencies::class)->describe($paid['workspace']))->toMatchArray(['currency' => 'USD', 'source' => 'locked'])
        ->and(app(BillingCurrencies::class)->describe($plain['workspace']))->toMatchArray(['currency' => 'EGP', 'source' => 'previous']);
    // outside one transaction (the check validated in its own step, the backfill in short batches), the check validated
    expect($migration->withinTransaction)->toBeFalse()
        ->and(DB::scalar("select convalidated from pg_constraint where conname = 'billing_subscriptions_billing_currency_check'"))->toBeTrue();

    // the trial's backfilled currency still gives way to a country change; the paid one doesn't
    bcSet($this->ws, ['country' => 'AE']);
    bcSet($paid['workspace'], ['country' => 'AE']);
    expect(app(Plans::class)->billingCurrency($this->ws))->toBe('AED')
        ->and(app(Plans::class)->billingCurrency($paid['workspace']))->toBe('USD');
})->skip(fn (): bool => secondShardIsConfigured(), 'the backfill runs per database; one database is enough to prove it');

it('keeps the current plan when the pending downgrade is not sold in the billing currency, and tells the owners', function (): void {
    bcPrices($this->owner, 'growth', ['SAR' => ['monthly_price' => 39_900, 'overage_price' => 40]]);
    bcSet($this->ws, ['country' => 'SA']);
    bcActive($this->h, 'growth'); // SAR, locked
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter'])->assertOk(); // a downgrade: at the term's end
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.pending_change.plan'))->toBe('starter');
    bcPrices($this->owner, 'starter', ['SAR' => null]); // HQ stops selling Starter in SAR meanwhile

    $this->travel(31)->days();
    billCycle($this->ws);
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['plan']['key'])->toBe('growth')
        ->and($sub['currency'])->toBe('SAR')
        ->and($sub['pending_change'])->toBeNull()
        ->and($sub['renewal_note'])->toMatchArray(['kind' => 'pending_plan_not_sold', 'plan' => 'starter', 'kept' => 'growth', 'currency' => 'SAR'])
        ->and(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['kind' => 'subscription', 'plan' => 'growth', 'currency' => 'SAR', 'total' => 39_900])
        ->and(bcAudit($this->ws, 'billing.pending_change_kept')[0])->toMatchArray(['plan' => 'starter', 'kept' => 'growth', 'currency' => 'SAR']);
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n): bool => $n->kind === 'plan_change_kept' && $n->data['currency'] === 'SAR');
    $mail = (new BillingNotice('plan_change_kept', 'Jeddah Store', 'https://app.example/settings/billing', ['plan' => 'Starter', 'kept' => 'Growth', 'currency' => 'SAR']))->toMail(new stdClass);
    expect(implode("\n", $mail->introLines))->toContain('Starter')->toContain('Growth')->toContain('SAR');

    // the note stays until the owner chooses again; only owners can
    $admin = teammate($this->ws, WorkspaceRole::Admin)['headers'];
    billPost($admin, '/v1/billing/subscription', ['plan' => 'growth'])->assertForbidden();
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth'])->assertOk();
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.renewal_note'))->toBeNull();
});

it('still applies a pending downgrade sold in the billing currency, with no note', function (): void {
    bcPrices($this->owner, 'growth', ['SAR' => ['monthly_price' => 39_900, 'overage_price' => 40]]);
    bcSet($this->ws, ['country' => 'SA']);
    bcActive($this->h, 'growth');
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter'])->assertOk();
    $this->travel(31)->days();
    billCycle($this->ws);
    $sub = inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data');
    expect($sub['plan']['key'])->toBe('starter')->and($sub['renewal_note'])->toBeNull()
        ->and(bcAudit($this->ws, 'billing.pending_change_kept'))->toBe([]);
    Notification::assertNotSentTo(new AnonymousNotifiable, BillingNotice::class, fn (BillingNotice $n): bool => $n->kind === 'plan_change_kept');
});
