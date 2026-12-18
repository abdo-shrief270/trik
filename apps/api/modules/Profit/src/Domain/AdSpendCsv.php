<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * An ad spend export (#222), as Meta Ads Manager, TikTok, Google Ads or Snapchat download it, or a sheet the seller
 * keeps: one row per day (and campaign, ad set or ad). Needs a day and the amount spent; the platform comes from a
 * column or from the import's `platform`. Names are recognised in English and Arabic ("Amount spent (USD)", "Day",
 * "Campaign name", "Ad set ID", "Ad group", "Cost", "التاريخ", "المبلغ المنفق"…). The currency comes from a column, from
 * the spend header ("Amount spent (USD)"), or the import's currency. Rows for the same day and ids are added up.
 */
final class AdSpendCsv
{
    public const int MAX_ERRORS = 100;

    private const array COLUMNS = [
        'day' => '/^(day|date|reporting starts|reporting start|stat_time_day|by day|segments\.date|start time|التاريخ|اليوم|بداية التقرير)$/u',
        'platform' => '/^(platform|network|channel|المنصة|القناة)$/u',
        'campaign_id' => '/^(campaign[ _]?id|campaign_id|معرف الحملة|رقم الحملة)$/u',
        'campaign_name' => '/^(campaign|campaign[ _]?name|campaign_name|اسم الحملة|الحملة)$/u',
        'adset_id' => '/^(ad[ _]?set[ _]?id|adset_id|ad[ _]?group[ _]?id|adgroup_id|ad squad id|معرف المجموعة الإعلانية)$/u',
        'adset_name' => '/^(ad[ _]?set|ad[ _]?set[ _]?name|adset_name|ad[ _]?group|ad[ _]?group[ _]?name|adgroup_name|ad squad name|المجموعة الإعلانية|اسم المجموعة الإعلانية)$/u',
        'ad_id' => '/^(ad[ _]?id|ad_id|معرف الإعلان|رقم الإعلان)$/u',
        'ad_name' => '/^(ad|ad[ _]?name|ad_name|اسم الإعلان|الإعلان)$/u',
        'spend' => '/^(spend|amount spent|amount spent \(([a-z]{3})\)|cost|cost \(([a-z]{3})\)|spend \(([a-z]{3})\)|المبلغ المنفق|المبلغ المنفق \(([a-z]{3})\)|الإنفاق|التكلفة)$/u',
        'currency' => '/^(currency|currency code|العملة)$/u',
        'impressions' => '/^(impressions|impr\.?|مرات الظهور)$/u',
        'clicks' => '/^(clicks|link clicks|clicks \(all\)|swipes|swipe ups|النقرات|نقرات على الرابط)$/u',
    ];

    /**
     * @param  list<array{line: int, cells: list<string>}>  $rows
     * @return array{spend: list<array{platform: string, day: string, campaign_id: string, campaign_name: string|null, adset_id: string, adset_name: string|null, ad_id: string, ad_name: string|null, currency: string, spend: int, impressions: int, clicks: int}>, rows: int, rejected: int, errors: list<array{line: int, column: string|null, reason: string}>}
     */
    public static function parse(array $rows, ?AdPlatform $platform, string $currency): array
    {
        $errors = [];
        $error = function (int $line, ?string $column, string $reason) use (&$errors): void {
            if (count($errors) < self::MAX_ERRORS) {
                $errors[] = ['line' => $line, 'column' => $column, 'reason' => $reason];
            }
        };
        if ($rows === []) {
            return ['spend' => [], 'rows' => 0, 'rejected' => 0, 'errors' => []];
        }
        $header = array_shift($rows)['cells'];
        $map = CsvTable::columns($header, self::COLUMNS);
        if (! isset($map['day'], $map['spend']) || (! isset($map['platform']) && $platform === null)) {
            return ['spend' => [], 'rows' => count($rows), 'rejected' => count($rows), 'errors' => [['line' => 1, 'column' => null, 'reason' => 'missing_columns']]];
        }
        if (preg_match('/\(([a-z]{3})\)/', mb_strtolower($header[$map['spend']]), $m) === 1) {
            $currency = strtoupper($m[1]);
        }

        $out = [];
        $rejected = 0;
        foreach ($rows as $row) {
            $cell = fn (string $f): string => isset($map[$f]) ? trim($row['cells'][$map[$f]] ?? '') : '';
            $name = fn (string $f): ?string => $cell($f) === '' ? null : mb_substr($cell($f), 0, 255);
            $id = fn (string $f): string => mb_substr($cell($f), 0, 100);
            $rowPlatform = $cell('platform') === '' ? $platform : AdPlatform::fromLabel($cell('platform'));
            $cur = $cell('currency') === '' ? $currency : strtoupper($cell('currency'));
            $day = CsvTable::date($cell('day'));
            $spend = Currency::parse($cell('spend') === '' ? '0' : $cell('spend'), $cur);
            $impressions = CsvTable::count($cell('impressions'));
            $clicks = CsvTable::count($cell('clicks'));
            $reason = match (true) {
                $day === null => ['day', 'invalid_date'],
                $rowPlatform === null => ['platform', 'invalid_platform'],
                ! Currency::valid($cur) => ['currency', 'invalid_currency'],
                $spend === null => ['spend', 'invalid_amount'],
                $impressions === null => ['impressions', 'invalid_number'],
                $clicks === null => ['clicks', 'invalid_number'],
                default => null,
            };
            if ($reason !== null) {
                $rejected++;
                $error($row['line'], $reason[0], $reason[1]);

                continue;
            }
            if ($day === null || $rowPlatform === null || $spend === null) {
                continue; // unreachable: the reasons above cover them
            }
            $key = implode("\0", [$rowPlatform->value, $day, $id('campaign_id') ?: ($name('campaign_name') ?? ''), $id('adset_id'), $id('ad_id')]);
            if (isset($out[$key])) {
                if ($out[$key]['currency'] !== $cur) {
                    $rejected++;
                    $error($row['line'], 'currency', 'mixed_currency');

                    continue;
                }
                $out[$key]['spend'] += $spend;
                $out[$key]['impressions'] += (int) $impressions;
                $out[$key]['clicks'] += (int) $clicks;

                continue;
            }
            $out[$key] = [
                'platform' => $rowPlatform->value, 'day' => $day,
                // a campaign known only by name is keyed by its name (attribution matches either)
                'campaign_id' => $id('campaign_id') !== '' ? $id('campaign_id') : mb_substr($name('campaign_name') ?? '', 0, 100),
                'campaign_name' => $name('campaign_name'),
                'adset_id' => $id('adset_id'), 'adset_name' => $name('adset_name'),
                'ad_id' => $id('ad_id'), 'ad_name' => $name('ad_name'),
                'currency' => $cur, 'spend' => $spend, 'impressions' => (int) $impressions, 'clicks' => (int) $clicks,
            ];
        }

        return ['spend' => array_values($out), 'rows' => count($rows), 'rejected' => $rejected, 'errors' => $errors];
    }
}
