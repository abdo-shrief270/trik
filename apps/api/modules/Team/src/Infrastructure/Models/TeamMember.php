<?php

declare(strict_types=1);

namespace Modules\Team\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $team_id
 * @property string $workspace_id
 * @property string $user_id
 */
final class TeamMember extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'team_id';

    protected $table = 'team_team_members';

    protected $guarded = ['workspace_id'];
}
