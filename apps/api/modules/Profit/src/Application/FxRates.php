<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use Illuminate\Support\Facades\DB;

/**
 * The seller's exchange rates into the workspace's currency (#222), each from a day on: ad spend in USD, a supplier's
 * cost in another currency and WhatsApp's costs (USD) are converted with the rate in effect on their day.
 * Without a stored USD rate, an EGP workspace's message costs use Trik's estimate (MESSAGE_COSTS_EGP_PER_USD) and the
 * order is marked `fx_rate` missing.
 */
final class FxRates
{
    public function __construct(private readonly Recompute $recompute) {}

    /** @return list<array{currency: string, effective_from: string, rate: string, rate_micros: int}> */
    public function list(): array
    {
        return array_values(array_map(fn (\stdClass $r): array => self::present($r), DB::select(
            'select currency, effective_from, rate_micros from profit_fx_rates order by currency, effective_from desc limit 1000',
        )));
    }

    /** @return array{currency: string, effective_from: string, rate: string, rate_micros: int} */
    public function set(string $workspaceId, string $currency, string $from, int $rateMicros, ?string $userId): array
    {
        DB::table('profit_fx_rates')->upsert(
            [['workspace_id' => $workspaceId, 'currency' => $currency, 'effective_from' => $from, 'rate_micros' => $rateMicros, 'created_by' => $userId, 'created_at' => now()]],
            ['workspace_id', 'currency', 'effective_from'],
            ['rate_micros', 'created_by', 'created_at'],
        );
        $this->reconvert($currency, $from);
        $this->recompute->since($workspaceId, $from);

        return ['currency' => $currency, 'effective_from' => $from, 'rate' => self::decimal($rateMicros), 'rate_micros' => $rateMicros];
    }

    public function delete(string $workspaceId, string $currency, string $from): bool
    {
        $deleted = DB::table('profit_fx_rates')->where('currency', $currency)->where('effective_from', $from)->delete() > 0;
        if ($deleted) {
            $this->reconvert($currency, $from);
            $this->recompute->since($workspaceId, $from);
        }

        return $deleted;
    }

    /**
     * A lookup for one computation: rate(currency, day) in micros, or null when none is stored in effect on that day.
     * Loads the workspace's rates once.
     *
     * @return \Closure(string, string): ?int
     */
    public function lookup(): \Closure
    {
        $rates = [];
        foreach (DB::select('select currency, effective_from, rate_micros from profit_fx_rates order by currency, effective_from desc') as $r) {
            $rates[trim((string) $r->currency)][] = [(string) $r->effective_from, (int) $r->rate_micros];
        }

        return function (string $currency, string $day) use ($rates): ?int {
            foreach ($rates[$currency] ?? [] as [$from, $micros]) {
                if ($from <= $day) {
                    return $micros;
                }
            }

            return null;
        };
    }

    /** The currency's spend rows from that day on, converted again with the rates now stored. */
    private function reconvert(string $currency, string $from): void
    {
        DB::update(
            'update profit_ad_spend s set spend_converted = null, updated_at = now() where s.currency = ? and s.day >= ?::date',
            [$currency, $from],
        );
        app(AdSpend::class)->convertPending();
    }

    public static function decimal(int $micros): string
    {
        return rtrim(rtrim(sprintf('%d.%06d', intdiv($micros, 1_000_000), $micros % 1_000_000), '0'), '.');
    }

    /** @return array{currency: string, effective_from: string, rate: string, rate_micros: int} */
    private static function present(\stdClass $r): array
    {
        return ['currency' => trim((string) $r->currency), 'effective_from' => substr((string) $r->effective_from, 0, 10), 'rate' => self::decimal((int) $r->rate_micros), 'rate_micros' => (int) $r->rate_micros];
    }
}
