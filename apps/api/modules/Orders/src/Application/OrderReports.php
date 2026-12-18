<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Order numbers for the reports (#140, #141, #143), for cash-on-delivery orders, inside the active workspace. Like
 * OrderStats, an order counts by where it is now (its status follows the store):
 *  - confirmed: confirmed or beyond; shipped: shipped, delivered or refused; refused: refused at the door (`returned`);
 *  - contacted: past `new`, except an order cancelled before anyone wrote to the customer (no move to `confirming` and
 *    never confirmed).
 * Amounts are the orders' totals in the minor unit, for orders in the given currency only.
 */
final class OrderReports
{
    private const string CONFIRMED = "status in ('confirmed', 'ready_to_ship', 'shipped', 'delivered', 'returned')";

    private const string CONTACTED = "status <> 'new' and (status <> 'cancelled' or confirmed_at is not null or exists ("
        ."select 1 from orders_events e where e.order_id = o.id and e.type = 'status_changed' and e.data->>'to' = 'confirming'))";

    /**
     * Several periods in one scan of the widest one.
     *
     * @param  array<string, array{0: DateTimeInterface, 1: DateTimeInterface}>  $periods  key => [from, to) in UTC
     * @return array<string, array{orders: array<string, int>, revenue: array{confirmed_minor: int, delivered_minor: int}}>
     */
    public function periods(array $periods, string $currency, ?string $source = null): array
    {
        if ($periods === []) {
            return [];
        }
        $columns = [];
        $bindings = [];
        $min = null;
        $max = null;
        $i = 0;
        foreach ($periods as [$from, $to]) {
            $in = 'placed_at >= ?::timestamptz and placed_at < ?::timestamptz';
            foreach ([
                'placed' => 'true',
                'open' => "status in ('new', 'confirming', 'awaiting_deposit')",
                'confirmed' => self::CONFIRMED,
                'cancelled' => "status = 'cancelled'",
                'shipped' => "status in ('shipped', 'delivered', 'returned')",
                'delivered' => "status = 'delivered'",
                'refused' => "status = 'returned'",
            ] as $name => $where) {
                $columns[] = "count(*) filter (where {$in} and {$where}) as p{$i}_{$name}";
                array_push($bindings, $from->format(DATE_ATOM), $to->format(DATE_ATOM));
            }
            $columns[] = "coalesce(sum(total) filter (where {$in} and currency = ? and ".self::CONFIRMED."), 0) as p{$i}_confirmed_minor";
            array_push($bindings, $from->format(DATE_ATOM), $to->format(DATE_ATOM), $currency);
            $columns[] = "coalesce(sum(total) filter (where {$in} and currency = ? and status = 'delivered'), 0) as p{$i}_delivered_minor";
            array_push($bindings, $from->format(DATE_ATOM), $to->format(DATE_ATOM), $currency);
            $min = $min === null || $from < $min ? $from : $min;
            $max = $max === null || $to > $max ? $to : $max;
            $i++;
        }
        $sql = 'select '.implode(', ', $columns)." from orders_orders where payment_method = 'cod' and placed_at >= ?::timestamptz and placed_at < ?::timestamptz";
        array_push($bindings, $min?->format(DATE_ATOM), $max?->format(DATE_ATOM));
        if ($source !== null) {
            $sql .= ' and source = ?';
            $bindings[] = $source;
        }
        $row = (array) (DB::selectOne($sql, $bindings) ?? []);

        $out = [];
        $i = 0;
        foreach (array_keys($periods) as $key) {
            $orders = [];
            foreach (['placed', 'open', 'confirmed', 'cancelled', 'shipped', 'delivered', 'refused'] as $name) {
                $orders[$name] = (int) ($row["p{$i}_{$name}"] ?? 0);
            }
            $out[$key] = ['orders' => $orders, 'revenue' => [
                'confirmed_minor' => (int) ($row["p{$i}_confirmed_minor"] ?? 0),
                'delivered_minor' => (int) ($row["p{$i}_delivered_minor"] ?? 0),
            ]];
            $i++;
        }

        return $out;
    }

    /**
     * The funnel (#141) for orders placed in [from, to), with the totals and, when `$by` is given, a row per source,
     * governorate, courier, owner (agent), branch (#291) or workspace (the organization report, #372: in a read-only
     * context across several workspaces). One query (grouping sets).
     *
     * @param  'source'|'governorate'|'courier'|'agent'|'branch'|'workspace'|null  $by
     * @return array{stages: array<string, int>, groups: list<array{key: string|null, stages: array<string, int>}>}
     */
    public function funnel(DateTimeInterface $from, DateTimeInterface $to, ?string $by): array
    {
        $group = match ($by) {
            'source' => 'source',
            'governorate' => "address->>'governorate'",
            'courier' => 'courier',
            'agent' => 'owner_id::text',
            'branch' => 'branch_id::text',
            'workspace' => 'workspace_id::text',
            default => null,
        };
        $select = <<<'SQL'
            count(*) as placed,
            count(*) filter (where %s) as contacted,
            count(*) filter (where %s) as confirmed,
            count(*) filter (where status in ('shipped', 'delivered', 'returned')) as shipped,
            count(*) filter (where status = 'delivered') as delivered,
            count(*) filter (where status = 'returned') as refused,
            count(*) filter (where status = 'cancelled') as cancelled
            SQL;
        $select = sprintf($select, self::CONTACTED, self::CONFIRMED);
        $where = " from orders_orders o where payment_method = 'cod' and placed_at >= ?::timestamptz and placed_at < ?::timestamptz";
        $range = [$from->format(DATE_ATOM), $to->format(DATE_ATOM)];
        $stages = function (object $row): array {
            $r = get_object_vars($row);
            $out = [];
            foreach (['placed', 'contacted', 'confirmed', 'shipped', 'delivered', 'refused', 'cancelled'] as $k) {
                $out[$k] = is_numeric($r[$k] ?? null) ? (int) $r[$k] : 0;
            }

            return $out;
        };

        if ($group === null) {
            $row = DB::selectOne('select '.$select.$where, $range);

            return ['stages' => $row === null ? array_fill_keys(['placed', 'contacted', 'confirmed', 'shipped', 'delivered', 'refused', 'cancelled'], 0) : $stages($row), 'groups' => []];
        }

        $rows = DB::select("select grouping({$group}) as total, {$group} as g, ".$select.$where." group by grouping sets (({$group}), ()) order by 1 desc, count(*) desc", $range);
        $totals = array_fill_keys(['placed', 'contacted', 'confirmed', 'shipped', 'delivered', 'refused', 'cancelled'], 0);
        $groups = [];
        foreach ($rows as $r) {
            if ((int) $r->total === 1) {
                $totals = $stages($r);
            } else {
                $groups[] = ['key' => $r->g === null ? null : (string) $r->g, 'stages' => $stages($r)];
            }
        }

        return ['stages' => $totals, 'groups' => $groups];
    }

    /**
     * Orders each person moved to confirmed in [from, to) (the last move per order and person), and their totals in the
     * given currency (#143).
     *
     * @return array<string, array{confirmations: int, revenue_minor: int}> user id => numbers
     */
    public function confirmationsByActor(DateTimeInterface $from, DateTimeInterface $to, string $currency): array
    {
        $rows = DB::select(<<<'SQL'
            select x.actor_id, count(*) as n, coalesce(sum(o.total) filter (where o.currency = ?), 0) as revenue
            from (
                select distinct e.order_id, e.actor_id from orders_events e
                where e.type = 'status_changed' and e.data->>'to' = 'confirmed' and e.actor_id is not null
                  and e.created_at >= ?::timestamptz and e.created_at < ?::timestamptz
            ) x join orders_orders o on o.id = x.order_id
            group by x.actor_id
            SQL, [$currency, $from->format(DATE_ATOM), $to->format(DATE_ATOM)]);

        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->actor_id] = ['confirmations' => (int) $r->n, 'revenue_minor' => (int) $r->revenue];
        }

        return $out;
    }

    /**
     * Orders delivered between two instants, credited to the person who confirmed them (the latest confirmation by a
     * person; automatic confirmations credit nobody): actor id => delivered orders and their total in the workspace's
     * currency (Team's targets and commission, #279).
     *
     * @return array<string, array{delivered: int, delivered_minor: int}>
     */
    public function deliveriesByConfirmer(DateTimeInterface $from, DateTimeInterface $to, string $currency): array
    {
        $rows = DB::select(<<<'SQL'
            select c.actor_id, count(*) as n, coalesce(sum(o.total) filter (where o.currency = ?), 0) as value
            from orders_orders o
            join lateral (
                select e.actor_id from orders_events e
                where e.order_id = o.id and e.type = 'status_changed' and e.data->>'to' = 'confirmed'
                order by e.created_at desc, e.id desc limit 1
            ) c on c.actor_id is not null
            where o.status = 'delivered' and o.delivered_at >= ?::timestamptz and o.delivered_at < ?::timestamptz
            group by c.actor_id
            SQL, [$currency, $from->format(DATE_ATOM), $to->format(DATE_ATOM)]);

        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->actor_id] = ['delivered' => (int) $r->n, 'delivered_minor' => (int) $r->value];
        }

        return $out;
    }
}
