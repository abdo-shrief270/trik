<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * Shares one day's ad spend and message costs out to that day's orders (#220, #222, #224), in the workspace's currency.
 * Every amount is allocated exactly (Split): the orders' shares plus `unallocated` add up to the day's spend and costs.
 *
 *  1. Ad spend with an ad id goes to the orders whose conversation started from that ad (Click-to-WhatsApp referral,
 *     `ad:<id>` attribution), evenly.
 *  2. Spend left over (an ad with no such order that day, or a row without an ad id) goes to the orders from a chat link
 *     whose UTM campaign is the spend's campaign id or name (case-insensitive), evenly per campaign.
 *  3. What is still left is blended: spread evenly over every order placed that day.
 *  4. Message costs are spread evenly over every order placed that day.
 * With no order that day, the spend and costs stay `unallocated` (shown on the day, not on any order).
 */
final class DayAllocation
{
    /**
     * @param  array<string, array{ad: string|null, campaigns: list<string>}>  $orders  order id => its ad id and lower-cased chat link UTM campaigns
     * @param  list<array{ad_id: string, campaign_id: string, campaign_name: string|null, amount: int}>  $spend  converted rows
     * @return array{ad: array<string, int>, message: array<string, int>, unallocated: int}
     */
    public static function allocate(array $orders, array $spend, int $messageCost): array
    {
        ksort($orders, SORT_STRING); // the same remainders on every run
        $ids = array_map('strval', array_keys($orders));
        $ad = array_fill_keys($ids, 0);
        $byAd = [];
        $byCampaign = [];
        foreach ($ids as $id) {
            if ($orders[$id]['ad'] !== null && $orders[$id]['ad'] !== '') {
                $byAd[$orders[$id]['ad']][] = $id;
            }
            foreach ($orders[$id]['campaigns'] as $c) {
                $byCampaign[$c][] = $id;
            }
        }

        $blended = 0;
        $toCampaign = []; // campaign key => [amount, list of match keys]
        $adTotals = [];
        foreach ($spend as $row) {
            if ($row['amount'] <= 0) {
                continue;
            }
            if ($row['ad_id'] !== '' && isset($byAd[$row['ad_id']])) {
                $adTotals[$row['ad_id']] = ($adTotals[$row['ad_id']] ?? 0) + $row['amount'];

                continue;
            }
            $keys = array_values(array_unique(array_filter([mb_strtolower($row['campaign_id']), mb_strtolower((string) $row['campaign_name'])], fn (string $k): bool => $k !== '')));
            $key = implode('|', $keys);
            if ($key === '') {
                $blended += $row['amount'];

                continue;
            }
            $toCampaign[$key] ??= [0, $keys];
            $toCampaign[$key][0] += $row['amount'];
        }
        ksort($adTotals, SORT_STRING);
        foreach ($adTotals as $adId => $amount) {
            foreach (Split::even($amount, count($byAd[$adId])) as $i => $share) {
                $ad[$byAd[$adId][$i]] += $share;
            }
        }
        ksort($toCampaign, SORT_STRING);
        foreach ($toCampaign as [$amount, $keys]) {
            $matched = [];
            foreach ($keys as $k) {
                foreach ($byCampaign[$k] ?? [] as $id) {
                    $matched[$id] = true;
                }
            }
            if ($matched === []) {
                $blended += $amount;

                continue;
            }
            $targets = array_keys($matched);
            sort($targets, SORT_STRING);
            foreach (Split::even($amount, count($targets)) as $i => $share) {
                $ad[(string) $targets[$i]] += $share;
            }
        }

        $message = array_fill_keys($ids, 0);
        if ($ids === []) {
            return ['ad' => [], 'message' => [], 'unallocated' => $blended + $messageCost];
        }
        foreach (Split::even($blended, count($ids)) as $i => $share) {
            $ad[$ids[$i]] += $share;
        }
        foreach (Split::even($messageCost, count($ids)) as $i => $share) {
            $message[$ids[$i]] = $share;
        }

        return ['ad' => $ad, 'message' => $message, 'unallocated' => 0];
    }
}
