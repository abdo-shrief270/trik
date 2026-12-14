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
 * @property string $order_id
 * @property string $provider
 * @property string $tracking_number
 * @property string|null $tracking_url
 * @property DeliveryStatus|null $status
 * @property Carbon|null $status_at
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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => DeliveryStatus::class, 'status_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'tracking_number' => $this->tracking_number,
            'tracking_url' => $this->tracking_url,
            'status' => $this->status?->value,
            'status_at' => $this->status_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
