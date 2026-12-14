<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Couriers\Domain\MessageStatus;
use Modules\Couriers\Domain\ReviewRating;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string $kind a delivery status, or "review"
 * @property MessageStatus $status
 * @property string|null $channel session | template
 * @property string|null $number_id
 * @property string|null $message_id
 * @property Carbon|null $due_at
 * @property string|null $reason
 * @property ReviewRating|null $rating
 * @property Carbon|null $answered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class OrderMessage extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'couriers_order_messages';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => MessageStatus::class, 'rating' => ReviewRating::class, 'due_at' => 'datetime', 'answered_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'kind' => $this->kind,
            'status' => $this->status->value,
            'channel' => $this->channel,
            'reason' => $this->reason,
            'due_at' => $this->due_at?->toIso8601String(),
            'rating' => $this->rating?->value,
            'answered_at' => $this->answered_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
