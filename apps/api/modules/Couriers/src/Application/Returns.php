<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Couriers\Domain\ReturnReason;
use Modules\Couriers\Domain\ReturnStatus;
use Modules\Couriers\Infrastructure\Models\ReturnRequest;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;
use Modules\Workspaces\Application\AuditLog;

/**
 * Returns and exchanges (#197). An agent records the customer's request from the chat (the reason, the items, up to five
 * photos the customer sent); a supervisor approves or rejects it; the pickup is booked through the courier interface
 * (a `return` shipment, whose tracking moves the return: picked up, then received when the courier delivers it back) or
 * the parcel is received by hand; then it is refunded (amount, method, reference), exchanged (the new order) or closed.
 * One open request per order; only delivered orders. Every step is on the order's timeline, and decisions are audited.
 * Runs inside the workspace.
 */
final class Returns
{
    public const MAX_PHOTOS = 5;

    public function __construct(
        private readonly OrderReader $orders,
        private readonly Shipments $shipments,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly Realtime $realtime,
    ) {}

    /**
     * @param  'return'|'exchange'  $kind
     * @param  list<array{title: string, quantity: int}>|null  $items  null = the whole order
     * @param  list<UploadedFile>  $photos
     */
    public function request(string $orderId, string $kind, ReturnReason $reason, ?string $note, ?array $items, array $photos, ?string $actorId): ReturnRequest
    {
        $order = $this->orders->find($orderId) ?? throw Problem::notFound();
        if ($order->status !== OrderStatus::Delivered) {
            throw Problem::conflict('order-not-delivered', 'Only a delivered order can be returned or exchanged.');
        }
        if (count($photos) > self::MAX_PHOTOS) {
            throw Problem::invalid(['photos' => ['At most '.self::MAX_PHOTOS.' photos.']]);
        }
        $lines = $this->orders->items($orderId);
        $items ??= array_map(fn (array $l): array => ['title' => $l['title'], 'quantity' => $l['quantity']], $lines);
        foreach ($items as $i => $item) {
            $line = array_values(array_filter($lines, fn (array $l): bool => $l['title'] === $item['title']))[0] ?? null;
            if ($line === null || $item['quantity'] < 1 || $item['quantity'] > $line['quantity']) {
                throw Problem::invalid(["items.{$i}" => ['Each item must be one of the order\'s, at most its quantity.']]);
            }
        }
        $checked = array_map(fn (UploadedFile $f): array => [$f, self::imageType($f)], $photos);

        $disk = self::disk();
        $stored = [];
        try {
            return DB::transaction(function () use ($orderId, $order, $kind, $reason, $note, $items, $checked, $actorId, $disk, &$stored): ReturnRequest {
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['couriers-return:'.$orderId]);
                if (ReturnRequest::query()->where('order_id', $orderId)->whereNotIn('status', self::closed())->exists()) {
                    throw Problem::conflict('return-open', 'This order already has an open return or exchange.');
                }
                $id = (string) Str::uuid7();
                $kept = [];
                foreach ($checked as $n => [$file, [$mime, $ext]]) {
                    $path = "couriers/returns/{$this->tenant->require()}/{$id}/".($n + 1).".{$ext}";
                    $stream = fopen((string) $file->getRealPath(), 'r');
                    Storage::disk($disk)->put($path, $stream === false ? '' : $stream);
                    $stored[] = $path;
                    $kept[] = ['path' => $path, 'mime' => $mime, 'size' => (int) $file->getSize()];
                }
                $return = new ReturnRequest([
                    'order_id' => $orderId,
                    'contact_id' => $order->contactId,
                    'customer_phone' => $order->customerPhone,
                    'kind' => $kind,
                    'status' => ReturnStatus::Requested,
                    'reason_code' => $reason->value,
                    'reason' => $note,
                    'items' => $items,
                    'photos' => $kept,
                    'requested_by' => $actorId,
                ]);
                $return->id = $id;
                $return->save();
                OrderTimeline::add($orderId, 'return_requested', $actorId, ['return_id' => $id, 'kind' => $kind, 'reason' => $reason->value, 'photos' => count($kept)]);
                $this->announce($return);

                return $return;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk($disk)->delete($path); // nothing was recorded: no orphan photo
            }
            throw $e;
        }
    }

    public function approve(string $id, ?string $note, string $actorId): ReturnRequest
    {
        return $this->move($id, ReturnStatus::Approved, $actorId, ['decision_note' => $note, 'decided_by' => $actorId, 'decided_at' => now()], 'couriers.return_approved');
    }

    public function reject(string $id, string $note, string $actorId): ReturnRequest
    {
        return $this->move($id, ReturnStatus::Rejected, $actorId, ['decision_note' => $note, 'decided_by' => $actorId, 'decided_at' => now()], 'couriers.return_rejected');
    }

    public function cancel(string $id, string $actorId): ReturnRequest
    {
        return $this->move($id, ReturnStatus::Cancelled, $actorId, [], null);
    }

    /** Books the pickup from the customer through the courier interface (Approved → PickupBooked). */
    public function bookPickup(string $id, ?string $accountId, string $actorId): ReturnRequest
    {
        $return = $this->find($id);
        if ($return->status !== ReturnStatus::Approved) {
            throw Problem::conflict('return-not-approved', 'Approve the return before booking its pickup.');
        }
        $shipment = $this->shipments->bookReturnPickup($return->order_id, $accountId, $actorId);

        return $this->move($id, ReturnStatus::PickupBooked, $actorId, ['pickup_shipment_id' => $shipment->id], null, [
            'tracking_number' => $shipment->tracking_number, 'provider' => $shipment->provider,
        ]);
    }

    /** The parcel came back (by hand, or the courier said so without tracking). */
    public function receive(string $id, string $actorId): ReturnRequest
    {
        return $this->move($id, ReturnStatus::Received, $actorId, ['received_at' => now()], null);
    }

    /**
     * Refunded, exchanged or closed after the parcel came back.
     *
     * @param  array{refund_amount?: int|null, refund_method?: string|null, refund_reference?: string|null, exchange_order_id?: string|null, note?: string|null}  $data
     */
    public function resolve(string $id, ReturnStatus $resolution, array $data, string $actorId): ReturnRequest
    {
        $return = $this->find($id);
        $changes = ['resolved_at' => now(), 'decision_note' => $data['note'] ?? $return->decision_note];
        if ($resolution === ReturnStatus::Refunded) {
            $order = $this->orders->find($return->order_id) ?? throw Problem::notFound();
            $amount = $data['refund_amount'] ?? null;
            if ($amount === null || $amount < 0 || $amount > $order->total || ($data['refund_method'] ?? null) === null) {
                throw Problem::invalid(['refund_amount' => ['A refund needs its amount (up to the order\'s total) and method.']]);
            }
            $changes += ['refund_amount' => $amount, 'refund_method' => $data['refund_method'], 'refund_reference' => $data['refund_reference'] ?? null];
        } elseif ($resolution === ReturnStatus::Exchanged) {
            $exchange = $data['exchange_order_id'] ?? null;
            if ($exchange !== null && ($exchange === $return->order_id || $this->orders->find($exchange) === null)) {
                throw Problem::invalid(['exchange_order_id' => ['No such order in this workspace.']]);
            }
            $changes['exchange_order_id'] = $exchange;
        } elseif ($resolution !== ReturnStatus::Closed) {
            throw Problem::invalid(['resolution' => ['refunded, exchanged or closed']]);
        }

        return $this->move($id, $resolution, $actorId, $changes, 'couriers.return_resolved', array_filter([
            'refund_amount' => $changes['refund_amount'] ?? null, 'refund_method' => $changes['refund_method'] ?? null,
            'exchange_order_id' => $changes['exchange_order_id'] ?? null,
        ], fn (mixed $v): bool => $v !== null));
    }

    /** The courier's tracking of a return pickup (in the tracking transaction): picked up, then received. */
    public function pickupTracked(Shipment $shipment, DeliveryStatus $status): void
    {
        /** @var ReturnRequest|null $return */
        $return = ReturnRequest::query()->where('pickup_shipment_id', $shipment->id)->lockForUpdate()->first();
        if ($return === null) {
            return;
        }
        $to = match ($status) {
            DeliveryStatus::PickedUp, DeliveryStatus::InTransit, DeliveryStatus::OutForDelivery => ReturnStatus::PickedUp,
            DeliveryStatus::Delivered => ReturnStatus::Received,
            default => null,
        };
        OrderTimeline::add($return->order_id, 'return_pickup_status', null, ['return_id' => $return->id, 'status' => $status->value]);
        if ($to === null || $return->status === $to || ! $return->status->canMoveTo($to)) {
            return;
        }
        if ($to === ReturnStatus::Received && $return->status === ReturnStatus::PickupBooked) {
            $return->status = ReturnStatus::PickedUp; // reported delivered straight away: it was picked up too
        }
        $return->fill(['status' => $to, 'received_at' => $to === ReturnStatus::Received ? now() : $return->received_at])->save();
        OrderTimeline::add($return->order_id, 'return_'.$to->value, null, ['return_id' => $return->id, 'by' => 'courier:'.$shipment->provider]);
        $this->announce($return);
    }

    public function find(string $id): ReturnRequest
    {
        return (Str::isUuid($id) ? ReturnRequest::query()->find($id) : null) ?? throw Problem::notFound();
    }

    /** @return list<ReturnRequest> newest first */
    public function forOrder(string $orderId): array
    {
        return array_values(ReturnRequest::query()->where('order_id', $orderId)->orderByDesc('created_at')->limit(20)->get()->all());
    }

    /** @return array{disk: string, path: string, mime: string} the n-th photo (1-based) */
    public function photo(string $id, int $n): array
    {
        $photo = $this->find($id)->photos[$n - 1] ?? throw Problem::notFound();

        return ['disk' => self::disk(), 'path' => $photo['path'], 'mime' => $photo['mime']];
    }

    /**
     * A page of returns, their pickups loaded in one query.
     *
     * @param  list<ReturnRequest>  $returns
     * @return array<string, array<string, mixed>> return id => its API shape
     */
    public function many(array $returns): array
    {
        $ids = array_values(array_filter(array_map(fn (ReturnRequest $r): ?string => $r->pickup_shipment_id, $returns)));
        $pickups = [];
        foreach ($ids === [] ? [] : Shipment::query()->whereIn('id', $ids)->get() as $shipment) {
            $pickups[$shipment->id] = $shipment;
        }
        $out = [];
        foreach ($returns as $r) {
            $out[$r->id] = $this->shape($r, $r->pickup_shipment_id === null ? null : ($pickups[$r->pickup_shipment_id] ?? null));
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function toApi(ReturnRequest $r): array
    {
        return $this->shape($r, $r->pickup_shipment_id === null ? null : Shipment::query()->find($r->pickup_shipment_id));
    }

    /** @return array<string, mixed> */
    private function shape(ReturnRequest $r, ?Shipment $pickup): array
    {

        return [
            'id' => $r->id,
            'order_id' => $r->order_id,
            'kind' => $r->kind,
            'status' => $r->status->value,
            'reason_code' => $r->reason_code,
            'reason' => $r->reason,
            'items' => $r->items,
            'photos' => array_map(fn (int $n): array => ['n' => $n, 'url' => "/v1/returns/{$r->id}/photos/{$n}"], $r->photos === [] ? [] : range(1, count($r->photos))),
            'pickup' => $pickup?->toApi(),
            'refund' => $r->refund_amount === null ? null : ['amount' => $r->refund_amount, 'method' => $r->refund_method, 'reference' => $r->refund_reference],
            'exchange_order_id' => $r->exchange_order_id,
            'decision_note' => $r->decision_note,
            'requested_by' => $r->requested_by,
            'decided_by' => $r->decided_by,
            'decided_at' => $r->decided_at?->toIso8601String(),
            'received_at' => $r->received_at?->toIso8601String(),
            'resolved_at' => $r->resolved_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Deletes a return's stored photos (the bytes; privacy erasure). The row no longer names them by then, so a delete
     * the disk refuses is reported with the paths (ids only), never lost in silence.
     *
     * @param  list<array{path: string, mime: string, size: int}>  $photos
     */
    public static function deletePhotos(array $photos): void
    {
        $paths = array_values(array_column($photos, 'path'));
        if ($paths === []) {
            return;
        }
        try {
            $deleted = Storage::disk(self::disk())->delete($paths);
        } catch (\Throwable $e) {
            report($e);
            $deleted = false;
        }
        if (! $deleted) {
            report(new \RuntimeException('Erased return photos could not be deleted from the disk: '.implode(', ', $paths)));
        }
    }

    /** @return list<string> */
    public static function closed(): array
    {
        return array_values(array_map(fn (ReturnStatus $s): string => $s->value, array_filter(ReturnStatus::cases(), fn (ReturnStatus $s): bool => ! $s->isOpen())));
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $extra
     */
    private function move(string $id, ReturnStatus $to, string $actorId, array $changes, ?string $audit, array $extra = []): ReturnRequest
    {
        $return = DB::transaction(function () use ($id, $to, $actorId, $changes, $extra): ReturnRequest {
            $return = (Str::isUuid($id) ? ReturnRequest::query()->lockForUpdate()->find($id) : null) ?? throw Problem::notFound();
            if (! $return->status->canMoveTo($to)) {
                throw Problem::conflict('return-transition', "A {$return->status->value} return can't become {$to->value}.");
            }
            $return->fill(['status' => $to, ...$changes])->save();
            OrderTimeline::add($return->order_id, 'return_'.$to->value, $actorId, ['return_id' => $return->id, ...$extra]);
            $this->announce($return);

            return $return;
        });
        if ($audit !== null) {
            $this->audit->workspace($return->workspace_id, $audit, $actorId, null, ['return_id' => $return->id, 'order_id' => $return->order_id, 'status' => $to->value, ...$extra]);
        }

        return $return;
    }

    private function announce(ReturnRequest $return): void
    {
        $message = [['channel' => 'inbox:'.$return->workspace_id, 'data' => [
            'type' => 'return.updated', 'return_id' => $return->id, 'order_id' => $return->order_id, 'status' => $return->status->value,
        ]]];
        DB::afterCommit(fn () => $this->realtime->publish($message));
    }

    /** @return array{0: string, 1: string} mime, extension: the bytes decide (JPEG, PNG or WebP), within the size limit */
    private static function imageType(UploadedFile $file): array
    {
        if ((int) $file->getSize() > max(1, (int) config('trik.couriers.return_photo_max_kb', 5120)) * 1024) {
            throw Problem::invalid(['photos' => ['Each photo must be at most '.(int) config('trik.couriers.return_photo_max_kb', 5120).' KB.']]);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file((string) $file->getRealPath());

        return match ($mime) {
            'image/jpeg' => [$mime, 'jpg'],
            'image/png' => [$mime, 'png'],
            'image/webp' => [$mime, 'webp'],
            default => throw Problem::invalid(['photos' => ['Each photo must be a JPEG, PNG or WebP image.']]),
        };
    }

    private static function disk(): string
    {
        return (string) config('trik.couriers.disk', 'local');
    }
}
