<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Models;

use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Platform\Domain\PlatformRole;

/**
 * A platform staff member (ADR 0013 §2). Rows are created and revoked only by `trik:staff`.
 *
 * @property string $id
 * @property string $user_id
 * @property PlatformRole $role
 * @property string $granted_by
 * @property string|null $note
 * @property Carbon $granted_at
 * @property Carbon|null $revoked_at
 */
final class Staff extends Model
{
    use HasUuids;
    use OnCatalog;

    protected $table = 'platform_admins';

    protected $fillable = ['user_id', 'role', 'granted_by', 'note', 'granted_at'];

    protected function casts(): array
    {
        return ['role' => PlatformRole::class, 'granted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
