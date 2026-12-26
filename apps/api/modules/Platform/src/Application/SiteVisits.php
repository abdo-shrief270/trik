<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use stdClass;

/**
 * Which reel or post brings people from the marketing site to its WhatsApp button (#177): three totals per Cairo day and
 * source. Nothing about a visitor is kept or could be worked out from it, so the site needs no consent banner; keep it so.
 */
final class SiteVisits
{
    /** What the site says happened, and the totals each adds to (a visit begins with a page). */
    public const array EVENTS = ['visit' => ['visits', 'pages'], 'page' => ['pages'], 'whatsapp' => ['whatsapp']];

    /**
     * A link's name as the site cleans it (packages/contracts/site-source-names.json holds the site, HQ and this to the same
     * names). It starts with a letter and has no long number in it, so a phone number never gets in.
     */
    public const string SOURCE = '/^(?!.*\d{9})[a-z](?:[a-z0-9_-]{0,38}[a-z0-9])?$/D';

    /** Names in a day before new ones go under OTHER together, so nobody can fill the table with made-up links. */
    public const int SOURCES_A_DAY = 100;

    /** A name counted in these last days (HQ's longest period) keeps its own row past the cap: made-up names don't hide the links in use. */
    public const int KNOWN_FOR_DAYS = 30;

    /** Rows HQ lists; the totals always count every source. */
    public const int LISTED = 100;

    private const string DIRECT = '';

    private const string OTHER = '*';

    private const string ZONE = 'Africa/Cairo';

    /**
     * Adds to the day's totals, in one statement; the days before are only read for a name without a row today, past the
     * cap. Requests at the same moment may each bring a new name past it: a few rows more, no lock for every visitor.
     *
     * The commit doesn't wait for the disk or a replica (synchronous_commit, for this one alone). Everybody adds to the same
     * few rows, one after another: waiting made each hold its row for the length of a disk write, so a burst kept every worker
     * of the API in that queue. A server that loses power loses the counts of its last moment.
     *
     * @param  key-of<self::EVENTS>  $event
     */
    public function count(string $event, ?string $source): void
    {
        $add = fn (string $total): int => in_array($total, self::EVENTS[$event], true) ? 1 : 0;

        Catalog::connection()->affectingStatement(<<<'SQL'
            with e as (select cast(:day as date) as day, cast(:source as varchar) as source)
            insert into platform_site_visits as t (day, source, visits, pages, whatsapp)
            select e.day,
                   case when e.source = ''
                          or exists (select 1 from platform_site_visits v where v.day = e.day and v.source = e.source)
                          or (select count(*) from platform_site_visits v where v.day = e.day and v.source not in ('', '*')) < cast(:cap as integer)
                          or exists (select 1 from platform_site_visits v where v.source = e.source and v.day >= e.day - cast(:known as integer) and v.day < e.day)
                        then e.source else '*' end,
                   cast(:visits as integer), cast(:pages as integer), cast(:whatsapp as integer)
            from e
            where set_config('synchronous_commit', 'off', true) = 'off'
            on conflict (day, source) do update
               set visits = t.visits + excluded.visits, pages = t.pages + excluded.pages, whatsapp = t.whatsapp + excluded.whatsapp
            SQL, [
            'day' => now(self::ZONE)->toDateString(), 'source' => $source ?? self::DIRECT, 'cap' => self::SOURCES_A_DAY, 'known' => self::KNOWN_FOR_DAYS - 1,
            'visits' => $add('visits'), 'pages' => $add('pages'), 'whatsapp' => $add('whatsapp'),
        ]);
    }

    /**
     * The last $days Cairo days, today included, the source with the most visits first.
     *
     * @return array{days: int, from: string, to: string, totals: array{sources: int, visits: int, pages: int, whatsapp: int}, sources: list<array{source: string|null, kind: string, visits: int, pages: int, whatsapp: int}>}
     */
    public function report(int $days): array
    {
        $today = now(self::ZONE);
        $from = $today->copy()->subDays($days - 1)->toDateString();
        $rows = Catalog::table('platform_site_visits')->whereBetween('day', [$from, $today->toDateString()])->groupBy('source')
            ->selectRaw('source, sum(visits) as visits, sum(pages) as pages, sum(whatsapp) as whatsapp')
            ->orderByRaw('sum(visits) desc, sum(whatsapp) desc, source')->get();

        return [
            'days' => $days, 'from' => $from, 'to' => $today->toDateString(),
            'totals' => [
                'sources' => $rows->whereNotIn('source', [self::DIRECT, self::OTHER])->count(),
                'visits' => (int) $rows->sum('visits'), 'pages' => (int) $rows->sum('pages'), 'whatsapp' => (int) $rows->sum('whatsapp'),
            ],
            'sources' => array_values($rows->take(self::LISTED)->map(fn (stdClass $r): array => [
                'source' => in_array($r->source, [self::DIRECT, self::OTHER], true) ? null : (string) $r->source,
                'kind' => match ($r->source) {
                    self::DIRECT => 'direct', self::OTHER => 'other', default => 'link'
                },
                'visits' => (int) $r->visits, 'pages' => (int) $r->pages, 'whatsapp' => (int) $r->whatsapp,
            ])->all()),
        ];
    }
}
