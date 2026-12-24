<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A team member's saved list view (#57): a name and the list's filters.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $name
 * @property array<string, mixed> $filters
 * @property string $sort newest | oldest_waiting (the list's `sort`)
 * @property Carbon|null $created_at
 */
final class SavedView extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'inbox_saved_views';

    protected $guarded = ['id', 'workspace_id'];

    protected $attributes = ['sort' => 'newest'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['filters' => 'array'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'filters' => (object) $this->filters, 'sort' => $this->sort, 'created_at' => $this->created_at?->toIso8601String()];
    }
}
