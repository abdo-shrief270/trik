<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Orders\Domain\DeliveryStatus;

/**
 * A parcel booked with a courier: the order's delivery, or a return pickup (`kind`). A delivery is claimed before the
 * courier is called (`booking_state` `booking`, a placeholder tracking number `pending-<id>`), then `booked` with the
 * courier's tracking number, or `failed` (the problem code in `booking_error`; booking again retries it with the same
 * `booking_key` on the same account).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string|null $account_id
 * @property string $kind delivery | return
 * @property string $provider
 * @property string $tracking_number
 * @property string|null $tracking_url
 * @property string|null $waybill
 * @property string|null $label_path
 * @property DeliveryStatus|null $status
 * @property Carbon|null $status_at
 * @property string|null $governorate
 * @property string|null $area
 * @property int|null $cod_amount
 * @property int $attempts
 * @property Carbon|null $delivered_at
 * @property Carbon|null $returned_at
 * @property int|null $cod_collected
 * @property int|null $fees
 * @property Carbon|null $settled_at
 * @property string|null $settlement_id
 * @property Carbon|null $last_event_at
 * @property Carbon|null $next_poll_at
 * @property string $booking_state booking | booked | failed
 * @property string|null $booking_key
 * @property Carbon|null $booking_started_at
 * @property string|null $booking_error
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Shipment extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'couriers_shipments';

    protected $guarded = ['id', 'workspace_id'];

    public const string BOOKING = 'booking';

    public const string BOOKED = 'booked';

    public const string FAILED = 'failed';

    protected $attributes = ['kind' => 'delivery', 'attempts' => 0, 'booking_state' => self::BOOKED];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => DeliveryStatus::class, 'status_at' => 'datetime', 'delivered_at' => 'datetime', 'returned_at' => 'datetime',
            'settled_at' => 'date', 'last_event_at' => 'datetime', 'next_poll_at' => 'datetime', 'booking_started_at' => 'datetime',
            'attempts' => 'integer', 'cod_amount' => 'integer', 'cod_collected' => 'integer', 'fees' => 'integer',
        ];
    }

    /** Booked with the courier: it has a real tracking number (not a claim in flight, nor a failed booking). */
    public function isBooked(): bool
    {
        return $this->booking_state === self::BOOKED;
    }

    public function isFinal(): bool
    {
        return in_array($this->status, [DeliveryStatus::Delivered, DeliveryStatus::Returned], true);
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'provider' => $this->provider,
            'account_id' => $this->account_id,
            'booking_state' => $this->booking_state,
            'booking_error' => $this->booking_error,
            'tracking_number' => $this->isBooked() ? $this->tracking_number : null,
            'tracking_url' => $this->isBooked() ? $this->tracking_url : null,
            'waybill' => $this->waybill,
            'status' => $this->status?->value,
            'status_at' => $this->status_at?->toIso8601String(),
            'attempts' => $this->attempts,
            'cod_amount' => $this->cod_amount,
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'returned_at' => $this->returned_at?->toIso8601String(),
            'settlement' => $this->settled_at === null ? null : [
                'id' => $this->settlement_id,
                'cod_collected' => $this->cod_collected,
                'fees' => $this->fees,
                'settled_on' => $this->settled_at->toDateString(),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
