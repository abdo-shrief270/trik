<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Models;

use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Platform\Domain\DeletionStatus;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $workspace_name
 * @property DeletionStatus $status
 * @property string $reason
 * @property string $requested_by
 * @property string $requested_by_email
 * @property Carbon $requested_at
 * @property string|null $approved_by
 * @property string|null $approved_by_email
 * @property Carbon|null $approved_at
 * @property Carbon|null $run_after
 * @property bool $was_suspended
 * @property list<string> $notify
 * @property string|null $cancelled_by_email
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property Carbon|null $done_at
 */
final class WorkspaceDeletion extends Model
{
    use HasUuids;
    use OnCatalog;

    public $timestamps = false;

    protected $table = 'platform_workspace_deletions';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => DeletionStatus::class,
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'run_after' => 'datetime',
            'cancelled_at' => 'datetime',
            'done_at' => 'datetime',
            'was_suspended' => 'boolean',
            'notify' => 'array',
        ];
    }
}
