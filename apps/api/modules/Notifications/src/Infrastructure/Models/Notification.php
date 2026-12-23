<?php

declare(strict_types=1);

namespace Modules\Notifications\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One thing a person was told about (W64). Ids and non-personal details only (`data`); names are looked up when read.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $kind mention | assignment | order | system
 * @property string $event Domain\NotificationEvent
 * @property string|null $target_type conversation | order | campaign
 * @property string|null $target_id
 * @property string|null $actor_id
 * @property array<string, mixed> $data
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 */
final class Notification extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'notifications_items';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['data' => 'array', 'read_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
