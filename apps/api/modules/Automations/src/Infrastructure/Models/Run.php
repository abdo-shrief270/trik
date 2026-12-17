<?php

declare(strict_types=1);

namespace Modules\Automations\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Automations\Domain\RunStatus;

/**
 * One customer going through one automation.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $automation_id
 * @property string $version_id
 * @property string $contact_id
 * @property string $trigger_type
 * @property string $trigger_key
 * @property RunStatus $status
 * @property string|null $current_step
 * @property Carbon|null $next_at
 * @property array<string, mixed> $context what started it: order_id, cart_id, message_id, keyword, number_id, campaign_id
 * @property string|null $exit_reason
 * @property array{code: string, detail: string}|null $error
 * @property int $steps_taken
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $finished_at
 */
final class Run extends Model
{
    use BelongsToWorkspace;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'automations_runs';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => RunStatus::class,
            'context' => 'array',
            'error' => 'array',
            'steps_taken' => 'integer',
            'next_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
