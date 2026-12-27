<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Database\Kept;
use App\Support\Events\EventPublisher;
use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Application\Events\OrderChangeDecided;
use Modules\Orders\Domain\ChangeRequestStatus;
use Modules\Orders\Infrastructure\Models\OrderChangeRequest;
use Modules\Orders\Infrastructure\Models\OrderItem;

/**
 * Customers' requests to change an order over WhatsApp (#111): the customer picks what to change (items, address,
 * something else) on the confirmation flow's menu, writes what they want, and a person approves it, applying the new
 * items in one call, or rejects it. Address changes go through the address capture instead (#108) and need no approval.
 * All methods run inside the order's workspace.
 */
final class OrderChangeRequests
{
    public const KINDS = ['items', 'address', 'other'];

    public function __construct(private readonly ManageOrder $manage, private readonly EventPublisher $events, private readonly Realtime $realtime) {}

    /**
     * The customer chose what to change (the Confirmation module, inside its transaction). One open request per order:
     * an open one is reused, with the new kind while we still wait for their words.
     */
    public function openFromCustomer(string $orderId, string $kind, string $contactPhone, ?string $runId, ?string $numberId): OrderChangeRequest
    {
        $open = OrderChangeRequest::query()->where('order_id', $orderId)->whereIn('status', [ChangeRequestStatus::Collecting, ChangeRequestStatus::Pending])->lockForUpdate()->first();
        if ($open !== null) {
            if ($open->status === ChangeRequestStatus::Collecting && $open->kind !== $kind) {
                $open->fill(['kind' => $kind])->save();
            }

            return $open;
        }

        $request = OrderChangeRequest::query()->create([
            'order_id' => $orderId,
            'kind' => $kind,
            'status' => ChangeRequestStatus::Collecting,
            'source' => 'customer',
            'contact_phone' => $contactPhone,
            'run_id' => $runId,
            'number_id' => $numberId,
        ]);
        OrderTimeline::add($orderId, 'change_requested', null, ['kind' => $kind, 'request_id' => $request->id]);
        $this->changed($request);

        return $request;
    }

    /**
     * The requests waiting for these customers' words, newest per phone (set-based: one query for a webhook batch).
     *
     * @param  list<string>  $phones
     * @return array<string, string> phone => request id
     */
    public static function collectingFor(array $phones): array
    {
        if ($phones === []) {
            return [];
        }

        /** @var array<string, string> */
        return array_column(Kept::select("select id, contact_phone from orders_change_requests where workspace_id = ? and status = 'collecting' and contact_phone = any(?::text[]) order by created_at",
            [app(TenantContext::class)->require(), Kept::array(array_unique($phones))]), 'id', 'contact_phone');
    }

    /**
     * The customer wrote what they want: the request goes to a person. Null when it is no longer collecting, the
     * message was already read, or it came from another number.
     */
    public function recordCustomerText(string $requestId, string $text, string $messageId, string $fromPhone): ?OrderChangeRequest
    {
        /** @var OrderChangeRequest|null $request */
        $request = OrderChangeRequest::query()->lockForUpdate()->find($requestId);
        if ($request === null || $request->status !== ChangeRequestStatus::Collecting || $request->last_inbound_message_id === $messageId || $request->contact_phone !== $fromPhone) {
            return null;
        }

        $request->fill([
            'status' => ChangeRequestStatus::Pending,
            'customer_text' => mb_substr(trim($text), 0, 2000),
            'last_inbound_message_id' => $messageId,
        ])->save();
        OrderTimeline::add($request->order_id, 'change_request_details', null, ['request_id' => $request->id, 'kind' => $request->kind]);
        $this->changed($request);

        return $request;
    }

    /** @return list<OrderChangeRequest> newest first */
    public function forOrder(string $orderId): array
    {
        return array_values(OrderChangeRequest::query()->where('order_id', $orderId)->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()->all());
    }

    /**
     * The open request of each order (the order card).
     *
     * @param  list<string>  $orderIds
     * @return array<string, OrderChangeRequest>
     */
    public function openFor(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        return OrderChangeRequest::query()->whereIn('order_id', $orderIds)
            ->whereIn('status', [ChangeRequestStatus::Collecting, ChangeRequestStatus::Pending])
            ->get()->keyBy('order_id')->all();
    }

    /**
     * A person approves: the new items (given here, or the request's proposal) replace the order's, totals are
     * computed again, and the customer hears about it (OrderChangeDecided, when `$notify`).
     *
     * @param  list<OrderItemInput>|null  $items
     */
    public function approve(string $orderId, string $requestId, ?array $items, ?int $shipping, ?int $discount, bool $notify, ?string $actorId): OrderChangeRequest
    {
        $request = DB::transaction(function () use ($orderId, $requestId, $items, $shipping, $discount, $actorId): OrderChangeRequest {
            $request = $this->lockOpen($orderId, $requestId);
            $items ??= self::proposedItems($request);
            if ($items === null && $request->kind === 'items') {
                throw Problem::unprocessable('items-required', 'Give the order\'s new items to approve this change.');
            }

            $applied = null;
            if ($items !== null || $shipping !== null || $discount !== null) {
                $items ??= self::currentItems($orderId);
                $order = $this->manage->editItems($orderId, $items, $shipping, $discount, $actorId, ['change_request_id' => $request->id]);
                $applied = ['items' => array_map(fn (OrderItemInput $i): array => ['title' => $i->title, 'variant' => $i->variant, 'sku' => $i->sku, 'quantity' => $i->quantity, 'unit_price' => $i->unitPrice], $items),
                    'shipping' => $order->shipping, 'discount' => $order->discount, 'total' => $order->total];
            }

            $request->fill(['status' => ChangeRequestStatus::Approved, 'applied' => $applied, 'decided_by' => $actorId, 'decided_at' => now()])->save();
            OrderTimeline::add($orderId, 'change_approved', $actorId, ['request_id' => $request->id, 'kind' => $request->kind]);
            $this->changed($request);

            return $request;
        });

        $this->events->publish(new OrderChangeDecided($request->workspace_id, $orderId, $request->id, true, $notify, $actorId));

        return $request;
    }

    public function reject(string $orderId, string $requestId, ?string $reason, ?string $actorId): OrderChangeRequest
    {
        $request = DB::transaction(function () use ($orderId, $requestId, $reason, $actorId): OrderChangeRequest {
            $request = $this->lockOpen($orderId, $requestId);
            $request->fill(['status' => ChangeRequestStatus::Rejected, 'reason' => $reason, 'decided_by' => $actorId, 'decided_at' => now()])->save();
            OrderTimeline::add($orderId, 'change_rejected', $actorId, array_filter(['request_id' => $request->id, 'kind' => $request->kind, 'reason' => $reason], fn (?string $v): bool => $v !== null));
            $this->changed($request);

            return $request;
        });

        $this->events->publish(new OrderChangeDecided($request->workspace_id, $orderId, $request->id, false, false, $actorId));

        return $request;
    }

    /** The order shipped or closed, or the customer never wrote: nothing left to change. */
    public function cancelForOrder(string $orderId, string $reason): void
    {
        $open = OrderChangeRequest::query()->where('order_id', $orderId)->whereIn('status', [ChangeRequestStatus::Collecting, ChangeRequestStatus::Pending])->lockForUpdate()->first();
        if ($open !== null) {
            $open->fill(['status' => ChangeRequestStatus::Cancelled, 'reason' => $reason, 'decided_at' => now()])->save();
            $this->changed($open);
        }
    }

    private function lockOpen(string $orderId, string $requestId): OrderChangeRequest
    {
        /** @var OrderChangeRequest|null $request */
        $request = OrderChangeRequest::query()->where('order_id', $orderId)->lockForUpdate()->find($requestId);
        if ($request === null) {
            throw Problem::notFound();
        }
        if (! $request->status->isOpen()) {
            throw Problem::conflict('change-request-closed', 'This change request was already decided.');
        }

        return $request;
    }

    /** @return list<OrderItemInput>|null */
    private static function proposedItems(OrderChangeRequest $request): ?array
    {
        $items = $request->proposed['items'] ?? null;
        if (! is_array($items) || $items === []) {
            return null;
        }

        return array_values(array_map(fn (array $i): OrderItemInput => new OrderItemInput(
            (string) $i['title'], (int) $i['quantity'], (int) $i['unit_price'], isset($i['sku']) ? (string) $i['sku'] : null, isset($i['variant']) ? (string) $i['variant'] : null,
        ), array_filter($items, 'is_array')));
    }

    /** @return list<OrderItemInput> */
    private static function currentItems(string $orderId): array
    {
        return array_values(OrderItem::query()->where('order_id', $orderId)->orderBy('position')->get()
            ->map(fn (OrderItem $i): OrderItemInput => new OrderItemInput($i->title, $i->quantity, $i->unit_price, $i->sku, $i->variant, $i->external_id))->all());
    }

    private function changed(OrderChangeRequest $request): void
    {
        $message = [['channel' => 'inbox:'.$request->workspace_id, 'data' => [
            'type' => 'change_request.updated', 'id' => $request->id, 'order_id' => $request->order_id, 'kind' => $request->kind, 'status' => $request->status->value,
        ]]];
        DB::afterCommit(fn () => $this->realtime->publish($message));
    }
}
