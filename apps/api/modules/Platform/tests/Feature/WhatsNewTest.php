<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Str;
use Modules\Platform\Domain\PlatformRole;
use Tests\TestCase;

require_once __DIR__.'/../PlatformHelpers.php';

/* What's new (ui-refresh A11): staff publish in Trik HQ; sellers read it with an unread count. */

beforeEach(function (): void {
    config(['sanctum.expiration' => null]);
    $this->staffUser = paUser(PlatformRole::Admin);
    $this->admin = paSignIn($this->staffUser);
    $this->seller = ownerWithWorkspace('Laila Fashion');
});

function wnEntry(array $extra = []): array
{
    return ['kind' => 'new', 'version' => '1.8.0', 'title_ar' => 'عربون برابط دفع', 'title_en' => 'Deposits by payment link',
        'body_ar' => 'اطلب عربون من العميل', 'body_en' => 'Ask a risky customer for a deposit', 'link' => '/orders', 'reason' => 'release 1.8.0', ...$extra];
}

function wnSeller(array $seller): TestCase
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($seller['headers']);
}

it('shows sellers the published entries with an unread count until they open the feed', function (): void {
    wnSeller($this->seller)->getJson('/v1/whats-new')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.unread', 0);

    $e = paAs($this->admin)->postJson('/v1/admin/whats-new', wnEntry())->assertCreated()->json('data');
    paAs($this->admin)->postJson('/v1/admin/whats-new', wnEntry(['title_en' => 'Later', 'published_at' => now()->addDay()->toIso8601String()]))->assertCreated();

    $feed = wnSeller($this->seller)->getJson('/v1/whats-new')->assertOk();
    expect($feed->json('data'))->toHaveCount(1) // the scheduled one isn't out yet
        ->and($feed->json('data.0'))->toMatchArray(['id' => $e['id'], 'kind' => 'new', 'unread' => true, 'link' => '/orders'])
        ->and($feed->json('data.0.title'))->toBe(['ar' => 'عربون برابط دفع', 'en' => 'Deposits by payment link'])
        ->and($feed->json('meta.unread'))->toBe(1)
        ->and($feed->getContent())->not->toContain($this->staffUser['user']->email);

    wnSeller($this->seller)->postJson('/v1/whats-new/seen')->assertOk()->assertJsonPath('meta.unread', 0)->assertJsonPath('data.0.unread', false);
    $this->travel(2)->days();
    expect(wnSeller($this->seller)->getJson('/v1/whats-new')->json('meta.unread'))->toBe(1); // the scheduled one is out now, and new

    // withdrawn: off the feed, still in HQ
    $admin = paSignIn($this->staffUser);
    paAs($admin)->postJson("/v1/admin/whats-new/{$e['id']}/withdraw", ['reason' => 'wrong copy'])->assertOk()->assertJsonPath('data.withdrawn_at', fn ($v) => is_string($v));
    paAs($admin)->postJson("/v1/admin/whats-new/{$e['id']}/withdraw", ['reason' => 'again'])->assertStatus(409)->assertJsonPath('code', 'whats-new-withdrawn');
    expect(wnSeller($this->seller)->getJson('/v1/whats-new')->json('data.*.id'))->not->toContain($e['id'])
        ->and(paAs($admin)->getJson('/v1/admin/whats-new')->json('data'))->toHaveCount(2)
        ->and(Catalog::table('platform_audit_events')->whereIn('action', ['whats_new.published', 'whats_new.withdrawn'])->count())->toBe(3);
});

it('publishes at the moment written, whatever its offset', function (): void {
    $at = now()->addHour()->startOfSecond();
    paAs($this->admin)->postJson('/v1/admin/whats-new', wnEntry(['published_at' => $at->copy()->setTimezone('+03:00')->toIso8601String()]))
        ->assertCreated()->assertJsonPath('data.published_at', $at->copy()->utc()->toIso8601String());
});

it('needs the permission, a fresh code, a reason and a link inside the app', function (): void {
    paAs($this->admin)->postJson('/v1/admin/whats-new', wnEntry(['link' => 'https://evil.example/x']))->assertUnprocessable();
    paAs($this->admin)->postJson('/v1/admin/whats-new', wnEntry(['link' => '//evil.example']))->assertUnprocessable();
    paAs($this->admin)->postJson('/v1/admin/whats-new', wnEntry(['link' => '//localhost/x']))->assertUnprocessable(); // another host, without a dot
    paAs($this->admin)->postJson('/v1/admin/whats-new', wnEntry(['reason' => null]))->assertUnprocessable();
    paAs($this->admin)->postJson('/v1/admin/whats-new', wnEntry(['kind' => 'breaking']))->assertUnprocessable();
    $support = paSignIn(paUser(PlatformRole::Support));
    paAs($support)->postJson('/v1/admin/whats-new', wnEntry())->assertForbidden();
    paAs($support)->getJson('/v1/admin/whats-new')->assertForbidden();
    $this->travel(11)->minutes();
    paAs($this->admin)->postJson('/v1/admin/whats-new', wnEntry())->assertStatus(401)->assertJsonPath('code', 'step-up-required');
    paAs($this->admin)->postJson('/v1/admin/whats-new/'.Str::uuid().'/withdraw', ['reason' => 'x x'])->assertStatus(401);

    // a seller token never reaches the admin routes, and nobody signed out reads the feed
    wnSeller($this->seller)->getJson('/v1/admin/whats-new')->assertNotFound();
    app('auth')->forgetGuards();
    test()->flushHeaders()->getJson('/v1/whats-new')->assertUnauthorized();
});
