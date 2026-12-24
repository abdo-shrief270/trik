<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Domain\CancelReason;
use stdClass;

/**
 * The confirmation report's numbers (#142), for cash-on-delivery orders placed in a period, inside the active
 * workspace: how fast orders are confirmed, by whom (the customer on WhatsApp, or an agent), and why the rest were
 * cancelled. Counts and durations only.
 */
final class ConfirmationStats
{
    public function __construct(private readonly OrderStats $orders) {}

    /**
     * @param  string  $timezone  for the daily series
     * @return array<string, mixed>
     */
    public function report(DateTimeInterface $from, DateTimeInterface $to, string $timezone): array
    {
        $range = [$from->format(DATE_ATOM), $to->format(DATE_ATOM)];
        $totals = $this->orders->period($from, $to);

        $speed = DB::selectOne(<<<'SQL'
            select percentile_cont(0.9) within group (order by extract(epoch from confirmed_at - placed_at) / 60) as p90,
                   count(*) filter (where confirmed_at - placed_at <= interval '1 hour') as within_hour,
                   count(*) as timed
            from orders_orders
            where payment_method = 'cod' and placed_at >= ? and placed_at < ? and confirmed_at is not null and confirmed_at >= placed_at
            SQL, $range);

        $channels = $this->byChannel($from, $to);

        // why cancelled: the last cancellation per order (older ones have no code: "unspecified")
        $reasons = DB::select(<<<'SQL'
            select reason, count(*) as n from (
                select distinct on (e.order_id)
                       coalesce(e.data->>'reason_code', case when e.data->>'reason' = 'customer_cancelled' then 'customer_cancelled' end, 'unspecified') as reason
                from orders_events e join orders_orders o on o.id = e.order_id
                where e.type = 'status_changed' and e.data->>'to' = 'cancelled' and o.status = 'cancelled'
                  and o.payment_method = 'cod' and o.placed_at >= ? and o.placed_at < ?
                order by e.order_id, e.created_at desc
            ) x group by reason order by count(*) desc
            SQL, $range);

        $known = [...CancelReason::values(), 'unspecified'];
        $decided = $totals['confirmed'] + $totals['cancelled'];
        $timed = (int) ($speed->timed ?? 0);

        return [
            'totals' => ['placed' => $totals['placed'], 'confirmed' => $totals['confirmed'], 'cancelled' => $totals['cancelled'], 'open' => $totals['open']],
            'confirmation_rate' => $decided > 0 ? round($totals['confirmed'] / $decided, 4) : null,
            'cancellation_rate' => $decided > 0 ? round($totals['cancelled'] / $decided, 4) : null,
            'time_to_confirm' => [
                'median_minutes' => $totals['median_confirm_minutes'],
                'p90_minutes' => isset($speed->p90) ? round((float) $speed->p90, 1) : null,
                'within_hour_share' => $timed > 0 ? round(((int) $speed->within_hour) / $timed, 4) : null,
            ],
            'by_channel' => (object) $channels, // {} without any, never []
            'cancellation_reasons' => array_values(array_map(fn (stdClass $r): array => [
                'code' => in_array($r->reason, $known, true) ? (string) $r->reason : 'other', 'count' => (int) $r->n,
            ], $reasons)),
            'daily' => array_map(fn (array $d): array => [
                'date' => $d['date'], 'placed' => $d['placed'], 'confirmed' => $d['confirmed'], 'cancelled' => $d['cancelled'], 'median_minutes' => $d['median_confirm_minutes'],
            ], $this->orders->series($from, $to, $timezone)),
        ];
    }

    /**
     * Who confirmed: the last move to confirmed per order. `whatsapp` is the customer, without a person.
     *
     * @param  OrderScope|null  $scope  one store's orders only
     * @return array<string, int> channel => orders
     */
    public function byChannel(DateTimeInterface $from, DateTimeInterface $to, ?OrderScope $scope = null): array
    {
        [$only, $bindings] = $scope?->sql('o') ?? ['true', []];
        $rows = DB::select(<<<SQL
            select channel, count(*) as n from (
                select distinct on (e.order_id) coalesce(e.data->>'channel', 'agent') as channel
                from orders_events e join orders_orders o on o.id = e.order_id
                where e.type = 'status_changed' and e.data->>'to' = 'confirmed'
                  and o.payment_method = 'cod' and o.placed_at >= ? and o.placed_at < ? and {$only}
                order by e.order_id, e.created_at desc
            ) x group by channel
            SQL, [$from->format(DATE_ATOM), $to->format(DATE_ATOM), ...$bindings]);

        return collect($rows)->mapWithKeys(fn (stdClass $r): array => [(string) $r->channel => (int) $r->n])->all();
    }
}
