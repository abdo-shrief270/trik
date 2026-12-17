<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string|null $description
 * @property array<string, mixed> $definition
 * @property int|null $last_count
 * @property Carbon|null $counted_at
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Segment extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'contacts_segments';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['definition' => 'array', 'last_count' => 'integer', 'counted_at' => 'datetime', 'deleted_at' => 'datetime'];
    }
}
