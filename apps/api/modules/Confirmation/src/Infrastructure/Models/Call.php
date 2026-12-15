<?php

declare(strict_types=1);

namespace Modules\Confirmation\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An order in the call queue (#193): one row per order, reopened when the order needs a call again.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property 'queued'|'claimed'|'done' $status
 * @property string $reason
 * @property int $order_total
 * @property int|null $risk_score
 * @property Carbon $queued_at
 * @property Carbon $due_at
 * @property string|null $claimed_by
 * @property Carbon|null $claimed_until
 * @property int $attempts
 * @property string|null $last_outcome
 * @property Carbon|null $callback_at
 * @property Carbon|null $closed_at
 * @property int|null $priority computed by the queue's query
 */
final class Call extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'confirmation_calls';

    protected $guarded = ['id', 'workspace_id'];

    protected $attributes = ['attempts' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'order_total' => 'integer',
            'risk_score' => 'integer',
            'attempts' => 'integer',
            'priority' => 'integer',
            'queued_at' => 'datetime',
            'due_at' => 'datetime',
            'claimed_until' => 'datetime',
            'callback_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** Held by this person right now (an expired claim is anyone's). */
    public function heldBy(string $userId): bool
    {
        return $this->status === 'claimed' && $this->claimed_by === $userId;
    }

    public function claimedByOther(string $userId): bool
    {
        return $this->status === 'claimed' && $this->claimed_by !== $userId && $this->claimed_until !== null && $this->claimed_until->isFuture();
    }
}
