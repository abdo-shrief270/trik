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
 * @property string $title
 * @property string|null $notes
 * @property Carbon $due_at
 * @property Carbon|null $remind_at
 * @property Carbon|null $reminded_at
 * @property string $owner_id
 * @property string|null $contact_id
 * @property string|null $conversation_id
 * @property string|null $deal_id
 * @property string $status
 * @property Carbon|null $completed_at
 * @property string|null $completed_by
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Task extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'contacts_tasks';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'remind_at' => 'datetime', 'reminded_at' => 'datetime', 'completed_at' => 'datetime'];
    }
}
