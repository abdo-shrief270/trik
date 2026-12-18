<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Profit\Application\AdSpendSources;
use Modules\Profit\Application\Contracts\AdAccountRef;
use Modules\Profit\Application\Contracts\AdSpendFailed;
use Modules\Profit\Application\Jobs\SyncAdAccount;
use Modules\Profit\Infrastructure\Sources\FakeAdSpendSource;
use Modules\Profit\Infrastructure\Sources\GoogleAdSpendSource;
use Modules\Profit\Infrastructure\Sources\MetaAdSpendSource;
use Modules\Profit\Infrastructure\Sources\SnapchatAdSpendSource;
use Modules\Profit\Infrastructure\Sources\TikTokAdSpendSource;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Infrastructure\Models\Workspace;

/**
 * The live ad spend sources (#222), against HTTP fakes only: built from each platform's documentation and untested
 * against the live APIs. Nothing here reaches the network (Http::preventStrayRequests).
 */
beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->from = CarbonImmutable::parse('2026-12-01');
    $this->to = CarbonImmutable::parse('2026-12-02');
});

it('reads Meta insights per ad and day, following the after cursor on the same URL', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::sequence()
            ->push(['data' => [['date_start' => '2026-12-01', 'campaign_id' => '11', 'campaign_name' => 'Winter', 'adset_id' => '22', 'adset_name' => 'Women', 'ad_id' => '33', 'ad_name' => 'Dress', 'spend' => '12.34', 'impressions' => '1000', 'clicks' => '20']],
                'paging' => ['cursors' => ['after' => 'CUR1'], 'next' => 'https://evil.example/steal']])
            ->push(['data' => [['date_start' => '2026-12-02', 'ad_id' => '33', 'spend' => '1.5']], 'paging' => ['cursors' => ['after' => 'CUR2']]]),
    ]);
    $rows = (new MetaAdSpendSource)->spend(new AdAccountRef('1234567', 'USD', 'EAAB-token'), $this->from, $this->to);

    expect($rows)->toHaveCount(2)
        ->and([$rows[0]->day, $rows[0]->campaignId, $rows[0]->adId, $rows[0]->spend, $rows[0]->impressions, $rows[0]->clicks])->toBe(['2026-12-01', '11', '33', 1234, 1000, 20])
        ->and($rows[1]->spend)->toBe(150);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://graph.facebook.com/v23.0/act_1234567/insights')
        && $r->hasHeader('Authorization', 'Bearer EAAB-token') && ($r->data()['level'] ?? null) === 'ad');
    Http::assertSent(fn (Request $r): bool => ($r->data()['after'] ?? null) === 'CUR1');
});

it('maps each platform\'s failures to stable codes, without the token in the message', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'token EAAB-token expired']], 401)]);
    try {
        (new MetaAdSpendSource)->spend(new AdAccountRef('1234567', 'USD', 'EAAB-token'), $this->from, $this->to);
        $this->fail('no failure');
    } catch (AdSpendFailed $e) {
        expect($e->reason)->toBe('token-invalid')->and($e->retryable)->toBeFalse()->and($e->getMessage())->not->toContain('EAAB');
    }

    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 51021, 'message' => 'too many'])]);
    expect(fn () => (new TikTokAdSpendSource)->spend(new AdAccountRef('70000001', 'USD', 't'), $this->from, $this->to))
        ->toThrow(fn (AdSpendFailed $e) => expect($e->reason)->toBe('rate-limited')->and($e->retryable)->toBeTrue());
});

it('reads TikTok\'s integrated report, page by page', function (): void {
    Http::fake(['business-api.tiktok.com/*' => Http::sequence()
        ->push(['code' => 0, 'data' => ['page_info' => ['total_page' => 2], 'list' => [
            ['dimensions' => ['ad_id' => '901', 'stat_time_day' => '2026-12-01 00:00:00'], 'metrics' => ['spend' => '3.21', 'impressions' => '10', 'clicks' => '1', 'campaign_id' => '7', 'campaign_name' => 'Eid', 'adgroup_id' => '8', 'adgroup_name' => 'G', 'ad_name' => 'A']],
        ]]])
        ->push(['code' => 0, 'data' => ['page_info' => ['total_page' => 2], 'list' => [
            ['dimensions' => ['ad_id' => '902', 'stat_time_day' => '2026-12-02 00:00:00'], 'metrics' => ['spend' => '1']],
        ]]]),
    ]);
    $rows = (new TikTokAdSpendSource)->spend(new AdAccountRef('70000001', 'USD', 'tt-token'), $this->from, $this->to);

    expect(array_map(fn ($r) => [$r->day, $r->adId, $r->campaignName, $r->adsetId, $r->spend], $rows))->toBe([
        ['2026-12-01', '901', 'Eid', '8', 321],
        ['2026-12-02', '902', null, '', 100],
    ]);
    Http::assertSent(fn (Request $r): bool => $r->hasHeader('Access-Token', 'tt-token') && ($r->data()['data_level'] ?? null) === 'AUCTION_AD');
});

it('reads Google Ads cost in micros with the developer token, and needs one', function (): void {
    config(['profit.google.developer_token' => null]);
    expect(fn () => (new GoogleAdSpendSource)->spend(new AdAccountRef('1234567890', 'EGP', 'ya29'), $this->from, $this->to))
        ->toThrow(fn (AdSpendFailed $e) => expect($e->reason)->toBe('not-configured'));
    Http::assertNothingSent();

    config(['profit.google.developer_token' => 'dev-token']);
    Http::fake(['googleads.googleapis.com/*' => Http::response(['results' => [
        ['segments' => ['date' => '2026-12-01'], 'campaign' => ['id' => '1', 'name' => 'Search'], 'adGroup' => ['id' => '2', 'name' => 'Dresses'], 'adGroupAd' => ['ad' => ['id' => '3']], 'metrics' => ['costMicros' => '12345678', 'impressions' => '5', 'clicks' => '2']],
    ]])]);
    $rows = (new GoogleAdSpendSource)->spend(new AdAccountRef('1234567890', 'EGP', 'ya29'), $this->from, $this->to);

    expect($rows[0]->spend)->toBe(1235)->and($rows[0]->adsetName)->toBe('Dresses');
    Http::assertSent(fn (Request $r): bool => $r->hasHeader('developer-token', 'dev-token') && str_contains((string) $r->data()['query'], "BETWEEN '2026-12-01' AND '2026-12-02'"));
});

it('reads Snapchat stats per ad in micros', function (): void {
    Http::fake(['adsapi.snapchat.com/*' => Http::response(['timeseries_stats' => [['timeseries_stat' => ['breakdown_stats' => ['ad' => [
        ['id' => 'ad-uuid-1', 'timeseries' => [['start_time' => '2026-12-01T00:00:00.000-08:00', 'stats' => ['spend' => 2500000, 'impressions' => 99, 'swipes' => 4]]]],
    ]]]]]])]);
    $rows = (new SnapchatAdSpendSource)->spend(new AdAccountRef('0b5c1a8e-1111-2222-3333-444455556666', 'USD', 'snap'), $this->from, $this->to);

    expect([$rows[0]->day, $rows[0]->adId, $rows[0]->spend, $rows[0]->clicks])->toBe(['2026-12-01', 'ad-uuid-1', 250, 4]);
});

it('uses the live sources only when asked, and never for a Lab workspace', function (): void {
    $owner = ownerWithWorkspace('Ads');
    $sources = app(AdSpendSources::class);
    expect($sources->for($owner['workspace'], 'meta'))->toBeInstanceOf(FakeAdSpendSource::class);

    config(['profit.ad_spend_driver' => 'live']);
    expect(app(AdSpendSources::class)->for($owner['workspace'], 'meta'))->toBeInstanceOf(MetaAdSpendSource::class)
        ->and(app(AdSpendSources::class)->for($owner['workspace'], 'snapchat'))->toBeInstanceOf(SnapchatAdSpendSource::class);

    Workspace::query()->whereKey($owner['workspace'])->update(['sandbox' => true]);
    app()->forgetInstance(SandboxWorkspaces::class);
    expect(app(AdSpendSources::class)->for($owner['workspace'], 'meta'))->toBeInstanceOf(FakeAdSpendSource::class);
});

it('queues each account\'s sync in its own workspace from the tick', function (): void {
    // the tick reads across workspaces on the owner connection: fixtures committed there, removed afterwards
    config(['trik.features.profit' => 'all', 'trik.features.ad_spend' => 'all']);
    $o = DB::connection('owner');
    $ids = ['ws' => (string) Str::uuid7(), 'org' => (string) Str::uuid7(), 'account' => (string) Str::uuid7()];
    $o->table('workspaces_organizations')->insert(['id' => $ids['org'], 'name' => 'Tick', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('workspaces')->insert(['id' => $ids['ws'], 'organization_id' => $ids['org'], 'name' => 'Tick', 'slug' => 'tick-'.$ids['ws'], 'created_at' => now(), 'updated_at' => now()]);
    $o->table('profit_ad_accounts')->insert([
        'id' => $ids['account'], 'workspace_id' => $ids['ws'], 'platform' => 'meta', 'external_id' => '1234567',
        'name' => 'Main', 'currency' => 'USD', 'access_token' => encrypt('EAAB', false), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    Queue::fake([SyncAdAccount::class]);

    try {
        $this->artisan('profit:tick')->assertSuccessful();
        Queue::assertPushed(SyncAdAccount::class, fn (SyncAdAccount $job): bool => $job->workspaceId === $ids['ws'] && $job->accountId === $ids['account']);
    } finally {
        $o->table('workspaces')->where('id', $ids['ws'])->delete(); // cascades
        $o->table('workspaces_organizations')->where('id', $ids['org'])->delete();
    }
});
