<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A label in the workspace's tag catalogue (#68).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $color
 * @property Carbon|null $created_at
 */
final class Tag extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'inbox_tags';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array{id: string, name: string, color: string, created_at: string|null} */
    public function toApi(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'color' => $this->color, 'created_at' => $this->created_at?->toIso8601String()];
    }
}
