<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Couriers\Domain\RescueStatus;

/**
 * Delivery rescue (#196): after a failed attempt, the customer is asked for a new day or a corrected address.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string $shipment_id
 * @property int $attempt
 * @property RescueStatus $status
 * @property string $customer_phone
 * @property string|null $reason
 * @property string|null $channel
 * @property string|null $number_id
 * @property string|null $message_id
 * @property string|null $address_prompt_id the message asking for the corrected address
 * @property Carbon|null $due_at
 * @property Carbon|null $expires_at
 * @property string|null $answer date | address
 * @property Carbon|null $chosen_date
 * @property string|null $address_text
 * @property string|null $courier_result
 * @property Carbon|null $answered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Rescue extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'couriers_rescues';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => RescueStatus::class, 'due_at' => 'datetime', 'expires_at' => 'datetime', 'chosen_date' => 'date',
            'answered_at' => 'datetime', 'attempt' => 'integer'];
    }

    /** @return array<string, mixed> the customer's address words are not shown here (the conversation has them) */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'attempt' => $this->attempt,
            'status' => $this->status->value,
            'reason' => $this->reason,
            'channel' => $this->channel,
            'answer' => $this->answer,
            'chosen_date' => $this->chosen_date?->toDateString(),
            'courier_result' => $this->courier_result,
            'due_at' => $this->due_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'answered_at' => $this->answered_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
