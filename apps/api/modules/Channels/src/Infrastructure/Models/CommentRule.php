<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Answers comments by itself (#254): a keyword (or every comment) on an account's posts (or chosen posts) gets one
 * private message and/or one of the public replies.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $account_id null: every account
 * @property string $name
 * @property list<string> $keywords
 * @property list<string> $post_ids
 * @property string|null $private_reply
 * @property list<string> $public_replies
 * @property bool $active
 * @property int $position
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class CommentRule extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'channels_comment_rules';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['keywords' => 'array', 'post_ids' => 'array', 'public_replies' => 'array', 'active' => 'boolean', 'position' => 'integer'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'name' => $this->name,
            'keywords' => $this->keywords,
            'post_ids' => $this->post_ids,
            'private_reply' => $this->private_reply,
            'public_replies' => $this->public_replies,
            'active' => $this->active,
            'position' => $this->position,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
