<?php

declare(strict_types=1);

namespace Modules\Confirmation\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Confirmation\Domain\AddressRequestStatus;

/**
 * A request to the customer for their address over WhatsApp (#108).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string|null $run_id
 * @property string $contact_phone
 * @property string|null $number_id
 * @property AddressRequestStatus $status
 * @property 'confirmation'|'agent'|'change' $trigger
 * @property 'session'|'template' $channel
 * @property string $asked
 * @property int $replies
 * @property string|null $text
 * @property array{latitude: float, longitude: float, name: string|null, address: string|null}|null $location
 * @property int|null $confidence
 * @property string|null $outcome
 * @property string|null $requested_by
 * @property string|null $last_message_id
 * @property string|null $last_inbound_message_id
 * @property Carbon|null $expires_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class AddressRequest extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'confirmation_address_requests';

    protected $guarded = ['id', 'workspace_id'];

    protected $attributes = ['asked' => 'address', 'replies' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => AddressRequestStatus::class,
            'replies' => 'integer',
            'confidence' => 'integer',
            'location' => 'array',
            'expires_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'status' => $this->status->value,
            'trigger' => $this->trigger,
            'channel' => $this->channel,
            'replies' => $this->replies,
            'asked' => $this->asked,
            'outcome' => $this->outcome,
            'confidence' => $this->confidence,
            'requested_by' => $this->requested_by,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
        ];
    }
}
