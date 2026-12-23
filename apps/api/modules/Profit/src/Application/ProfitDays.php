<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Profit\CourierFees;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Channels\Application\OrderSources;
use Modules\MessageCosts\Application\CostReport;
use Modules\Orders\Application\OrderCostInputs;
use Modules\Profit\Domain\Currency;
use Modules\Profit\Domain\DayAllocation;
use Modules\Profit\Domain\OrderFacts;
use Modules\Profit\Domain\ProfitBreakdown;
use Modules\Profit\Domain\ProfitFormula;
use Modules\Profit\Domain\Rollup;
use Modules\Profit\Domain\Split;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Computes one workspace day (#220, #223): every order placed that day (workspace time zone) gets its profit
 * (ProfitFormula) with its share of the day's ad spend and message costs (DayAllocation), written to profit_orders; then
 * the day's rollup rows (profit_daily, per dimension) are rebuilt from those results. One transaction, serialised per
 * workspace day by an advisory lock taken before the inputs are read, so two runs of the same day never interleave. A day holds a bounded number of
 * orders (a day's), so the job's memory and time are bounded too.
 */
final class ProfitDays
{
    public const array PARTS = ['revenue', 'product_cost', 'shipping_cost', 'return_cost', 'cod_fee', 'payment_fee', 'message_cost', 'ad_cost'];

    public function __construct(
        private readonly WorkspaceLocale $locale,
        private readonly OrderCostInputs $orders,
        private readonly OrderSources $sources,
        private readonly CostReport $messageCosts,
        private readonly CourierFees $courierFees,
        private readonly ProductCosts $productCosts,
        private readonly ProfitSettings $settings,
        private readonly FxRates $rates,
    ) {}

    /**
     * Reads and writes under one advisory lock per workspace day: a run that started earlier (with older inputs) can't
     * commit its results over a later run's.
     *
     * @return array{orders: int, unallocated: int}
     */
    public function compute(string $workspaceId, string $day): array
    {
        return DB::transaction(function () use ($workspaceId, $day): array {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['profit:day:'.$workspaceId.':'.$day]);

            return $this->computeLocked($workspaceId, $day);
        });
    }

    /** @return array{orders: int, unallocated: int} */
    private function computeLocked(string $workspaceId, string $day): array
    {
        $started = microtime(true);
        ['timezone' => $tz, 'currency' => $currency] = $this->locale->get($workspaceId);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $day, $tz);
        if ($from === null) {
            throw new \InvalidArgumentException('Invalid day.');
        }
        $orders = $this->orders->placedBetween($from->utc(), $from->addDay()->startOfDay()->utc());
        $ids = array_map(fn (array $o): string => $o['id'], $orders);
        $settings = $this->settings->get($workspaceId);
        $rate = $this->rates->lookup();
        $dayMissingFx = false;

        // amount in $cur (minor) → workspace currency, or null without a stored rate
        $convert = function (int $amount, string $cur) use ($currency, $rate, $day): ?int {
            if ($cur === $currency || $amount === 0) {
                return $amount;
            }
            $micros = $rate($cur, $day);

            return $micros === null ? null : Currency::convert($amount, $cur, $currency, $micros);
        };

        // the day's ad spend that counts (CountedSpend: one source per platform, the most detailed level), converted
        $spend = [];
        $labels = [];
        foreach (DB::select('select s.ad_id, s.campaign_id, s.campaign_name, s.ad_name, s.currency, s.spend, s.spend_converted from profit_ad_spend s where s.workspace_id = ?::uuid and s.day = ?::date and '.CountedSpend::SQL, [$workspaceId, $day]) as $r) {
            $amount = $r->spend_converted !== null ? (int) $r->spend_converted : $convert((int) $r->spend, trim((string) $r->currency));
            if ($amount === null) {
                $dayMissingFx = true;

                continue;
            }
            $spend[] = ['ad_id' => (string) $r->ad_id, 'campaign_id' => (string) $r->campaign_id, 'campaign_name' => is_string($r->campaign_name) ? $r->campaign_name : null, 'amount' => $amount];
            if ((string) $r->ad_id !== '') {
                $labels['ad:'.$r->ad_id] = is_string($r->ad_name) ? $r->ad_name : (is_string($r->campaign_name) ? $r->campaign_name : null);
            }
        }

        // the day's WhatsApp costs (USD micros) → workspace currency
        $messageMicros = (int) $this->messageCosts->total($workspaceId, $day, $day)['cost_micros'];
        $messageCost = 0;
        if ($messageMicros > 0) {
            $usd = $currency === 'USD' ? 1_000_000 : $rate('USD', $day);
            if ($usd === null && $currency === 'EGP') {
                // Trik's labelled estimate (MESSAGE_COSTS_EGP_PER_USD); the orders are marked fx_rate missing
                $usd = (int) round((float) config('message_costs.egp_per_usd', 50.0) * 1_000_000);
                $dayMissingFx = true;
            }
            if ($usd === null) {
                $dayMissingFx = true;
            } else {
                // USD micros × (workspace units per USD, micros) → workspace minor units, exactly
                $messageCost = Currency::mulDiv($messageMicros, $usd * 10 ** Currency::digits($currency), 1_000_000_000_000);
            }
        }

        $sources = $this->sources->forOrders($ids);
        $allocationInput = [];
        foreach ($ids as $id) {
            $s = $sources[$id] ?? null;
            $allocationInput[$id] = [
                'ad' => $s !== null && $s['kind'] === 'ad' ? $s['ad_id'] : null,
                'campaigns' => $s !== null && $s['kind'] === 'chat_link' && $s['utm_campaign'] !== null ? [mb_strtolower($s['utm_campaign'])] : [],
            ];
        }
        $allocation = DayAllocation::allocate($allocationInput, $spend, $messageCost);

        $skus = [];
        foreach ($orders as $o) {
            foreach ($o['items'] as $item) {
                if ($item['sku'] !== null) {
                    $skus[] = $item['sku'];
                }
            }
        }
        $costs = $this->productCosts->asOf($skus, $day);
        $fees = $ids === [] ? [] : $this->courierFees->forOrders($ids);

        $results = [];
        $rollup = new Rollup;
        foreach ($orders as $o) {
            $id = $o['id'];
            $converted = ! $dayMissingFx;
            $total = $convert($o['total'], $o['currency']);
            $cod = $convert($o['cod_amount'], $o['currency']);
            if ($total === null || $cod === null) {
                $converted = false;
            }
            $known = true;
            $lineCosts = [];
            foreach ($o['items'] as $i => $item) {
                $unit = $item['sku'] === null ? null : ($costs[$item['sku']] ?? null);
                $c = $unit === null ? null : $convert($unit['cost'] * $item['quantity'], $unit['currency']);
                if ($unit !== null && $c === null) {
                    $converted = false;
                }
                if ($c === null) {
                    $known = false;
                }
                $lineCosts[$i] = $c ?? 0;
            }
            $fee = null;
            if (isset($fees[$id])) {
                $fee = $convert($fees[$id]['fee'], $fees[$id]['currency'] ?? $o['currency']);
                if ($fee === null) {
                    $converted = false;
                }
            }

            $b = ProfitFormula::compute(new OrderFacts(
                status: $o['status'],
                paymentMethod: $o['payment_method'],
                total: $total ?? 0,
                codAmount: $cod ?? 0,
                productCost: array_sum($lineCosts),
                productCostKnown: $known,
                courierFee: $fee,
                messageCost: $allocation['message'][$id] ?? 0,
                adCost: $allocation['ad'][$id] ?? 0,
                converted: $converted,
            ), $settings);

            $s = $sources[$id] ?? null;
            $attribution = match ($s['kind'] ?? null) {
                'ad' => $s['ad_id'] !== null ? 'ad:'.$s['ad_id'] : null,
                'chat_link' => $s['chat_link_id'] !== null ? 'chat_link:'.$s['chat_link_id'] : null,
                'campaign_click', 'campaign_message' => $s['campaign_id'] !== null ? 'campaign:'.$s['campaign_id'] : null,
                default => null,
            };
            $results[] = [$o, $b, $attribution];

            $units = array_sum(array_map(fn (array $i): int => $i['quantity'], $o['items']));
            $rollup->add('all', 'all', null, $b, 1, $units);
            $rollup->add('source', $o['source'], null, $b, 1, $units);
            $rollup->add('governorate', $o['governorate'] ?? '-', null, $b, 1, $units);
            $rollup->add('courier', $o['courier'] ?? '-', null, $b, 1, $units);
            $rollup->add('agent', $o['owner_id'] ?? '-', null, $b, 1, $units);
            $rollup->add('campaign', $attribution ?? 'none', $attribution === null ? null : ($labels[$attribution] ?? null), $b, 1, $units);
            $this->addProducts($rollup, $o['items'], $lineCosts, $b);
        }
        $rollup->unallocated($allocation['unallocated']);

        $this->write($workspaceId, $day, $results, $rollup);

        Log::info('profit.day_computed', [
            'workspace_id' => $workspaceId, 'day' => $day, 'orders' => count($orders),
            'unallocated' => $allocation['unallocated'], 'ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return ['orders' => count($orders), 'unallocated' => $allocation['unallocated']];
    }

    /**
     * The order's parts shared out to its lines by the lines' totals (product cost is each line's own), so the product
     * rows add up to the order.
     *
     * @param  list<array{sku: string|null, title: string, quantity: int, total: int}>  $items
     * @param  array<int, int>  $lineCosts
     */
    private function addProducts(Rollup $rollup, array $items, array $lineCosts, ProfitBreakdown $b): void
    {
        if ($items === []) {
            return;
        }
        $weights = array_map(fn (array $i): int => max(0, $i['total']), $items);
        $parts = $b->parts();
        $shares = [];
        foreach ($parts as $name => $amount) {
            $shares[$name] = $name === 'product_cost' ? null : Split::weighted($amount, array_values($weights));
        }
        $sells = $b->outcome === 'delivered' || $b->outcome === 'open';
        $seen = [];
        foreach (array_values($items) as $i => $item) {
            $line = [];
            foreach ($parts as $name => $_) {
                $line[$name] = $name === 'product_cost' ? ($sells ? ($lineCosts[$i] ?? 0) : 0) : ($shares[$name][$i] ?? 0);
            }
            $key = $item['sku'] ?? '-';
            $first = ! isset($seen[$key]);
            $seen[$key] = true;
            $rollup->addParts('product', $key, $item['sku'] === null ? null : mb_substr($item['title'], 0, 255), $line, $b, $first ? 1 : 0, $item['quantity']);
        }
    }

    /** @param list<array{0: array<string, mixed>, 1: ProfitBreakdown, 2: string|null}> $results */
    private function write(string $workspaceId, string $day, array $results, Rollup $rollup): void
    {
        $now = now();
        $currency = $this->locale->get($workspaceId)['currency'];
        DB::transaction(function () use ($workspaceId, $day, $results, $rollup, $now, $currency): void {
            $ids = array_map(fn (array $r): string => (string) $r[0]['id'], $results);
            DB::delete('delete from profit_orders where workspace_id = ?::uuid and day = ?::date and not (order_id = any(?::uuid[]))', [$workspaceId, $day, '{'.implode(',', $ids).'}']);
            foreach (array_chunk($results, 1000) as $chunk) {
                DB::table('profit_orders')->upsert(array_map(fn (array $r): array => [
                    'order_id' => $r[0]['id'], 'workspace_id' => $workspaceId, 'day' => $day,
                    'status' => $r[0]['status'], 'outcome' => $r[1]->outcome, 'currency' => $currency,
                    ...$r[1]->parts(),
                    'profit' => $r[1]->profit(),
                    'missing' => json_encode($r[1]->missing, JSON_THROW_ON_ERROR),
                    'attribution' => $r[2],
                    'computed_at' => $now,
                ], $chunk), ['order_id'], ['day', 'status', 'outcome', 'currency', ...self::PARTS, 'profit', 'missing', 'attribution', 'computed_at']);
            }

            DB::delete('delete from profit_daily where workspace_id = ?::uuid and day = ?::date', [$workspaceId, $day]);
            foreach (array_chunk($rollup->rows(), 1000) as $chunk) {
                DB::table('profit_daily')->insert(array_map(fn (array $row): array => [
                    'workspace_id' => $workspaceId, 'day' => $day, ...$row, 'refreshed_at' => $now,
                ], $chunk));
            }
        });
    }
}
