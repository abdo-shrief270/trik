<?php

declare(strict_types=1);

namespace Modules\Team\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A team (department) with its own queue (#84).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string|null $assignment_strategy null: the workspace's
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Team extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'team_teams';

    protected $guarded = ['id', 'workspace_id'];

    /** @return HasMany<TeamMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(TeamMember::class, 'team_id');
    }
}
