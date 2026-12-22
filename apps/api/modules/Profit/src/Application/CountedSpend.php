<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

/**
 * Which ad spend rows count (#584 follow-up): one source per platform and day, then the most detailed level, so the same
 * money is never counted twice when a CSV and an account's API (or two levels of one export) cover the same day.
 *
 *  1. **The API wins over a CSV, per platform and day.** When a connected account synced any row for a platform's day,
 *     that day's CSV rows of the platform are kept (listed with `counted: false`) but not counted: a campaign-level CSV
 *     plus the API's ad-level rows would otherwise add the same spend twice (a CSV usually names a campaign where the API
 *     gives its id, so the rows can't be matched one by one).
 *  2. **The most detailed level wins, within the counted source.** A campaign-level row (no ad set, no ad) doesn't count
 *     when the same source has ad-set or ad rows of that campaign that day; an ad-set row doesn't count when the same
 *     source has ad rows of that ad set.
 *
 * `SQL` is a boolean expression on the row aliased `s` (a table read as `profit_ad_spend s`).
 */
final class CountedSpend
{
    public const string SQL = <<<'SQL'
        ((s.source = 'api' or not exists (
            select 1 from profit_ad_spend a
            where a.workspace_id = s.workspace_id and a.platform = s.platform and a.day = s.day and a.source = 'api'
        ))
        and not (s.ad_id = '' and exists (
            select 1 from profit_ad_spend d
            where d.workspace_id = s.workspace_id and d.platform = s.platform and d.day = s.day and d.source = s.source
              and d.campaign_id = s.campaign_id
              and ((d.ad_id <> '' and (s.adset_id = '' or d.adset_id = s.adset_id)) or (s.adset_id = '' and d.adset_id <> ''))
        )))
        SQL;
}
