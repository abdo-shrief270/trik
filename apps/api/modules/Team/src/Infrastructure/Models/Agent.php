<?php

declare(strict_types=1);

namespace Modules\Team\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Team\Domain\AgentStatus;

/**
 * A member's availability and limits (#86). No row: offline, no capacity limit, the workspace's hours.
 *
 * @property string $workspace_id
 * @property string $user_id
 * @property AgentStatus $status
 * @property string $status_source manual|auto
 * @property Carbon|null $status_changed_at
 * @property Carbon|null $last_seen_at
 * @property int|null $capacity
 * @property array<string, mixed>|null $shift
 * @property Carbon|null $last_assigned_at
 */
final class Agent extends Model
{
    use BelongsToWorkspace;

    public $incrementing = false;

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    protected $table = 'team_agents';

    protected $guarded = ['workspace_id'];

    protected $attributes = ['status' => 'offline', 'status_source' => 'manual'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => AgentStatus::class,
            'status_changed_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'capacity' => 'integer',
            'shift' => 'array',
            'last_assigned_at' => 'datetime',
        ];
    }
}
