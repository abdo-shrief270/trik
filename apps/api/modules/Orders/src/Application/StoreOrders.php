<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Domain\BoardStage;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Infrastructure\Models\Order;

/**
 * One store's own orders, as its pages inside the store show them (StorePages): the day's numbers with the same queries
 * as the reports (OrderStats, ConfirmationStats) and the board (its `stage`), the board's "needs a call" list, and where given
 * orders stand. Everything takes the store's OrderScope; nothing here can see another store's order.
 */
final class StoreOrders
{
    public function __construct(private readonly OrderStats $stats, private readonly ConfirmationStats $confirmations) {}

    /**
     * Cash-on-delivery orders placed in [from, to), and what waits for a call now (whenever it was placed, as the board).
     *
     * @return array{cod_orders: int, confirmed: int, confirmed_without_agent: int, needs_call: int, oldest_needs_call_at: string|null, cancelled_before_shipping: int, cancelled_minor: int}
     */
    public function numbers(DateTimeInterface $from, DateTimeInterface $to, string $currency, OrderScope $scope): array
    {
        $day = $this->stats->period($from, $to, $scope);
        [$only, $bindings] = $scope->sql();
        $calls = DB::selectOne("select count(*) as n, min(needs_call_at) as oldest from orders_orders where stage = ? and {$only}", [BoardStage::NeedsCall->value, ...$bindings]);
        $cancelled = DB::selectOne("select coalesce(sum(total), 0) as total from orders_orders where payment_method = 'cod' and status = 'cancelled'"
            ." and placed_at >= ? and placed_at < ? and currency = ? and {$only}", [$from->format(DATE_ATOM), $to->format(DATE_ATOM), $currency, ...$bindings]);
        $confirmed = (int) $day['confirmed'];
        $oldest = $calls->oldest ?? null;

        return [
            'cod_orders' => (int) $day['placed'],
            'confirmed' => $confirmed,
            // an order the customer confirmed and somebody cancelled since is still in the channel's count
            'confirmed_without_agent' => min($confirmed, $this->confirmations->byChannel($from, $to, $scope)['whatsapp'] ?? 0),
            'needs_call' => (int) ($calls->n ?? 0),
            'oldest_needs_call_at' => $oldest === null ? null : (new \DateTimeImmutable((string) $oldest))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM),
            'cancelled_before_shipping' => (int) $day['cancelled'],
            'cancelled_minor' => (int) ($cancelled->total ?? 0),
        ];
    }

    /**
     * The first orders of the board's "needs a call" column, in its order (the oldest order first).
     *
     * @return list<array{order_id: string, external_id: string, number: string, customer_name: string|null, total: int, currency: string, reason: string|null}>
     */
    public function needsCall(OrderScope $scope, int $limit = 5): array
    {
        return array_values($this->query($scope)->where('stage', BoardStage::NeedsCall->value)->orderBy('placed_at')->orderBy('id')->limit($limit)->get()
            ->map(fn (Order $o): array => [
                'order_id' => $o->id, 'external_id' => (string) $o->external_id, 'number' => $o->number, 'customer_name' => $o->customer_name,
                'total' => $o->total, 'currency' => $o->currency, 'reason' => $o->needs_call_reason,
            ])->all());
    }

    public function lastPlacedAt(OrderScope $scope): ?string
    {
        /** @var Order|null $o */
        $o = $this->query($scope)->orderByDesc('placed_at')->first(['id', 'placed_at']);

        return $o?->placed_at->toIso8601String();
    }

    /**
     * How many of these orders are the store's.
     *
     * @param  list<string>  $orderIds
     */
    public function countOf(array $orderIds, OrderScope $scope): int
    {
        return $orderIds === [] ? 0 : $this->query($scope)->whereIn('id', $orderIds)->count();
    }

    /** The store's order with this external id (Orders' own form of it), or null: another store's order is not there. */
    public function find(string $externalId, OrderScope $scope): ?OrderSnapshot
    {
        $o = $this->query($scope)->where('external_id', $externalId)->first();

        return $o === null ? null : OrderReader::snapshotOf($o);
    }

    /**
     * Where these orders stand, by external id; the ones the store doesn't have are left out. Three queries, however many.
     *
     * @param  list<string>  $externalIds  Orders' own form of them
     * @return array<string, array{order: OrderSnapshot, stage: string, conversation_id: string|null, needs_call_at: DateTimeInterface|null, address_score: int|null, move: array{to: string, channel: string|null, by_customer: bool, at: string}|null, asked_at: string|null, history: array{accepted: int, finished: int}}>
     */
    public function standing(array $externalIds, OrderScope $scope): array
    {
        if ($externalIds === []) {
            return [];
        }
        $orders = $this->query($scope)->whereIn('external_id', $externalIds)->get();
        $ids = $orders->map(fn (Order $o): string => $o->id)->all();
        $moves = $this->lastMoves($ids);
        $history = $this->history(array_values(array_unique($orders->map(fn (Order $o): string => $o->customer_phone)->all())), $scope);

        $out = [];
        foreach ($orders as $o) {
            $stage = BoardStage::of($o->status, $o->needs_call_at !== null);
            $move = $stage === BoardStage::Cancelled ? ($moves[$o->id]['cancelled'] ?? null) : ($moves[$o->id]['confirmed'] ?? null);
            $out[(string) $o->external_id] = [
                'order' => OrderReader::snapshotOf($o),
                'stage' => $stage->value,
                'conversation_id' => $o->conversation_id,
                'needs_call_at' => $o->needs_call_at,
                'address_score' => $o->address_confidence,
                'move' => $move,
                'asked_at' => $moves[$o->id]['asked']['at'] ?? null,
                'history' => $history[$o->customer_phone] ?? ['accepted' => 0, 'finished' => 0],
            ];
        }

        return $out;
    }

    /**
     * Each order's last move to confirmed and to cancelled, and the last time it was asked on WhatsApp.
     *
     * @param  array<int, string>  $orderIds
     * @return array<string, array<string, array{to: string, channel: string|null, by_customer: bool, at: string}>>
     */
    private function lastMoves(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($orderIds), '?'));
        $rows = DB::select(<<<SQL
            select distinct on (order_id, kind) order_id, kind, coalesce(data->>'channel', case when data->>'by' is not null then 'store' end) as channel, data->>'reason_code' as code, data->>'reason' as reason, created_at
              from (select e.*, case when type = 'status_changed' then data->>'to' else 'asked' end as kind from orders_events e
                     where e.order_id in ({$marks})
                       and ((type = 'status_changed' and data->>'to' in ('confirmed', 'cancelled')) or type in ('confirmation_sent', 'confirmation_reminder', 'confirmation_reask'))) x
             order by order_id, kind, created_at desc
            SQL, array_values($orderIds));

        $out = [];
        foreach ($rows as $row) {
            $r = get_object_vars($row);
            $out[(string) $r['order_id']][(string) $r['kind']] = [
                'to' => (string) $r['kind'], 'channel' => $r['channel'] === null ? null : (string) $r['channel'],
                'by_customer' => in_array(CancelReason::CustomerCancelled->value, [$r['code'], $r['reason']], true),
                'at' => (string) $r['created_at'],
            ];
        }

        return $out;
    }

    /**
     * What these customers did at the door with this store's earlier orders.
     *
     * @param  list<string>  $phones
     * @return array<string, array{accepted: int, finished: int}>
     */
    private function history(array $phones, OrderScope $scope): array
    {
        if ($phones === []) {
            return [];
        }
        [$only, $bindings] = $scope->sql();
        $marks = implode(',', array_fill(0, count($phones), '?'));
        $out = [];
        foreach (DB::select("select customer_phone, count(*) filter (where status = 'delivered') as accepted, count(*) as finished from orders_orders"
            ." where customer_phone in ({$marks}) and status in ('delivered', 'returned') and {$only} group by customer_phone", [...$phones, ...$bindings]) as $row) {
            $r = get_object_vars($row);
            $out[(string) $r['customer_phone']] = ['accepted' => (int) $r['accepted'], 'finished' => (int) $r['finished']];
        }

        return $out;
    }

    /** @return Builder<Order> */
    private function query(OrderScope $scope): Builder
    {
        [$only, $bindings] = $scope->sql();

        return Order::query()->whereRaw($only, $bindings);
    }
}
