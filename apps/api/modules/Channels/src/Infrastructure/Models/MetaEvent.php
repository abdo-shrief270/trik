<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One entry of a Meta webhook for one account, stored before it is processed.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $account_id
 * @property array<string, mixed> $payload `{object, entry}`
 * @property string $status pending | done | failed | ignored
 * @property int $attempts
 * @property string|null $error
 * @property Carbon $created_at
 * @property Carbon|null $processed_at
 */
final class MetaEvent extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'channels_meta_events';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'array', 'attempts' => 'integer', 'created_at' => 'datetime', 'processed_at' => 'datetime'];
    }
}
