<?php

declare(strict_types=1);

namespace Modules\Ai\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The agent's state in one inbox conversation (#262): `active` (it answers), `paused` (a person replied or paused it)
 * or `handed_off` (it passed the chat to the team, with a summary). Only active conversations get answers.
 *
 * @property string $conversation_id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $contact_phone
 * @property string $state
 * @property string|null $reason
 * @property string|null $summary
 * @property int $turns
 * @property string|null $paused_by
 * @property Carbon $changed_at
 * @property Carbon|null $created_at
 */
final class AgentConversation extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $table = 'ai_conversations';

    protected $primaryKey = 'conversation_id';

    protected $keyType = 'string';

    protected $guarded = ['workspace_id'];

    protected $attributes = ['state' => 'active', 'turns' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['turns' => 'integer', 'changed_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'conversation_id' => $this->conversation_id, 'state' => $this->state, 'reason' => $this->reason, 'summary' => $this->summary,
            'turns' => $this->turns, 'paused_by' => $this->paused_by, 'changed_at' => $this->changed_at->toIso8601String(),
        ];
    }
}
