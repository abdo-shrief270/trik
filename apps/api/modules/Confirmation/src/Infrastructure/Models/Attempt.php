<?php

declare(strict_types=1);

namespace Modules\Confirmation\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One step of the confirmation ladder (#194): a message, a call, an SMS, a deposit link, an upsell offer.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string|null $run_id
 * @property string|null $call_id
 * @property 'whatsapp'|'call'|'sms' $channel
 * @property string $step
 * @property string|null $outcome
 * @property string|null $message_id
 * @property int|null $cost_micros
 * @property string|null $agent_id
 * @property string|null $note
 * @property Carbon|null $callback_at
 * @property Carbon $created_at
 */
final class Attempt extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'confirmation_attempts';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['cost_micros' => 'integer', 'callback_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'channel' => $this->channel,
            'step' => $this->step,
            'outcome' => $this->outcome,
            'message_id' => $this->message_id,
            'cost_micros' => $this->cost_micros,
            'agent_id' => $this->agent_id,
            'note' => $this->note,
            'callback_at' => $this->callback_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
