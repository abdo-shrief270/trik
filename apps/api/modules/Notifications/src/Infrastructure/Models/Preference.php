<?php

declare(strict_types=1);

namespace Modules\Notifications\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A person's notification choices in a workspace (S1): event => channel => on/off, over the defaults.
 *
 * @property string $workspace_id
 * @property string $user_id
 * @property array<string, array<string, bool>> $settings
 * @property Carbon|null $updated_at
 */
final class Preference extends Model
{
    use BelongsToWorkspace;

    public const CREATED_AT = null;

    public $incrementing = false;

    protected $table = 'notifications_preferences';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
