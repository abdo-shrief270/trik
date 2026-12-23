<?php

declare(strict_types=1);

namespace Modules\Automations\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An automation (#245): the draft the team edits and the version that runs.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string|null $description
 * @property string $status draft | active | paused | archived
 * @property string|null $trigger_type the published version's
 * @property int $priority lower answers first when several keyword rules match one message
 * @property array<string, mixed> $draft
 * @property Carbon|null $draft_updated_at
 * @property string|null $published_version_id
 * @property int|null $published_version
 * @property string|null $recipe_key
 * @property Carbon|null $cursor_at where the tick got to (carts: their last update; inactive customers: the day)
 * @property string|null $cursor_key carts: the last cart's exact update time and id (`time|id`, keyset)
 * @property array{code: string, detail: string, at: string, run_id?: string|null}|null $last_error
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Automation extends Model
{
    use BelongsToWorkspace;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'automations_automations';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'draft' => 'array',
            'last_error' => 'array',
            'priority' => 'integer',
            'published_version' => 'integer',
            'draft_updated_at' => 'datetime',
            'cursor_at' => 'datetime',
        ];
    }
}
