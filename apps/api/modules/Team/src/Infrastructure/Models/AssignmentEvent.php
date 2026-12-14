<?php

declare(strict_types=1);

namespace Modules\Team\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One change on a conversation's assignment timeline (#58).
 *
 * @property string $id
 * @property string $conversation_id
 * @property string|null $assignee_id
 * @property string|null $previous_assignee_id
 * @property string|null $team_id
 * @property string|null $previous_team_id
 * @property string $source person|auto
 * @property string|null $reason
 * @property string|null $actor_id
 * @property Carbon $created_at
 */
final class AssignmentEvent extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'team_assignment_events';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
