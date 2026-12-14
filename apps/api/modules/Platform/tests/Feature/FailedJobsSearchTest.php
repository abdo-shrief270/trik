<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;
use Modules\Platform\Application\FailedJobs;
use Modules\Platform\Domain\PlatformRole;

require_once __DIR__.'/../PlatformHelpers.php';

/*
 * HQ's failed-jobs search (#504): `?job=` and `?queue=` walk the last 14 days in time slices, newest first, within a
 * time budget; a slow slice ends the page as partial (a cursor to search on), not a 503.
 */

const RARE_JOB = 'Modules\\Orders\\Application\\Jobs\\RareSearchJob';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00:00', 'UTC'));
    $this->engineer = paSignIn(paUser(PlatformRole::Engineer));
});

/** A failed job of class $display, failed at $at; $raw replaces the payload (e.g. one Postgres can't parse as JSON). */
function searchRow(string $display, CarbonImmutable $at, string $queue = 'default', ?string $raw = null): string
{
    $uuid = (string) Str::uuid();
    Catalog::table('failed_jobs')->insert([
        'uuid' => $uuid, 'connection' => 'redis', 'queue' => $queue, 'exception' => 'RuntimeException: x', 'failed_at' => $at->format('Y-m-d H:i:s'),
        'payload' => $raw ?? json_encode(['uuid' => $uuid, 'displayName' => $display, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'attempts' => 1, 'data' => ['command' => 'x']]),
    ]);

    return $uuid;
}

/**
 * Follows next_cursor from the first page to the end: every page's ids, in order, and the pages' meta.
 *
 * @return array{0: list<string>, 1: list<array<string, mixed>>}
 */
function searchAll(object $test, string $query, ?Closure $betweenPages = null): array
{
    $ids = [];
    $metas = [];
    $cursor = null;
    for ($i = 0; $i < 200; $i++) {
        $res = paAs($test->engineer)->getJson('/v1/admin/failed-jobs?'.$query.($cursor !== null ? '&cursor='.urlencode($cursor) : ''))->assertOk();
        array_push($ids, ...$res->json('data.*.id'));
        $metas[] = $res->json('meta');
        $cursor = $res->json('meta.next_cursor');
        if ($cursor === null) {
            return [$ids, $metas];
        }
        if ($betweenPages !== null) {
            $betweenPages($i);
        }
    }
    throw new RuntimeException('the search never ended');
}

/** @param  list<string>  $uuids  @return list<string> the uuids failed in the last 14 days, newest first, (failed_at, id) order */
function newestFirst(array $uuids): array
{
    return array_values(Catalog::table('failed_jobs')->whereIn('uuid', $uuids)->where('failed_at', '>=', now()->subDays(14)->format('Y-m-d H:i:s'))
        ->orderByDesc('failed_at')->orderByDesc('id')->pluck('uuid')->map(fn ($u): string => (string) $u)->all());
}

describe('failed-jobs search (#504)', function (): void {
    it('pages a rare class spread over many slices: each match exactly once, in (failed_at, id) order, inserts while paging change nothing', function (): void {
        $now = CarbonImmutable::now('UTC');
        $rare = [];
        for ($k = 0; $k < 12; $k++) { // every 13 hours, back to 6 days: many 6-hour slices hold none
            $rare[] = searchRow(RARE_JOB, $now->subHours(13 * $k));
        }
        $second = $now->subHours(50)->addMinutes(7);
        for ($k = 0; $k < 5; $k++) { // five failures in one second: a page boundary falls inside them (per_page=4)
            $rare[] = searchRow(RARE_JOB, $second);
        }
        // one whose payload Postgres can't parse as JSON (`\u0000`, a serialized protected property): found all the same
        $uuid = (string) Str::uuid();
        $rare[] = searchRow(RARE_JOB, $now->subDays(9), raw: json_encode(['uuid' => $uuid, 'displayName' => RARE_JOB, 'data' => ['command' => 'O:8:"stdClass":1:{s:4:"'."\0*\0".'to";s:1:"x";}']]));
        $tooOld = searchRow(RARE_JOB, $now->subDays(15));
        for ($k = 0; $k < 30; $k++) {
            searchRow('Modules\\WhatsApp\\Application\\Jobs\\SendOutgoingMessage', $now->subHours(4 * $k)->subMinutes(3));
        }
        // the class named in a job's data, not as its class: not a match
        searchRow('App\\Jobs\\Other', $now->subHours(2), raw: json_encode(['displayName' => 'App\\Jobs\\Other', 'data' => ['command' => RARE_JOB]]));

        $late = [];
        [$ids, $metas] = searchAll($this, 'job=RareSearchJob&per_page=4', function (int $page) use (&$late, $now): void {
            if ($page < 3) { // failures keep arriving while staff page: they are newer than the cursor, never shown in between
                $late[] = searchRow(RARE_JOB, $now->addSeconds($page + 1));
            }
        });

        expect($ids)->toBe(newestFirst($rare))
            ->and($ids)->toHaveCount(18)
            ->and($ids)->not->toContain($tooOld)
            ->and(array_intersect($ids, $late))->toBe([]);
        foreach ($metas as $meta) {
            expect(count($meta) === 5 && is_bool($meta['partial']) && $meta['prev_cursor'] === null && is_string($meta['searched_back_to']))->toBeTrue();
        }
        expect(end($metas))->toMatchArray(['next_cursor' => null, 'partial' => false, 'searched_back_to' => $now->subDays(14)->toIso8601String()]);

        // a new search starts from now, and finds the late ones first
        expect(array_slice(searchAll($this, 'job=RareSearchJob&per_page=100')[0], 0, 3))->toBe(newestFirst($late));
    });

    it('bounds a slice by rows, not by time: a flood of one class in minutes, and many failures in one second, lose nothing and stall nowhere', function (): void {
        $now = CarbonImmutable::now('UTC');
        config(['trik.platform.failed_jobs_search.slice_rows' => 3]);
        $rare = [searchRow(RARE_JOB, $now->subHours(5)), searchRow(RARE_JOB, $now->subHours(3)->subMinutes(2))];
        $at = $now->subHours(3);
        foreach ([$at, $at, $at, $at, $at, $at->subSeconds(1), $at->subSeconds(2), $at->subSeconds(2), $at->subSeconds(2), $at->subSeconds(2)] as $k => $t) {
            $rare[] = searchRow(RARE_JOB, $t); // five in one second, then four in another: more than a slice's rows each
            searchRow('Modules\\WhatsApp\\Application\\Jobs\\AdvanceRun', $t->subMillis(1)->subSeconds($k % 2));
        }
        for ($k = 0; $k < 40; $k++) { // the flood, between the matches
            searchRow('Modules\\WhatsApp\\Application\\Jobs\\AdvanceRun', $now->subHours(4)->subSeconds($k));
        }

        [$ids, $metas] = searchAll($this, 'job=RareSearchJob&per_page=100');

        expect($ids)->toBe(newestFirst($rare))->and($ids)->toHaveCount(12)
            ->and(array_filter(array_column($metas, 'partial')))->toBe([]);
        // and in pages of 2, across the ties
        expect(searchAll($this, 'job=RareSearchJob&per_page=2')[0])->toBe(newestFirst($rare));
    });

    it('searches ?queue= alone over the same 14 days, in slices', function (): void {
        $now = CarbonImmutable::now('UTC');
        $mail = [];
        foreach ([0, 1, 7, 30, 31, 100, 200, 300] as $h) {
            $mail[] = searchRow('App\\Jobs\\A', $now->subHours($h), 'mail');
            searchRow('App\\Jobs\\A', $now->subHours($h)->subMinute());
        }
        $old = searchRow('App\\Jobs\\A', $now->subDays(20), 'mail');

        [$ids] = searchAll($this, 'queue=mail&per_page=3');

        expect($ids)->toBe(newestFirst($mail))->and($ids)->not->toContain($old);
        expect(searchAll($this, 'queue=mail&job=NotThere')[0])->toBe([]);
    });

    it('ends a page as partial when a slice times out, with a cursor that searches on (not a 503)', function (): void {
        $now = CarbonImmutable::now('UTC');
        $recent = searchRow(RARE_JOB, $now->subHour());
        $older = searchRow(RARE_JOB, $now->subDays(3));
        $mark = $now->subDay();
        config(['trik.platform.failed_jobs_search.slice_timeout_ms' => 1000]);
        // a slow table from a day back: every slice reaching past $mark sleeps past its statement timeout
        app()->instance(FailedJobs::class, new FailedJobs(function (Connection $db, CarbonImmutable $lo) use ($mark): void {
            if ($lo < $mark) {
                $db->select('select pg_sleep(3)');
            }
        }));

        $res = paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob&per_page=10')->assertOk();

        expect($res->json('data.*.id'))->toBe([$recent])
            ->and($res->json('meta.partial'))->toBeTrue()
            ->and($res->json('meta.next_cursor'))->toBeString();
        $back = CarbonImmutable::parse((string) $res->json('meta.searched_back_to'));
        expect($back->greaterThanOrEqualTo($mark) && $back->lessThanOrEqualTo($now->subHours(6)))->toBeTrue();
        $cursor = Cursor::fromEncoded((string) $res->json('meta.next_cursor'));
        expect($cursor?->parameter('id'))->toBe(0)
            ->and(CarbonImmutable::parse((string) $cursor?->parameter('failed_at'), 'UTC')->equalTo($back))->toBeTrue();

        // the table is quick again: "keep searching" goes on from there and finds the older one, once
        app()->forgetInstance(FailedJobs::class);
        $rest = [];
        $next = (string) $res->json('meta.next_cursor');
        while ($next !== '') {
            $page = paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob&per_page=10&cursor='.urlencode($next))->assertOk();
            array_push($rest, ...$page->json('data.*.id'));
            $next = (string) $page->json('meta.next_cursor');
        }
        expect($rest)->toBe([$older]);
    });

    it('answers partial, not 503, when the budget runs out before any slice finishes', function (): void {
        searchRow(RARE_JOB, CarbonImmutable::now('UTC')->subHour());
        config(['trik.platform.failed_jobs_search.budget_ms' => 150, 'trik.platform.failed_jobs_search.slice_timeout_ms' => 1000]);
        app()->instance(FailedJobs::class, new FailedJobs(fn (Connection $db) => $db->select('select pg_sleep(3)')));

        $res = paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob')->assertOk();

        expect($res->json('data'))->toBe([])
            ->and($res->json('meta.partial'))->toBeTrue()
            ->and($res->json('meta.next_cursor'))->toBeString();
        // the next page starts with a smaller slice: a search that keeps timing out gets down to the smallest, then answers
        $slice = Cursor::fromEncoded((string) $res->json('meta.next_cursor'))?->toArray()['slice'] ?? null;
        expect($slice)->toBeInt()->toBeLessThanOrEqual(FailedJobs::SLICE_SECONDS);
    });

    it('answers 503 only when even the smallest first slice takes longer than a slice may', function (): void {
        config(['trik.platform.failed_jobs_search.budget_ms' => 30_000, 'trik.platform.failed_jobs_search.slice_timeout_ms' => 50]);
        $sizes = [];
        app()->instance(FailedJobs::class, new FailedJobs(function (Connection $db, CarbonImmutable $lo) use (&$sizes): void {
            $sizes[] = (int) $lo->diffInSeconds(CarbonImmutable::now('UTC')->addSecond(), true);
            $db->select('select pg_sleep(3)');
        }));

        paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob')->assertStatus(503)
            ->assertJsonPath('code', 'failed-jobs-filter-timeout');
        expect($sizes)->toBe([6 * 3600, 3 * 3600, 5400, 2700, 1350, 900, 900]); // halved down to 15 minutes and 250 rows, then it gives up
    });

    it('refuses forged cursors, keeps working with cursors from before the slices', function (): void {
        $now = CarbonImmutable::now('UTC');
        $a = searchRow(RARE_JOB, $now->subMinutes(5));
        $b = searchRow(RARE_JOB, $now->subMinutes(10));
        $c = searchRow(RARE_JOB, $now->subDays(2));
        $get = fn (array $params, bool $next = true) => paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob&cursor='.urlencode((new Cursor($params, $next))->encode()));
        $row = Catalog::table('failed_jobs')->where('uuid', $a)->first();

        paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob&cursor=garbage')->assertStatus(400)->assertJsonPath('code', 'invalid-cursor');
        $get(['failed_at' => "' or 1=1 --", 'id' => 1])->assertStatus(400)->assertJsonPath('code', 'invalid-cursor');
        $get(['failed_at' => (string) $row?->failed_at, 'id' => '1) or (1=1'])->assertStatus(400)->assertJsonPath('code', 'invalid-cursor');
        $get(['id' => 1])->assertStatus(400);
        $get(['failed_at' => (string) $row?->failed_at, 'id' => (int) $row?->id], next: false)->assertStatus(400)->assertJsonPath('code', 'invalid-cursor');

        // the cursor the unfiltered list (and this list before #504) gave out: (failed_at, id), no slice size
        expect($get(['failed_at' => (string) $row?->failed_at, 'id' => (int) $row?->id])->assertOk()->json('data.*.id'))->toBe([$b, $c]);
        // a forged slice size is ignored; a forged time far ahead starts from now
        expect($get(['failed_at' => (string) $row?->failed_at, 'id' => (int) $row?->id, 'slice' => 'x; drop'])->assertOk()->json('data.*.id'))->toBe([$b, $c])
            ->and($get(['failed_at' => (string) $row?->failed_at, 'id' => (int) $row?->id, 'slice' => 1])->assertOk()->json('data.*.id'))->toBe([$b, $c])
            ->and($get(['failed_at' => '2099-01-01 00:00:00', 'id' => 1])->assertOk()->json('data.*.id'))->toBe([$a, $b, $c]);
        // without a filter there is no window: the meta says so
        expect(paAs($this->engineer)->getJson('/v1/admin/failed-jobs')->assertOk()->json('meta'))
            ->toMatchArray(['searched_back_to' => null, 'partial' => false]);
    });

    it('keeps searching after a partial page that ended on a second with more rows than a slice reads: nothing skipped or shown twice', function (): void {
        $now = CarbonImmutable::now('UTC');
        config(['trik.platform.failed_jobs_search.slice_rows' => 3]);
        $tie = $now->subHour();
        $rare = [];
        for ($k = 0; $k < 5; $k++) {
            $rare[] = searchRow(RARE_JOB, $tie); // the first slice's row cap raises its lower bound to this second
        }
        $rare[] = searchRow(RARE_JOB, $now->subHours(20));
        $rare[] = searchRow(RARE_JOB, $now->subDays(3));
        $mark = $now->subHours(7); // the first slice (6 hours) is quick, the next one (from $tie back) times out
        app()->instance(FailedJobs::class, new FailedJobs(function (Connection $db, CarbonImmutable $lo) use ($mark): void {
            if ($lo < $mark) {
                $db->select('select pg_sleep(3)');
            }
        }));

        $res = paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob&per_page=10')->assertOk();

        expect($res->json('data.*.id'))->toBe(array_slice(newestFirst($rare), 0, 5))
            ->and($res->json('meta.partial'))->toBeTrue()
            ->and(CarbonImmutable::parse((string) $res->json('meta.searched_back_to'))->equalTo($tie))->toBeTrue();

        app()->forgetInstance(FailedJobs::class);
        $ids = $res->json('data.*.id');
        $next = (string) $res->json('meta.next_cursor');
        while ($next !== '') {
            $page = paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob&per_page=10&cursor='.urlencode($next))->assertOk();
            array_push($ids, ...$page->json('data.*.id'));
            $next = (string) $page->json('meta.next_cursor');
        }
        expect($ids)->toBe(newestFirst($rare));
    });

    it('reads the second below a boundary second that holds more rows than a slice may (a later slice, not the first)', function (): void {
        $now = CarbonImmutable::now('UTC');
        config(['trik.platform.failed_jobs_search.slice_rows' => FailedJobs::SLICE_MIN_ROWS]);
        $t = $now->subHours(2);
        $rare = [searchRow(RARE_JOB, $t), searchRow(RARE_JOB, $t), searchRow(RARE_JOB, $t->subSecond()), searchRow(RARE_JOB, $now->subDays(3))];
        $flood = [];
        for ($k = 0; $k < 4 * FailedJobs::SLICE_MIN_ROWS; $k++) { // more than the cap, even once a quick slice has doubled it
            $uuid = (string) Str::uuid();
            $flood[] = ['uuid' => $uuid, 'connection' => 'redis', 'queue' => 'default', 'exception' => 'x', 'failed_at' => $t->format('Y-m-d H:i:s'),
                'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'Modules\\WhatsApp\\Application\\Jobs\\AdvanceRun'])];
        }
        Catalog::table('failed_jobs')->insert($flood);

        foreach ([100, 1] as $perPage) {
            [$ids, $metas] = searchAll($this, 'job=RareSearchJob&per_page='.$perPage);
            expect($ids)->toBe(newestFirst($rare))
                ->and(array_filter(array_column($metas, 'partial')))->toBe([]);
        }
    });

    it('bounds forged cursors: before the window ends the search, oversized slice and row hints are ignored', function (): void {
        $now = CarbonImmutable::now('UTC');
        $a = searchRow(RARE_JOB, $now->subMinutes(5));
        $b = searchRow(RARE_JOB, $now->subDays(2));
        $get = fn (array $params) => paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob&cursor='.urlencode((new Cursor($params))->encode()))->assertOk();

        expect($get(['failed_at' => '1970-01-01 00:00:00', 'id' => 1])->json())->toMatchArray(['data' => []])
            ->and($get(['failed_at' => '1970-01-01 00:00:00', 'id' => 1])->json('meta.next_cursor'))->toBeNull();
        $res = $get(['failed_at' => $now->addMinute()->format('Y-m-d H:i:s'), 'id' => PHP_INT_MAX, 'slice' => PHP_INT_MAX, 'rows' => PHP_INT_MAX]);
        expect($res->json('data.*.id'))->toBe([$a, $b]);
        expect($get(['failed_at' => $now->addMinute()->format('Y-m-d H:i:s'), 'id' => 1, 'slice' => 1, 'rows' => 1])->json('data.*.id'))->toBe([$a, $b]);
        // a datetime that is not a timestamp at all is refused, a huge id beyond bigint too
        paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob&cursor='.urlencode((new Cursor(['failed_at' => 'not a date', 'id' => 1]))->encode()))->assertStatus(400);
        paAs($this->engineer)->getJson('/v1/admin/failed-jobs?job=RareSearchJob&cursor='.urlencode((new Cursor(['failed_at' => '2026-12-14 11:00:00', 'id' => 1e30]))->encode()))->assertStatus(400);
    });

    it('needs platform.maintenance.manage', function (): void {
        foreach ([PlatformRole::Support, PlatformRole::Finance] as $role) {
            $staff = paSignIn(paUser($role));
            paAs($staff)->getJson('/v1/admin/failed-jobs?job=RareSearchJob')->assertForbidden();
            paAs($staff)->getJson('/v1/admin/failed-jobs?queue=default')->assertForbidden();
        }
    });
});
