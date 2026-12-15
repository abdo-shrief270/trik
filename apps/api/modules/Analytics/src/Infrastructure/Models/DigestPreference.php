<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * A member's choice about the daily digest (#226). Composite key (workspace, user): written with query-builder upserts.
 *
 * @property string $workspace_id
 * @property string $user_id
 * @property bool $enabled
 */
final class DigestPreference extends Model
{
    use BelongsToWorkspace;

    public const CREATED_AT = null;

    public $incrementing = false;

    protected $table = 'analytics_digest_preferences';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    protected $fillable = ['user_id', 'enabled'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
