<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Orders\Domain\DeliveryStatus;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $shipment_id
 * @property string $provider_event_id
 * @property DeliveryStatus|null $status
 * @property string $raw_status
 * @property Carbon $occurred_at
 * @property Carbon|null $created_at
 */
final class ShipmentEvent extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'couriers_shipment_events';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => DeliveryStatus::class, 'occurred_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'status' => $this->status?->value,
            'raw_status' => $this->raw_status,
            'occurred_at' => $this->occurred_at->toIso8601String(),
        ];
    }
}
