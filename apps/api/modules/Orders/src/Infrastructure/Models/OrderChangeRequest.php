<?php

declare(strict_types=1);

namespace Modules\Orders\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Orders\Domain\ChangeRequestStatus;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string $kind items | address | other
 * @property ChangeRequestStatus $status
 * @property string $source customer | agent
 * @property string $contact_phone
 * @property string|null $customer_text
 * @property array<string, mixed>|null $proposed
 * @property array<string, mixed>|null $applied
 * @property string|null $run_id
 * @property string|null $number_id
 * @property string|null $last_inbound_message_id
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class OrderChangeRequest extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'orders_change_requests';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ChangeRequestStatus::class,
            'proposed' => 'array',
            'applied' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'kind' => $this->kind,
            'status' => $this->status->value,
            'source' => $this->source,
            'customer_text' => $this->customer_text,
            'proposed' => $this->proposed,
            'applied' => $this->applied,
            'decided_by' => $this->decided_by,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'reason' => $this->reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
