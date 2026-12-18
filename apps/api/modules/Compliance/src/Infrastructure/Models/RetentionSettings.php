<?php

declare(strict_types=1);

namespace Modules\Compliance\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A workspace's retention settings (#294). No row = keep everything.
 *
 * @property string $workspace_id
 * @property int|null $conversations_days
 * @property int|null $media_days
 * @property int|null $logs_days
 * @property string|null $updated_by
 * @property Carbon|null $updated_at
 * @property Carbon|null $last_run_at
 * @property array<string, int>|null $last_result
 */
final class RetentionSettings extends Model
{
    use BelongsToWorkspace;

    public const CREATED_AT = null;

    public $incrementing = false;

    protected $table = 'compliance_retention';

    protected $primaryKey = 'workspace_id';

    protected $keyType = 'string';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['last_run_at' => 'datetime', 'last_result' => 'array'];
    }
}
