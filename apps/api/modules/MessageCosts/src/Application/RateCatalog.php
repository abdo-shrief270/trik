<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\MessageCosts\Domain\Market;
use Modules\MessageCosts\Domain\PricingCategory;

/** Meta's rates as the catalog has them (`message_costs_rates`): the newest rate in effect on a day. */
final class RateCatalog
{
    /** @return list<array{market: string, category: string, currency: string, rate_micros: int, effective_from: string, source: string}> */
    public function inEffect(DateTimeInterface $on): array
    {
        $rows = DB::select(
            'select distinct on (market, category) market, category, currency, rate_micros, effective_from, source from message_costs_rates'
            .' where effective_from <= ?::date order by market, category, effective_from desc',
            [$on->format('Y-m-d')],
        );

        return array_values(array_map(function (object $row): array {
            $r = array_map(fn (mixed $v): string => is_scalar($v) ? (string) $v : '', get_object_vars($row));

            return [
                'market' => $r['market'] ?? '', 'category' => $r['category'] ?? '', 'currency' => trim($r['currency'] ?? 'USD'),
                'rate_micros' => (int) ($r['rate_micros'] ?? 0), 'effective_from' => $r['effective_from'] ?? '', 'source' => $r['source'] ?? '',
            ];
        }, $rows));
    }

    /**
     * Per market, the rate of one category on a day (a market without its own rate takes `other`'s).
     *
     * @return array<string, int> market => micros
     */
    public function forCategory(PricingCategory $category, DateTimeInterface $on): array
    {
        $byMarket = [];
        foreach ($this->inEffect($on) as $rate) {
            if ($rate['category'] === $category->value) {
                $byMarket[$rate['market']] = $rate['rate_micros'];
            }
        }
        $out = [];
        foreach (Market::cases() as $market) {
            $out[$market->value] = $byMarket[$market->value] ?? $byMarket[Market::Other->value] ?? 0;
        }

        return $out;
    }
}
