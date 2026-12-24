<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Couriers\Domain\ScoreCard;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The courier scorecard (#203): for each courier in each governorate (and area), over the deliveries booked in a period,
 * the delivery rate and refusal rate (of the finished ones: delivered, or returned without delivery), the average days
 * from booking to delivery, attempts, and the delay between delivery and the courier settling the cash. Also what
 * Analytics reads (this class is the module's reader). Runs inside the workspace, one grouped query on
 * couriers_shipments (workspace_id, created_at), and one for the money.
 *
 * Days are the shop's own (its time zone). Money is in its settlement's currency: `cod_collected` and `fees` are what was
 * settled in the shop's currency, and `other_currencies` lists the rest, each apart. Two currencies are never added.
 */
final class CourierScorecard
{
    public function __construct(private readonly TenantContext $tenant, private readonly WorkspaceLocale $locale) {}

    /**
     * @param  'courier'|'governorate'|'area'  $group
     * @return list<array{provider: string, governorate: string|null, area: string|null, shipments: int, in_transit: int, delivered: int, refused: int, delivery_rate: float|null, refusal_rate: float|null, avg_days_to_deliver: float|null, avg_attempts: float|null, avg_settlement_days: float|null, currency: string, cod_collected: int, fees: int, other_currencies: list<array{currency: string, cod_collected: int, fees: int}>, score: float|null}>
     */
    public function rows(DateTimeInterface $from, DateTimeInterface $to, ?string $governorate = null, string $group = 'governorate', ?string $provider = null): array
    {
        $by = match ($group) {
            'courier' => ['provider'],
            'governorate' => ['provider', 'governorate'],
            default => ['provider', 'governorate', 'area'],
        };
        $select = implode(', ', $by);
        $ws = $this->tenant->require();
        ['timezone' => $tz, 'currency' => $currency] = $this->locale->get($ws);
        $bindings = [$ws, $from, $to];
        $where = '';
        if ($governorate !== null) {
            $where .= ' and governorate = ?';
            $bindings[] = $governorate;
        }
        if ($provider !== null) {
            $where .= ' and provider = ?';
            $bindings[] = $provider;
        }
        $rows = DB::select(<<<SQL
            select {$select},
                count(*) as shipments,
                count(*) filter (where status is distinct from 'delivered' and status is distinct from 'returned') as in_transit,
                count(*) filter (where delivered_at is not null) as delivered,
                count(*) filter (where status = 'returned' and delivered_at is null) as refused,
                avg(extract(epoch from delivered_at - created_at) / 86400.0) filter (where delivered_at is not null) as avg_days,
                avg(attempts) filter (where status in ('delivered', 'returned')) as avg_attempts,
                avg(settled_at - (delivered_at at time zone ?)::date) filter (where settled_at is not null and delivered_at is not null) as settlement_days
            from couriers_shipments
            where workspace_id = ? and kind = 'delivery' and booking_state = 'booked' and created_at >= ? and created_at < ? {$where}
            group by {$select}
            order by {$select}
            limit 2000
            SQL, [$tz, ...$bindings]);
        $money = $this->money($select, $by, $where, $bindings);

        return array_values(array_map(function (object $r) use ($by, $money, $currency): array {
            $row = get_object_vars($r);
            $amounts = $money[self::key($row, $by)] ?? [];
            $delivered = (int) $row['delivered'];
            $refused = (int) $row['refused'];
            $finished = $delivered + $refused;
            $rate = ScoreCard::rate($delivered, $finished);
            $days = $row['avg_days'] === null ? null : round((float) $row['avg_days'], 2);
            $settle = $row['settlement_days'] === null ? null : round((float) $row['settlement_days'], 2);

            return [
                'provider' => (string) $row['provider'],
                'governorate' => in_array('governorate', $by, true) && $row['governorate'] !== null ? (string) $row['governorate'] : null,
                'area' => in_array('area', $by, true) && $row['area'] !== null ? (string) $row['area'] : null,
                'shipments' => (int) $row['shipments'],
                'in_transit' => (int) $row['in_transit'],
                'delivered' => $delivered,
                'refused' => $refused,
                'delivery_rate' => $rate,
                'refusal_rate' => ScoreCard::rate($refused, $finished),
                'avg_days_to_deliver' => $days,
                'avg_attempts' => $row['avg_attempts'] === null ? null : round((float) $row['avg_attempts'], 2),
                'avg_settlement_days' => $settle,
                'currency' => $currency,
                'cod_collected' => $amounts[$currency]['cod_collected'] ?? 0,
                'fees' => $amounts[$currency]['fees'] ?? 0,
                'other_currencies' => array_values(array_diff_key($amounts, [$currency => true])),
                'score' => $rate === null ? null : ScoreCard::score($rate, $days, $settle),
            ];
        }, $rows));
    }

    /**
     * What the couriers settled, per group and currency (a shipment's amounts are its settlement's).
     *
     * @param  list<string>  $by
     * @param  list<mixed>  $bindings
     * @return array<string, array<string, array{currency: string, cod_collected: int, fees: int}>>
     */
    private function money(string $select, array $by, string $where, array $bindings): array
    {
        $out = [];
        foreach (DB::select(<<<SQL
            select {$select}, currency, sum(cod_collected) as cod_collected, sum(fees) as fees
            from (
                select s.provider, s.governorate, s.area, upper(trim(st.currency)) as currency, coalesce(s.cod_collected, 0) as cod_collected, coalesce(s.fees, 0) as fees
                from couriers_shipments s join couriers_settlements st on st.id = s.settlement_id
                where s.workspace_id = ? and s.kind = 'delivery' and s.booking_state = 'booked' and s.created_at >= ? and s.created_at < ?
            ) s
            where true {$where}
            group by {$select}, currency
            order by currency
            SQL, $bindings) as $r) {
            $row = get_object_vars($r);
            $out[self::key($row, $by)][(string) $row['currency']] = ['currency' => (string) $row['currency'], 'cod_collected' => (int) $row['cod_collected'], 'fees' => (int) $row['fees']];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $by
     */
    private static function key(array $row, array $by): string
    {
        return (string) json_encode(array_map(fn (string $c): mixed => $row[$c] ?? null, $by));
    }

    /**
     * Per courier, its finished deliveries and rates at three levels for one place: the area, the governorate, and
     * everywhere (#204's input). One query.
     *
     * @return array<string, array<'area'|'governorate'|'overall', array{finished: int, delivered: int, refused: int, avg_days: float|null, settlement_days: float|null}>>
     */
    public function forPlace(?string $governorate, ?string $area, DateTimeInterface $since): array
    {
        $levels = ['overall' => 'true', 'governorate' => 'gov', 'area' => 'gov and ar'];
        $parts = [];
        foreach ($levels as $name => $cond) {
            $parts[] = "count(*) filter (where fin and {$cond}) as {$name}_n";
            $parts[] = "count(*) filter (where dlv and {$cond}) as {$name}_d";
            $parts[] = "count(*) filter (where fin and not dlv and {$cond}) as {$name}_r";
            $parts[] = "avg(days) filter (where dlv and {$cond}) as {$name}_days";
            $parts[] = "avg(settle) filter (where settle is not null and {$cond}) as {$name}_settle";
        }
        $columns = implode(",\n", $parts);
        $rows = DB::select(<<<SQL
            select provider, {$columns}
            from (
                select provider,
                    (delivered_at is not null or status = 'returned') as fin,
                    delivered_at is not null as dlv,
                    coalesce(governorate = ?, false) as gov,
                    coalesce(lower(trim(area)) = lower(trim(?)), false) as ar,
                    extract(epoch from delivered_at - created_at) / 86400.0 as days,
                    settled_at - (delivered_at at time zone ?)::date as settle
                from couriers_shipments
                where workspace_id = ? and kind = 'delivery' and booking_state = 'booked' and created_at >= ?
            ) s
            group by provider
            SQL, [$governorate, $area, $this->locale->timezone($ws = $this->tenant->require()), $ws, $since]);

        $out = [];
        foreach ($rows as $r) {
            $row = get_object_vars($r);
            foreach (array_keys($levels) as $name) {
                $out[(string) $row['provider']][$name] = [
                    'finished' => (int) $row["{$name}_n"],
                    'delivered' => (int) $row["{$name}_d"],
                    'refused' => (int) $row["{$name}_r"],
                    'avg_days' => $row["{$name}_days"] === null ? null : round((float) $row["{$name}_days"], 2),
                    'settlement_days' => $row["{$name}_settle"] === null ? null : round((float) $row["{$name}_settle"], 2),
                ];
            }
        }

        return $out;
    }
}
