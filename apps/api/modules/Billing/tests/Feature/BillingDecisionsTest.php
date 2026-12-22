<?php

declare(strict_types=1);

use App\Support\Billing\BillingGate;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Billing\Application\BillingCurrencies;
use Modules\Billing\Application\Vat;
use Modules\Platform\Domain\PlatformRole;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

require_once __DIR__.'/../BillingHelpers.php';
require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

/*
 * Billing decisions (owner, 2026-12-21): the public plan list in the visitor's country's currency, Egyptian VAT only on
 * Egyptian workspaces' EGP invoices, unpaid subscriptions following the country rule, the country mismatch signal in
 * Trik HQ; and the #591 follow-ups (the cap decided exactly, no extra reads, an HQ override that starts no trial).
 */

function bdPrices(array $hq, string $plan, array $prices): void
{
    paAs($hq)->patchJson("/v1/admin/billing/plans/{$plan}", ['prices' => $prices, 'reason' => 'Gulf launch prices'])->assertOk();
}

function bdCountry(string $ws, string $country): void
{
    app(WorkspaceLocale::class)->update($ws, ['country' => $country], null);
}

function bdActive(array $h, string $plan): array
{
    $r = billPost($h, '/v1/billing/subscription', ['plan' => $plan, 'start_now' => true])->assertOk()->json('data');
    billPost($h, "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid', 'save_method' => true])->assertOk();

    return $r['invoice'];
}

function bdPlans(array $headers = [], string $query = ''): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($headers)->getJson('/v1/billing/plans'.$query);
}

function bdOverride(array $hq, string $ws, ?string $currency): TestResponse
{
    return paAs($hq)->putJson("/v1/admin/workspaces/{$ws}/billing/currency", ['currency' => $currency, 'reason' => 'Billed from the Gulf']);
}

/**
 * Runs a migration on the workspace's database as the owner (the app role can't alter tables), the way trik:migrate does
 * on each database (with two shards, the workspaces are on shard 2).
 */
function bdMigrate(string $file, string $ws): object
{
    $db = shardOf($ws);
    $appRole = (string) $db->scalar('select current_user');
    $default = DB::getDefaultConnection();
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    DB::setDefaultConnection($db->getName());
    $migration = require base_path('modules/Billing/database/migrations/'.$file);
    try {
        $migration->up();
    } finally {
        $db->statement('set role "'.$appRole.'"');
        DB::setDefaultConnection($default);
    }

    return $migration;
}

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all', 'billing.vat.enabled' => false, 'sanctum.expiration' => null]);
    $this->owner = paSignIn(paUser(PlatformRole::Owner));
    $this->seller = ownerWithWorkspace('Riyadh Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
});

// ---------------------------------------------------------------- 1. the public plan list follows the visitor's country

it('lists the plans in the visitor\'s country currency when plans are priced in it, else EGP', function (): void {
    // no Gulf prices yet: a Saudi visitor sees EGP (the country decided, nothing is sold in SAR)
    $r = bdPlans(['CF-IPCountry' => 'SA'])->assertOk();
    expect($r->json('meta'))->toMatchArray(['currency' => 'EGP', 'currency_source' => 'country', 'country' => 'SA'])
        ->and(array_column($r->json('data'), 'currency'))->each->toBe('EGP');

    bdPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50], 'USD' => ['monthly_price' => 1_900, 'overage_price' => 5]]);
    $sa = bdPlans(['CF-IPCountry' => 'SA'])->assertOk();
    expect($sa->json('meta'))->toMatchArray(['currency' => 'SAR', 'currency_source' => 'country', 'country' => 'SA'])
        ->and($sa->json('data'))->toHaveCount(1)->and($sa->json('data.0'))->toMatchArray(['key' => 'starter', 'currency' => 'SAR', 'monthly_price' => 12_900])
        ->and($sa->headers->get('Vary'))->toContain('CF-IPCountry')
        ->and($sa->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=300');
    // Kuwait bills in USD (the fallback): priced in USD now; the UAE has no AED prices: EGP
    expect(bdPlans(['CF-IPCountry' => 'KW'])->json('meta'))->toMatchArray(['currency' => 'USD', 'country' => 'KW'])
        ->and(bdPlans(['CF-IPCountry' => 'AE'])->json('meta'))->toMatchArray(['currency' => 'EGP', 'country' => 'AE'])
        ->and(bdPlans(['CF-IPCountry' => 'eg'])->json('meta'))->toMatchArray(['currency' => 'EGP', 'currency_source' => 'country', 'country' => 'EG']);
});

it('lets ?currency= win over the visitor\'s country, and ignores anything but a two-letter country', function (): void {
    bdPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50]]);
    $q = bdPlans(['CF-IPCountry' => 'SA'], '?currency=EGP')->assertOk();
    expect($q->json('meta'))->toMatchArray(['currency' => 'EGP', 'currency_source' => 'query', 'country' => null])
        ->and($q->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and((string) $q->headers->get('Vary'))->not->toContain('CF-IPCountry');

    // forged or unknown values: the default (EGP), never an error
    foreach (['XX', 'T1', 'SAU', 'S', '', 'S A', "SA\nX", '<s>', 'ٍSA', '96'] as $bad) {
        expect(bdPlans(['CF-IPCountry' => $bad])->assertOk()->json('meta'))->toMatchArray(['currency' => 'EGP', 'currency_source' => 'default', 'country' => null]);
    }
    // no header at all, or the header switched off (no Cloudflare in front)
    expect(bdPlans()->json('meta'))->toMatchArray(['currency' => 'EGP', 'currency_source' => 'default', 'country' => null]);
    config(['billing.visitor_country_header' => '']);
    $off = bdPlans(['CF-IPCountry' => 'SA'])->assertOk();
    expect($off->json('meta'))->toMatchArray(['currency' => 'EGP', 'currency_source' => 'default'])
        ->and((string) $off->headers->get('Vary'))->not->toContain('CF-IPCountry');
    // an unknown currency is still refused
    bdPlans(['CF-IPCountry' => 'SA'], '?currency=KWD')->assertUnprocessable();
});

it('never lets a shared cache keep a list that carries the seller app\'s session cookies', function (): void {
    // a call from the seller app's own origin is stateful (Sanctum): it gets the session and XSRF cookies
    config(['sanctum.stateful' => ['app.trik.test']]);
    $spa = bdPlans(['Origin' => 'https://app.trik.test', 'Referer' => 'https://app.trik.test/settings/billing'], '?currency=EGP')->assertOk();
    expect($spa->headers->getCookies())->not->toBeEmpty()
        ->and($spa->headers->get('Cache-Control'))->toContain('private')->not->toContain('public');

    // anyone else asking by currency: the same list for everyone, no cookie, a shared cache may keep it
    $anon = bdPlans([], '?currency=EGP')->assertOk();
    expect($anon->headers->getCookies())->toBeEmpty()
        ->and($anon->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300');
});

// ---------------------------------------------------------------- 2. VAT only on Egyptian workspaces' EGP invoices

it('keeps Egyptian VAT on an Egyptian workspace\'s EGP invoices, renewals and upgrades', function (): void {
    config(['billing.vat.enabled' => true]);
    expect(bdActive($this->h, 'starter'))->toMatchArray(['currency' => 'EGP', 'tax_rate_basis_points' => 1400, 'tax' => 6986, 'total' => 56_886]);
    // an upgrade's proration and the renewal: still 14%
    $up = billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth'])->assertOk()->json('data.invoice');
    expect($up['kind'])->toBe('proration')->and($up['tax_rate_basis_points'])->toBe(1400)->and($up['tax'])->toBeGreaterThan(0);
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['kind' => 'subscription', 'currency' => 'EGP', 'tax_rate_basis_points' => 1400]);
    // the public list shows it with EGP prices, not with SAR ones
    expect(bdPlans([], '?currency=EGP')->json('meta.vat'))->toBe(['enabled' => true, 'rate_basis_points' => 1400])
        ->and(bdPlans([], '?currency=SAR')->json('meta.vat'))->toBe(['enabled' => false, 'rate_basis_points' => 0]);
});

it('never puts Egyptian VAT on SAR, AED or USD invoices: start, upgrade, renewal and credit', function (): void {
    config(['billing.vat.enabled' => true]);
    bdPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50]]);
    bdPrices($this->owner, 'growth', ['SAR' => ['monthly_price' => 29_900, 'overage_price' => 40]]);
    bdCountry($this->ws, 'SA');
    expect(bdActive($this->h, 'starter'))->toMatchArray(['currency' => 'SAR', 'tax_rate_basis_points' => 0, 'tax' => 0, 'total' => 12_900]);

    $up = billPost($this->h, '/v1/billing/subscription', ['plan' => 'growth'])->assertOk()->json('data.invoice');
    expect($up)->toMatchArray(['kind' => 'proration', 'currency' => 'SAR', 'tax_rate_basis_points' => 0, 'tax' => 0])
        ->and($up['total'])->toBe($up['subtotal']); // charged to the saved method

    // credit in SAR pays the renewal: the invoice it pays carries no VAT either
    paAs($this->owner)->postJson("/v1/admin/workspaces/{$this->ws}/billing/credits", ['amount' => 100_000, 'currency' => 'SAR', 'reason' => 'Goodwill'])->assertOk();
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray([
        'kind' => 'subscription', 'currency' => 'SAR', 'tax_rate_basis_points' => 0, 'tax' => 0, 'total' => 29_900, 'credit_applied' => 29_900, 'amount_due' => 0, 'status' => 'paid',
    ]);
});

it('puts Egyptian VAT on every EGP invoice whatever the declared country, and none on an Egyptian workspace billed in USD', function (): void {
    config(['billing.vat.enabled' => true]);
    // a workspace declared in Saudi Arabia but billed in EGP (Trik HQ, or a seller locked in EGP who changed the country
    // in Settings → Localisation): still Egyptian VAT, a declared country never removes it (owner decision 2026-12-22)
    bdCountry($this->ws, 'SA');
    bdOverride($this->owner, $this->ws, 'EGP')->assertOk();
    expect(bdActive($this->h, 'starter'))->toMatchArray(['currency' => 'EGP', 'tax_rate_basis_points' => 1400, 'tax' => 6986, 'total' => 56_886]);
    // and its renewal after the country change
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['kind' => 'subscription', 'currency' => 'EGP', 'tax_rate_basis_points' => 1400]);
    $this->owner = paSignIn(paUser(PlatformRole::Owner)); // a new HQ session: a month passed

    // an Egyptian workspace billed in USD
    bdPrices($this->owner, 'starter', ['USD' => ['monthly_price' => 1_900, 'overage_price' => 5]]);
    $cairo = ownerWithWorkspace('Cairo Store');
    bdOverride($this->owner, $cairo['workspace'], 'USD')->assertOk();
    expect(bdActive($cairo['headers'], 'starter'))->toMatchArray(['currency' => 'USD', 'tax' => 0, 'total' => 1_900]);

    // the rule itself: by the invoice's currency, off when VAT is off
    expect(Vat::rate('EGP'))->toBe(1400)->and(Vat::rate(' egp '))->toBe(1400)
        ->and(Vat::rate('USD'))->toBe(0)->and(Vat::rate('SAR'))->toBe(0)->and(Vat::rate('AED'))->toBe(0)->and(Vat::rate('KWD'))->toBe(0);
    config(['billing.vat.rates.SA.basis_points' => 1500]); // the day Trik registers in Saudi Arabia: config only
    expect(Vat::rate('SAR'))->toBe(1500)->and(Vat::rate('USD'))->toBe(0);
    config(['billing.vat.enabled' => false]);
    expect(Vat::rate('EGP'))->toBe(0);
});

// ---------------------------------------------------------------- 3. unpaid subscriptions follow the country

it('moves unpaid, unlocked subscriptions to their country\'s currency, audited, and leaves paid ones alone', function (): void {
    bdPrices($this->owner, 'starter', ['SAR' => ['monthly_price' => 12_900, 'overage_price' => 50]]);
    bdPrices($this->owner, 'growth', ['SAR' => ['monthly_price' => 29_900, 'overage_price' => 40]]);
    // as #591's backfill left them: a Saudi trial pinned to EGP (source previous), an expired Saudi trial pinned to EGP,
    // a paid Saudi workspace locked in EGP, and a Saudi trial Trik HQ billed in AED
    bdCountry($this->ws, 'SA');
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
    $expired = ownerWithWorkspace('Expired Store');
    bdCountry($expired['workspace'], 'SA');
    inboxAs($expired['headers'])->getJson('/v1/billing/subscription')->assertOk();
    inWs($expired['workspace'], fn () => DB::table('billing_subscriptions')->update(['status' => 'expired', 'ended_at' => now()]));
    $paid = ownerWithWorkspace('Paid Store');
    bdActive($paid['headers'], 'starter'); // EGP, locked
    bdCountry($paid['workspace'], 'SA');
    $over = ownerWithWorkspace('Override Store');
    bdCountry($over['workspace'], 'SA');
    inboxAs($over['headers'])->getJson('/v1/billing/subscription')->assertOk();
    bdOverride($this->owner, $over['workspace'], 'AED')->assertOk();
    foreach ([$this->ws, $expired['workspace'], $over['workspace']] as $ws) {
        inWs($ws, fn () => DB::table('billing_subscriptions')->update(['billing_currency' => 'EGP', 'billing_currency_country' => 'SA', 'currency' => 'EGP',
            'terms' => DB::raw("jsonb_set(terms, '{currency}', '\"EGP\"')")]));
    }
    expect(app(BillingCurrencies::class)->describe($this->ws))->toMatchArray(['currency' => 'EGP', 'source' => 'previous']);
    $paidBefore = inWs($paid['workspace'], fn () => (array) DB::table('billing_subscriptions')->first(['billing_currency', 'billing_currency_locked_at', 'currency', 'terms']));

    $migration = bdMigrate('2026_12_31_000610_billing_trials_follow_country.php', $this->ws);
    expect($migration->withinTransaction)->toBeFalse();

    expect(app(BillingCurrencies::class)->describe($this->ws))->toMatchArray(['currency' => 'SAR', 'source' => 'country'])
        ->and(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data'))->toMatchArray(['currency' => 'SAR', 'billing_currency' => ['currency' => 'SAR', 'source' => 'country']])
        ->and(app(BillingCurrencies::class)->describe($expired['workspace']))->toMatchArray(['currency' => 'SAR', 'source' => 'country'])
        ->and(app(BillingCurrencies::class)->describe($over['workspace']))->toMatchArray(['currency' => 'AED', 'source' => 'override'])
        ->and(app(BillingCurrencies::class)->describe($paid['workspace']))->toMatchArray(['currency' => 'EGP', 'source' => 'locked'])
        ->and(inWs($paid['workspace'], fn () => (array) DB::table('billing_subscriptions')->first(['billing_currency', 'billing_currency_locked_at', 'currency', 'terms'])))->toEqual($paidBefore);
    // the move's own lines (the seller's earlier country change wrote one too)
    $moves = fn (array $ws) => Catalog::table('workspaces_audit_events')->whereIn('workspace_id', $ws)->where('action', 'billing.currency_changed')
        ->whereRaw("data->>'reason' = 'country_rule'");
    $audit = inWs($this->ws, fn () => $moves([$this->ws])->get());
    expect($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]->data, true))->toMatchArray(['reason' => 'country_rule', 'country' => 'SA', 'currency' => ['from' => 'EGP', 'to' => 'SAR'],
            'source' => ['from' => 'previous', 'to' => 'country'], 'subscription_currency' => ['from' => 'EGP', 'to' => 'SAR']])
        ->and($audit[0]->actor_id)->toBeNull()
        ->and(inWs($paid['workspace'], fn () => $moves([$paid['workspace']])->count()))->toBe(0);

    // re-runnable: nothing left to move, nothing audited twice (the command does the same on every shard)
    bdMigrate('2026_12_31_000610_billing_trials_follow_country.php', $this->ws);
    $this->artisan('billing:currency-follow-country')->assertSuccessful()->expectsOutputToContain('0 subscription(s) moved');
    // read inside each workspace (the audit log is under row-level security)
    expect(array_sum(array_map(fn (string $ws): int => inWs($ws, fn () => $moves([$ws])->count()), [$this->ws, $expired['workspace'], $over['workspace']])))->toBe(3);

    // the trial's first term is now billed in SAR
    billPost($this->h, '/v1/billing/subscription', ['plan' => 'starter'])->assertOk();
    $this->travel(15)->days();
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0'))->toMatchArray(['currency' => 'SAR', 'total' => 12_900]);
});

it('leaves a subscription with a paid invoice pinned', function (): void {
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk();
    bdCountry($this->ws, 'SA');
    // pinned to EGP for Saudi Arabia (source previous), as #591's backfill could leave it
    inWs($this->ws, fn () => DB::table('billing_subscriptions')->update(['billing_currency' => 'EGP', 'billing_currency_country' => 'SA']));
    // a paid invoice that didn't lock (as before #591)
    inWs($this->ws, fn () => DB::table('billing_invoices')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'number' => 'TRK-TEST-'.random_int(100000, 999999),
        'kind' => 'start', 'status' => 'paid', 'currency' => 'EGP', 'plan' => 'starter', 'interval' => 'month', 'period_start' => now(), 'period_end' => now()->addMonth(),
        'lines' => '[]', 'subtotal' => 100, 'total' => 100, 'amount_due' => 0, 'idempotency_key' => 'probe-paid', 'issued_at' => now(), 'due_at' => now(), 'paid_at' => now(),
        'created_at' => now(), 'updated_at' => now()]));
    expect(app(BillingCurrencies::class)->describe($this->ws))->toMatchArray(['currency' => 'EGP', 'source' => 'previous']);
    bdMigrate('2026_12_31_000610_billing_trials_follow_country.php', $this->ws);
    expect(app(BillingCurrencies::class)->describe($this->ws))->toMatchArray(['currency' => 'EGP', 'source' => 'previous']);
});

// ---------------------------------------------------------------- 4. the country mismatch signal in Trik HQ

it('flags in HQ a workspace whose WhatsApp number is from another country than the one it declares', function (): void {
    $number = fn (string $ws, string $phone, bool $test = false) => inWs($ws, fn () => WhatsAppNumber::query()->create([
        'provider' => 'fake', 'external_id' => 'pn-'.Str::random(6), 'credentials' => ['api_key' => 'k'], 'status' => 'active',
        'display_phone_number' => $phone, 'is_test' => $test]));

    // no number: nothing to compare
    expect(paAs($this->owner)->getJson("/v1/admin/workspaces/{$this->ws}/billing")->assertOk()->json('data.country_check'))
        ->toBe(['declared' => 'EG', 'numbers' => [], 'mismatch' => false]);

    // an Egyptian number on an Egyptian workspace, and the test number (never counted)
    $number($this->ws, '+20 10 1234 5678');
    $number($this->ws, '+966 50 000 0000', true);
    expect(paAs($this->owner)->getJson("/v1/admin/workspaces/{$this->ws}/billing")->json('data.country_check'))
        ->toBe(['declared' => 'EG', 'numbers' => [['calling_code' => '20', 'country' => 'EG']], 'mismatch' => false]);

    // the seller declares Saudi Arabia (billed in SAR) while the number is Egyptian: flagged, nothing changes by itself
    bdCountry($this->ws, 'SA');
    $show = paAs($this->owner)->getJson("/v1/admin/workspaces/{$this->ws}/billing")->json('data');
    expect($show['country_check'])->toBe(['declared' => 'SA', 'numbers' => [['calling_code' => '20', 'country' => 'EG']], 'mismatch' => true])
        ->and($show['billing_currency'])->toMatchArray(['country' => 'SA', 'source' => 'country']);

    // a number outside the countries Trik knows counts as different; support staff see it too
    $other = ownerWithWorkspace('Other Store');
    $number($other['workspace'], '+1 415 555 0100');
    expect(paAs(paSignIn(paUser(PlatformRole::Support)))->getJson("/v1/admin/workspaces/{$other['workspace']}/billing")->assertOk()->json('data.country_check'))
        ->toBe(['declared' => 'EG', 'numbers' => [['calling_code' => null, 'country' => null]], 'mismatch' => true]);
    // each workspace's own numbers only
    expect(paAs($this->owner)->getJson("/v1/admin/workspaces/{$this->ws}/billing")->json('data.country_check.numbers'))->toHaveCount(1);
});

// ---------------------------------------------------------------- 5a. the cap decided exactly at the boundary

it('lets the last extra order through at the cap boundary when two orders are on the meter undecided', function (): void {
    bdActive($this->h, 'starter');
    // a bundle of 1 and a cap of 1: two orders go out this period
    inWs($this->ws, fn () => DB::table('billing_subscriptions')->update(['terms' => DB::raw("jsonb_set(terms, '{included_orders}', '1')")]));
    inboxAs($this->h)->putJson('/v1/billing/overage', ['mode' => 'cap', 'cap' => 1])->assertOk();
    $gate = app(BillingGate::class);
    $first = billOrder($this->ws, 'B1');
    expect($gate->confirmationBlocked($this->ws, $first))->toBeFalse();

    // two orders on the meter (written by the listener), not decided yet; the later one is decided first
    $this->travel(2)->seconds();
    $early = billOrder($this->ws, 'B2');
    $this->travel(2)->seconds();
    $late = billOrder($this->ws, 'B3');
    // before: each counted the other, so both were held back with one extra order still free
    expect($gate->confirmationBlocked($this->ws, $late))->toBeTrue()
        ->and($gate->confirmationBlocked($this->ws, $early))->toBeFalse();
    $gates = inWs($this->ws, fn () => DB::table('billing_usage')->pluck('gate', 'order_id')->all());
    expect($gates)->toEqual([$first => 'allowed', $early => 'allowed', $late => 'blocked']);

    // never over the cap: a fourth order is held back; the held-back ones are counted, not billed
    $this->travel(2)->seconds();
    expect($gate->confirmationBlocked($this->ws, billOrder($this->ws, 'B4')))->toBeTrue();
    expect(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data'))->toMatchArray(['used' => 4, 'overage_orders' => 1, 'overage_amount' => 150])
        ->and(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data.overage'))->toMatchArray(['confirmations_stopped' => true, 'held_back' => 2]);
    $this->travel(31)->days();
    billCycle($this->ws);
    expect(collect(inboxAs($this->h)->getJson('/v1/billing/invoices')->json('data.0.lines'))->firstWhere('type', 'overage'))->toMatchArray(['quantity' => 1, 'amount' => 150]);
});

it('decides the boundary the same way in the other order, and lets held-back room go to the next order', function (): void {
    bdActive($this->h, 'starter');
    inWs($this->ws, fn () => DB::table('billing_subscriptions')->update(['terms' => DB::raw("jsonb_set(terms, '{included_orders}', '1')")]));
    inboxAs($this->h)->putJson('/v1/billing/overage', ['mode' => 'cap', 'cap' => 1])->assertOk();
    $gate = app(BillingGate::class);
    $a = billOrder($this->ws, 'D1');
    $this->travel(2)->seconds();
    $b = billOrder($this->ws, 'D2');
    $this->travel(2)->seconds();
    $c = billOrder($this->ws, 'D3');
    // in arrival order: the bundle, the cap, then held back
    expect($gate->confirmationBlocked($this->ws, $a))->toBeFalse()
        ->and($gate->confirmationBlocked($this->ws, $b))->toBeFalse()
        ->and($gate->confirmationBlocked($this->ws, $c))->toBeTrue();

    // raised to 2 during the period: the held-back order doesn't use the new room, the next order gets it
    inboxAs($this->h)->putJson('/v1/billing/overage', ['mode' => 'cap', 'cap' => 2])->assertOk();
    $this->travel(2)->seconds();
    expect($gate->confirmationBlocked($this->ws, billOrder($this->ws, 'D4')))->toBeFalse();
    $this->travel(2)->seconds();
    expect($gate->confirmationBlocked($this->ws, billOrder($this->ws, 'D5')))->toBeTrue();
    expect(inboxAs($this->h)->getJson('/v1/billing/usage')->json('data'))->toMatchArray(['used' => 5, 'overage_orders' => 2]);
});

// ---------------------------------------------------------------- 5b. no extra reads

it('reads the subscription and the workspace once for the billing summary and the offer', function (): void {
    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk(); // the trial starts
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $count = function (string $pattern) use (&$queries): int {
        return count(array_filter($queries, fn (string $sql): bool => preg_match($pattern, $sql) === 1));
    };
    $subscriptionReads = '/^select .* from "billing_subscriptions"/s';
    $localeReads = '/^select "timezone", "currency", "country", "calendar" from "workspaces"/';

    inboxAs($this->h)->getJson('/v1/billing/subscription')->assertOk()->assertJsonPath('data.billing_currency', ['currency' => 'EGP', 'source' => 'country']);
    expect($count($subscriptionReads))->toBe(1)->and($count($localeReads))->toBe(1);

    $queries = [];
    inboxAs($this->h)->getJson('/v1/billing/offer')->assertOk()->assertJsonPath('meta', ['currency' => 'EGP', 'workspace_billing_currency' => 'EGP']);
    expect($count($subscriptionReads))->toBe(1)->and($count($localeReads))->toBe(1);

    // HQ's page: the row once more for the summary is gone too
    $queries = [];
    paAs($this->owner)->getJson("/v1/admin/workspaces/{$this->ws}/billing")->assertOk();
    expect($count($subscriptionReads))->toBe(1)->and($count($localeReads))->toBe(1);
});

// ---------------------------------------------------------------- 5c. an HQ override starts no trial

it('stores an override for a workspace without a subscription, and the subscription takes it when it starts', function (): void {
    bdPrices($this->owner, 'growth', ['AED' => ['monthly_price' => 30_000, 'overage_price' => 40]]);
    $show = bdOverride($this->owner, $this->ws, 'AED')->assertOk()->json('data');
    expect($show['subscription'])->toBeNull()
        ->and($show['billing_currency'])->toMatchArray(['currency' => 'AED', 'source' => 'override', 'override' => 'AED'])
        ->and($show['billing_currency']['override_at'])->not->toBeNull()
        ->and(inWs($this->ws, fn () => DB::table('billing_subscriptions')->count()))->toBe(0)
        ->and(inWs($this->ws, fn () => DB::table('billing_currency_overrides')->value('currency')))->toBe('AED');
    $audit = Catalog::table('platform_audit_events')->where('action', 'billing.currency_overridden')->sole();
    expect(json_decode((string) $audit->data, true))->toMatchArray(['from' => 'none', 'to' => 'AED', 'applies_at' => 'subscription_start', 'billing_currency' => ['before' => 'EGP', 'after' => 'AED']]);

    // the same again: nothing changes, nothing audited
    bdOverride($this->owner, $this->ws, 'AED')->assertOk();
    expect(Catalog::table('platform_audit_events')->where('action', 'billing.currency_overridden')->count())->toBe(1);

    // the trial starts at the seller's first billing read: in AED, with the override on its row, the waiting one gone
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data'))->toMatchArray(['currency' => 'AED', 'billing_currency' => ['currency' => 'AED', 'source' => 'override']])
        ->and(inWs($this->ws, fn () => DB::table('billing_subscriptions')->value('billing_currency_override')))->toBe('AED')
        ->and(inWs($this->ws, fn () => DB::table('billing_currency_overrides')->count()))->toBe(0);
});

it('clears a waiting override, and keeps it to its own workspace', function (): void {
    $other = ownerWithWorkspace('Other Store');
    bdOverride($this->owner, $this->ws, 'USD')->assertOk();
    expect(app(BillingCurrencies::class)->describe($other['workspace']))->toMatchArray(['currency' => 'EGP', 'source' => 'country'])
        ->and(inWs($other['workspace'], fn () => DB::table('billing_currency_overrides')->count()))->toBe(0);

    $cleared = bdOverride($this->owner, $this->ws, null)->assertOk()->json('data');
    expect($cleared['subscription'])->toBeNull()
        ->and($cleared['billing_currency'])->toMatchArray(['currency' => 'EGP', 'source' => 'country', 'override' => null])
        ->and(inWs($this->ws, fn () => DB::table('billing_currency_overrides')->count()))->toBe(0)
        ->and(inWs($this->ws, fn () => DB::table('billing_subscriptions')->count()))->toBe(0);
    // the trial then starts in the country's currency
    expect(inboxAs($this->h)->getJson('/v1/billing/subscription')->json('data.billing_currency'))->toBe(['currency' => 'EGP', 'source' => 'country']);

    // a waiting override is the workspace's own: another workspace's app role can't read it (row-level security)
    bdOverride($this->owner, $other['workspace'], 'SAR')->assertOk();
    expect(inWs($this->ws, fn () => DB::table('billing_currency_overrides')->count()))->toBe(0)
        ->and(inWs($other['workspace'], fn () => DB::table('billing_currency_overrides')->count()))->toBe(1);
});
