<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Billing\Domain\ExportStatus;

/**
 * A whole-workspace export (#153).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $requested_by
 * @property ExportStatus $status
 * @property string $disk
 * @property string|null $path
 * @property int|null $size
 * @property array<string, int>|null $counts
 * @property string|null $error
 * @property Carbon|null $ready_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class DataExport extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'billing_data_exports';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => ExportStatus::class, 'size' => 'integer', 'counts' => 'array', 'ready_at' => 'datetime', 'expires_at' => 'datetime'];
    }
}
