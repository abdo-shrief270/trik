<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A CSV export of contacts (#78).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $requested_by
 * @property string $status queued|running|ready|failed|expired
 * @property array<string, mixed> $filters
 * @property string $disk
 * @property string|null $path
 * @property int|null $size
 * @property int|null $rows
 * @property bool|null $with_pii the file has customers' phones and emails in clear; null: the release before didn't say
 * @property string|null $error
 * @property Carbon|null $ready_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 */
final class ContactExport extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'contacts_exports';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['filters' => 'array', 'size' => 'integer', 'rows' => 'integer', 'with_pii' => 'boolean', 'ready_at' => 'datetime', 'expires_at' => 'datetime'];
    }
}
