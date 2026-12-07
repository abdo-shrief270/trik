<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Models;

use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One platform audit event (ADR 0013 §7). Append-only: the app role can't update or delete these rows.
 *
 * @property string $id
 * @property Carbon $at
 * @property string|null $staff_user_id
 * @property string $actor
 * @property string $action
 * @property string|null $target_type
 * @property string|null $target_id
 * @property string|null $workspace_id
 * @property string|null $organization_id
 * @property string|null $impersonation_id
 * @property string|null $reason
 * @property array<string, mixed> $request
 * @property array<string, mixed> $data
 */
final class AuditEvent extends Model
{
    use HasUuids;
    use OnCatalog;

    public $timestamps = false;

    protected $table = 'platform_audit_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['at' => 'datetime', 'request' => 'array', 'data' => 'array'];
    }
}
