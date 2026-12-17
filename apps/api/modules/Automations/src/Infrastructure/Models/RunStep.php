<?php

declare(strict_types=1);

namespace Modules\Automations\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A step a run took: done, skipped (with why), failed, waiting (a wait), or pending (a webhook at the endpoint).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $run_id
 * @property string $automation_id
 * @property string $step_id
 * @property string $step_type
 * @property string $status pending | waiting | done | skipped | failed
 * @property string|null $code
 * @property array<string, mixed>|null $outcome
 * @property int|null $cost_micros
 * @property string|null $message_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class RunStep extends Model
{
    use BelongsToWorkspace;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'automations_run_steps';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['outcome' => 'array', 'cost_micros' => 'integer'];
    }
}
