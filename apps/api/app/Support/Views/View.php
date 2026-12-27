<?php

declare(strict_types=1);

namespace App\Support\Views;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A saved view of a list: a name and the list's own filters, as somebody sent them. Theirs alone, or shared with the
 * workspace. It holds a question, never an answer: whoever opens it asks the list themselves, under their own permissions,
 * and `me` in it is them. The rules are in Modules\Workspaces\Application\TeamViews.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id the author
 * @property string $name
 * @property array<string, mixed> $filters
 * @property bool $shared
 * @property Carbon|null $created_at
 */
abstract class View extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $guarded = ['id', 'workspace_id'];

    protected $attributes = ['shared' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['filters' => 'array', 'shared' => 'boolean'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'filters' => (object) $this->filters, 'shared' => $this->shared,
            'author_id' => $this->user_id, 'created_at' => $this->created_at?->toIso8601String()];
    }
}
