<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Modules\Platform\Application\SiteVisits;
use Modules\Platform\Domain\PlatformRole;

require_once __DIR__.'/../PlatformHelpers.php';

/* The marketing site's own count (#177): totals per day and link, nothing about a visitor; staff read it in Trik HQ. */

const SV_PHONE = 'Mozilla/5.0 (Linux; Android 14; SM-A155F) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0 Mobile Safari/537.36 Instagram 361.0.0.46.88 Android';

beforeEach(fn () => config(['sanctum.expiration' => null]));

function svSend(string $event, mixed $source = null, array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders(['User-Agent' => SV_PHONE, ...$headers])->postJson('/v1/site/events', ['event' => $event, 'source' => $source]);
}

/** @return list<string> "day source visits/pages/whatsapp" */
function svRows(): array
{
    return Catalog::table('platform_site_visits')->orderBy('day')->orderBy('source')->get()->map(fn (object $r): string => "{$r->day} {$r->source} {$r->visits}/{$r->pages}/{$r->whatsapp}")->all();
}

it('adds up visits, pages and WhatsApp presses per Cairo day and link, for anybody and without a cookie', function (): void {
    $this->travelTo('2026-12-26 21:59:00'); // 23:59 in Cairo
    svSend('visit', 'reel1')->assertNoContent()->assertHeaderMissing('Set-Cookie');
    svSend('page', 'reel1')->assertNoContent();
    svSend('whatsapp', 'reel1')->assertNoContent();
    svSend('visit')->assertNoContent();
    $this->travelTo('2026-12-26 22:01:00'); // the next day there
    svSend('visit', 'reel1')->assertNoContent();

    expect(svRows())->toBe(['2026-12-26  1/1/0', '2026-12-26 reel1 1/2/1', '2026-12-27 reel1 1/1/0']);
});

it('keeps totals only: no column could hold anything about a visitor', function (): void {
    expect(Schema::connection(Catalog::connection()->getName())->getColumnListing('platform_site_visits'))->toEqualCanonicalizing(['day', 'source', 'visits', 'pages', 'whatsapp']);
});

it('reads a link\'s name as the site and Trik HQ do', function (): void {
    $names = json_decode((string) file_get_contents(base_path('../../packages/contracts/site-source-names.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach ($names['names'] as [$typed, $clean]) {
        expect($clean === null || preg_match(SiteVisits::SOURCE, $clean) === 1)->toBeTrue($typed);
    }
    foreach ($names['refused'] as $name) {
        expect(preg_match(SiteVisits::SOURCE, $name))->toBe(0, $name);
        svSend('visit', $name)->assertUnprocessable();
    }
    expect(preg_match(SiteVisits::SOURCE, "reel1\n"))->toBe(0)->and(svRows())->toBe([]);
});

it('refuses anything but the three events as JSON, and ignores what else is sent', function (): void {
    svSend('purchase')->assertUnprocessable();
    svSend('visit', ['reel1'])->assertUnprocessable();
    // what another site could send from its visitors' browsers without a preflight
    test()->flushHeaders()->withHeaders(['User-Agent' => SV_PHONE])->post('/v1/site/events', ['event' => 'visit'])->assertStatus(415)->assertJsonPath('code', 'json-required');
    foreach (['text/plain', 'text/plain;x=/json', 'multipart/form-data; x=+json', ''] as $type) {
        test()->call('POST', '/v1/site/events', server: ['CONTENT_TYPE' => $type, 'HTTP_USER_AGENT' => SV_PHONE], content: '{"event":"visit"}')->assertStatus(415);
    }
    expect(svRows())->toBe([]);

    test()->flushHeaders()->withHeaders(['User-Agent' => SV_PHONE])
        ->postJson('/v1/site/events', ['event' => 'visit', 'source' => 'reel1', 'visits' => 1000, 'day' => '2020-01-01', 'whatsapp' => 5])->assertNoContent();
    expect(svRows())->toBe([now('Africa/Cairo')->toDateString().' reel1 1/1/0']);
});

it('leaves out bots and whoever asked not to be tracked', function (): void {
    foreach (['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'facebookexternalhit/1.1', 'WhatsApp/2.23 LinkPreview', 'Mozilla/5.0 HeadlessChrome/131.0', 'curl/8.5', 'Bytespider', 'AhrefsBot_7', ''] as $agent) {
        svSend('visit', 'reel1', ['User-Agent' => $agent])->assertNoContent();
    }
    svSend('visit', 'reel1', ['DNT' => '1'])->assertNoContent();
    svSend('visit', 'reel1', ['Sec-GPC' => '1'])->assertNoContent();
    expect(svRows())->toBe([]);

    svSend('visit', 'reel1', ['User-Agent' => 'Mozilla/5.0 (Linux; Android 11; CUBOT_X50) AppleWebKit/537.36 Chrome/131.0 Mobile']); // a phone
    svSend('visit', 'reel1', ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Mobile/22B83 musical_ly_37.4.0 BytedanceWebview/d8a21c6']);
    expect(svRows())->toBe([now('Africa/Cairo')->toDateString().' reel1 2/2/0']);
});

it('still counts while the app is read-only for maintenance: the site is up, and each refusal would be an error in the log', function (): void {
    paAs(paSignIn(paUser(PlatformRole::Engineer)))->putJson('/v1/admin/maintenance', [
        'enabled' => true, 'message_ar' => 'تريك في صيانة', 'message_en' => 'Trik is under maintenance', 'reason' => 'restore drill',
    ])->assertOk();
    svSend('visit', 'reel1')->assertNoContent();
    expect(svRows())->toHaveCount(1);
});

it('never waits for the disk: everybody adds to the same few rows, and a burst must not hold the API\'s workers', function (): void {
    Catalog::connection()->transaction(function (): void {
        Catalog::connection()->statement("set local synchronous_commit = 'on'");
        app(SiteVisits::class)->count('visit', 'reel1');
        expect(Catalog::connection()->selectOne('show synchronous_commit', [], false)->synchronous_commit)->toBe('off');
    });
    expect(svRows())->toBe([now('Africa/Cairo')->toDateString().' reel1 1/1/0']);
});

it('puts the names past the day\'s cap together, and still counts the ones it knows', function (): void {
    $day = now('Africa/Cairo')->toDateString();
    Catalog::table('platform_site_visits')->insert(array_map(fn (int $i): array => ['day' => $day, 'source' => "junk{$i}", 'visits' => 1], range(1, SiteVisits::SOURCES_A_DAY - 1)));
    foreach (['last', 'over1', 'over2', 'last', 'junk7', null] as $source) {
        svSend('visit', $source)->assertNoContent();
    }
    $rows = Catalog::table('platform_site_visits')->where('day', $day)->pluck('visits', 'source');
    expect($rows)->toHaveCount(SiteVisits::SOURCES_A_DAY + 2)
        ->and([$rows['last'], $rows['*'], $rows['junk7'], $rows['']])->toBe([2, 2, 2, 1])
        ->and(fn () => Catalog::transaction(fn () => Catalog::table('platform_site_visits')->insert(['day' => $day, 'source' => 'Not a name'])))->toThrow(QueryException::class);
});

it('keeps counting the links of the last weeks by name when a stranger fills the day with made-up ones', function (): void {
    $this->travelTo('2026-12-26 12:00:00');
    $junk = array_map(fn (int $i): array => ['day' => '2026-12-26', 'source' => "junk{$i}", 'visits' => 1], range(1, SiteVisits::SOURCES_A_DAY));
    Catalog::table('platform_site_visits')->insert([...$junk, ['day' => '2026-11-27', 'source' => 'reel1', 'visits' => 9], ['day' => '2026-11-26', 'source' => 'old', 'visits' => 9]]);
    foreach (['reel1', 'old', 'new'] as $source) {
        svSend('visit', $source)->assertNoContent();
    }
    expect(Catalog::table('platform_site_visits')->where('day', '2026-12-26')->whereNotLike('source', 'junk%')->orderBy('source')->pluck('visits', 'source')->all())->toBe(['*' => 2, 'reel1' => 1]);
});

it('has a limit of its own, so a busy reel never keeps anybody from signing in', function (): void {
    foreach (range(1, 120) as $ignored) {
        svSend('page')->assertNoContent();
    }
    svSend('page')->assertStatus(429);
    // 120 a minute is also the app-wide limit per address for guests: had it counted these, this would be a 429
    test()->flushHeaders()->postJson('/v1/auth/login', [])->assertUnprocessable();
    expect((int) Catalog::table('platform_site_visits')->sum('pages'))->toBe(120)
        ->and(RateLimiter::limiter('site-events'))->not->toBeNull();
});

it('shows staff the last 7 or 30 days by link, most visits first', function (): void {
    $this->travelTo('2026-12-26 12:00:00');
    $row = fn (string $day, string $source, int $visits, int $pages, int $whatsapp): array => compact('day', 'source', 'visits', 'pages', 'whatsapp');
    Catalog::table('platform_site_visits')->insert([
        $row('2026-12-26', 'reel1', 10, 14, 3), $row('2026-12-20', 'reel1', 5, 6, 1), $row('2026-12-19', 'reel1', 100, 100, 50), $row('2026-11-26', 'reel1', 1000, 1000, 500),
        $row('2026-12-25', '', 20, 41, 1), $row('2026-12-25', '*', 2, 2, 0), $row('2026-12-24', 'reel2', 15, 15, 5),
    ]);
    $support = paSignIn(paUser(PlatformRole::Support));

    paAs($support)->getJson('/v1/admin/site-visits')->assertOk()->assertExactJson(['data' => [
        'days' => 7, 'from' => '2026-12-20', 'to' => '2026-12-26', 'totals' => ['sources' => 2, 'visits' => 52, 'pages' => 78, 'whatsapp' => 10],
        'sources' => [
            ['source' => null, 'kind' => 'direct', 'visits' => 20, 'pages' => 41, 'whatsapp' => 1],
            ['source' => 'reel2', 'kind' => 'link', 'visits' => 15, 'pages' => 15, 'whatsapp' => 5],
            ['source' => 'reel1', 'kind' => 'link', 'visits' => 15, 'pages' => 20, 'whatsapp' => 4],
            ['source' => null, 'kind' => 'other', 'visits' => 2, 'pages' => 2, 'whatsapp' => 0],
        ],
    ]]);
    paAs($support)->getJson('/v1/admin/site-visits?days=30')->assertOk()->assertJsonPath('data.from', '2026-11-27')->assertJsonPath('data.sources.0', ['source' => 'reel1', 'kind' => 'link', 'visits' => 115, 'pages' => 120, 'whatsapp' => 54]);
    paAs($support)->getJson('/v1/admin/site-visits?days=9000')->assertUnprocessable();

    // nobody else knows it exists
    $seller = ownerWithWorkspace('Laila Fashion');
    paAs($seller['headers'])->getJson('/v1/admin/site-visits')->assertNotFound();
    paAs([])->getJson('/v1/admin/site-visits')->assertNotFound();
});
