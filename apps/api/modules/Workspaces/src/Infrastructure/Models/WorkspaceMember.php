<?php

declare(strict_types=1);

namespace Modules\Workspaces\Infrastructure\Models;

use App\Support\Realtime\Live;
use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Workspaces\Domain\WorkspaceRole;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property WorkspaceRole $role
 * @property string|null $custom_role_id
 * @property Carbon|null $created_at
 * @property-read Workspace $workspace
 * @property-read CustomRole|null $customRole
 */
final class WorkspaceMember extends Model
{
    use HasUuids;
    use OnCatalog;

    protected $table = 'workspaces_members';

    protected $fillable = ['workspace_id', 'user_id', 'role', 'custom_role_id'];

    /** Another role, or none: the person's screens and their live channels follow (their token names what the old one opened). */
    protected static function booted(): void
    {
        $changed = static function (self $m): void {
            Live::accessChanged($m->user_id, $m->workspace_id);
            Live::changed($m->workspace_id, 'members'); // an invitation is accepted outside the workspace
        };
        self::created($changed);
        self::updated($changed);
        self::deleted($changed);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['role' => WorkspaceRole::class];
    }

    /** @return BelongsTo<CustomRole, $this> */
    public function customRole(): BelongsTo
    {
        return $this->belongsTo(CustomRole::class, 'custom_role_id');
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
