<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Http\CursorPage;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Profit\Application\Contracts\AdSpendRow;
use Modules\Profit\Domain\AdPlatform;
use Modules\Profit\Domain\AdSpendCsv;
use Modules\Profit\Domain\CsvTable;
use Modules\Profit\Domain\Currency;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Daily ad spend per campaign / ad set / ad (#222), from an account's API or a CSV. A row is keyed by platform, day and
 * the three ids: importing the same day again replaces it (a re-import or a later sync never counts spend twice). Each
 * row keeps its own currency and amount, plus the amount in the workspace's currency at the stored rate of its day
 * (`spend_converted`, null until a rate exists). Saving spend recomputes the profit of its days. Which rows count when a CSV
 * and an account's API (or two levels) cover the same platform and day: CountedSpend.
 */
final class AdSpend
{
    public const int MAX_SPEND = 100_000_000_000;

    public function __construct(private readonly WorkspaceLocale $locale, private readonly Recompute $recompute) {}

    /**
     * @param  list<array{platform: string, day: string, campaign_id: string, campaign_name: string|null, adset_id: string, adset_name: string|null, ad_id: string, ad_name: string|null, currency: string, spend: int, impressions: int, clicks: int}>  $rows
     * @return list<string> the days written
     */
    public function save(string $workspaceId, array $rows, string $source, ?string $accountId = null): array
    {
        $now = now();
        $days = [];
        DB::transaction(function () use ($workspaceId, $rows, $source, $accountId, $now, &$days): void {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('profit_ad_spend')->upsert(array_map(function (array $r) use ($workspaceId, $source, $accountId, $now, &$days): array {
                    $days[$r['day']] = true;

                    return [
                        'id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'platform' => $r['platform'], 'day' => $r['day'],
                        'campaign_id' => $r['campaign_id'], 'adset_id' => $r['adset_id'], 'ad_id' => $r['ad_id'],
                        'account_id' => $accountId, 'campaign_name' => $r['campaign_name'], 'adset_name' => $r['adset_name'], 'ad_name' => $r['ad_name'],
                        'currency' => $r['currency'], 'spend' => $r['spend'], 'spend_converted' => null,
                        'impressions' => $r['impressions'], 'clicks' => $r['clicks'], 'source' => $source, 'updated_at' => $now,
                    ];
                }, $chunk), ['workspace_id', 'platform', 'day', 'campaign_id', 'adset_id', 'ad_id'],
                    ['account_id', 'campaign_name', 'adset_name', 'ad_name', 'currency', 'spend', 'spend_converted', 'impressions', 'clicks', 'source', 'updated_at']);
            }
        });
        $this->convertPending();
        $days = array_keys($days);
        $this->recompute->days($workspaceId, array_map('strval', $days));

        return array_map('strval', $days);
    }

    /**
     * An account's rows from its platform.
     *
     * @param  list<AdSpendRow>  $rows
     * @return list<string> the days written
     */
    public function saveFromSource(string $workspaceId, string $accountId, string $platform, string $currency, array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            if ($r->spend < 0 || $r->spend > self::MAX_SPEND || CarbonImmutable::createFromFormat('!Y-m-d', $r->day) === null) {
                continue;
            }
            $out[] = [
                'platform' => $platform, 'day' => $r->day,
                'campaign_id' => mb_substr($r->campaignId, 0, 100), 'campaign_name' => $r->campaignName === null ? null : mb_substr($r->campaignName, 0, 255),
                'adset_id' => mb_substr($r->adsetId, 0, 100), 'adset_name' => $r->adsetName === null ? null : mb_substr($r->adsetName, 0, 255),
                'ad_id' => mb_substr($r->adId, 0, 100), 'ad_name' => $r->adName === null ? null : mb_substr($r->adName, 0, 255),
                'currency' => $currency, 'spend' => $r->spend, 'impressions' => max(0, $r->impressions), 'clicks' => max(0, $r->clicks),
            ];
        }

        return $this->save($workspaceId, $out, 'api', $accountId);
    }

    /**
     * @return array{rows: int, saved: int, rejected: int, days: list<string>, errors: list<array{line: int, column: string|null, reason: string}>}
     */
    public function import(string $workspaceId, string $contents, ?AdPlatform $platform, ?string $currency): array
    {
        $currency ??= $this->locale->get($workspaceId)['currency'];
        $parsed = AdSpendCsv::parse(CsvTable::read($contents), $platform, $currency);
        $rows = [];
        $errors = $parsed['errors'];
        $rejected = $parsed['rejected'];
        foreach ($parsed['spend'] as $r) {
            if ($r['spend'] > self::MAX_SPEND) {
                $rejected++;
                $errors[] = ['line' => 0, 'column' => 'spend', 'reason' => 'invalid_amount'];

                continue;
            }
            $rows[] = $r;
        }
        $days = $this->save($workspaceId, $rows, 'csv');

        return ['rows' => $parsed['rows'], 'saved' => count($rows), 'rejected' => $rejected, 'days' => $days, 'errors' => array_slice($errors, 0, AdSpendCsv::MAX_ERRORS)];
    }

    /** Fills `spend_converted` where a rate now exists (the workspace's own currency converts 1:1). */
    public function convertPending(): void
    {
        $currency = null;
        $lookup = null;
        foreach (DB::select('select workspace_id, platform, day, campaign_id, adset_id, ad_id, currency, spend from profit_ad_spend where spend_converted is null limit 20000') as $r) {
            $currency ??= $this->locale->get((string) $r->workspace_id)['currency'];
            $lookup ??= app(FxRates::class)->lookup();
            $cur = trim((string) $r->currency);
            $day = substr((string) $r->day, 0, 10);
            $micros = $cur === $currency ? 1_000_000 : $lookup($cur, $day);
            if ($micros === null) {
                continue;
            }
            DB::update(
                'update profit_ad_spend set spend_converted = ? where workspace_id = ?::uuid and platform = ? and day = ?::date and campaign_id = ? and adset_id = ? and ad_id = ?',
                [Currency::convert((int) $r->spend, $cur, $currency, $micros), $r->workspace_id, $r->platform, $day, $r->campaign_id, $r->adset_id, $r->ad_id],
            );
        }
    }

    public function page(Request $request, ?string $from, ?string $to, ?string $platform): JsonResponse
    {
        // the outer columns stay unqualified (the cursor's keys are day and id); CountedSpend reads the row as `s`
        $query = DB::table('profit_ad_spend', 's')->select('s.*')->selectRaw(CountedSpend::SQL.' as counted')->orderByDesc('day')->orderByDesc('id');
        if ($from !== null) {
            $query->where('day', '>=', $from);
        }
        if ($to !== null) {
            $query->where('day', '<=', $to);
        }
        if ($platform !== null) {
            $query->where('platform', $platform);
        }
        $page = $query->cursorPaginate(CursorPage::perPage($request), ['*'], cursor: CursorPage::cursor($request, ['day' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (\stdClass $r): array => [
            'id' => (string) $r->id, 'platform' => (string) $r->platform, 'day' => substr((string) $r->day, 0, 10),
            'campaign_id' => (string) $r->campaign_id, 'campaign_name' => $r->campaign_name,
            'adset_id' => (string) $r->adset_id, 'adset_name' => $r->adset_name,
            'ad_id' => (string) $r->ad_id, 'ad_name' => $r->ad_name,
            'account_id' => $r->account_id, 'currency' => trim((string) $r->currency), 'spend' => (int) $r->spend,
            'spend_converted' => $r->spend_converted === null ? null : (int) $r->spend_converted,
            'impressions' => (int) $r->impressions, 'clicks' => (int) $r->clicks, 'source' => (string) $r->source,
            'counted' => (bool) $r->counted,
        ]);
    }
}
