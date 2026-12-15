<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A saved contact import (#55): done in the request, or queued with its file on a disk.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $requested_by
 * @property string $status queued|running|done|failed
 * @property array<string, mixed> $options
 * @property string|null $disk
 * @property string|null $path
 * @property array<string, mixed>|null $report
 * @property string|null $error
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
final class ContactImport extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'contacts_imports';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['options' => 'array', 'report' => 'array', 'finished_at' => 'datetime'];
    }
}
