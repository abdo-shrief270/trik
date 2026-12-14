<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A saved answer (#64): shared with the team (owner_id null) or personal.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $owner_id
 * @property string $title
 * @property string $shortcut
 * @property string|null $body_ar
 * @property string|null $body_en
 * @property int $usage_count
 * @property Carbon|null $last_used_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class QuickReply extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'inbox_quick_replies';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['usage_count' => 'integer', 'last_used_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'shortcut' => $this->shortcut,
            'body_ar' => $this->body_ar,
            'body_en' => $this->body_en,
            'shared' => $this->owner_id === null,
            'owner_id' => $this->owner_id,
            'usage_count' => $this->usage_count,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
