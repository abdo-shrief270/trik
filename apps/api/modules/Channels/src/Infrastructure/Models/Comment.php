<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A comment on a Facebook or Instagram post or ad (#274), with what was answered.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $account_id
 * @property string $channel facebook | instagram
 * @property string $comment_id
 * @property string|null $post_id
 * @property string|null $parent_id
 * @property string|null $author_id
 * @property string|null $author_name
 * @property string|null $text
 * @property string $status open | done
 * @property bool $is_hidden hidden on Meta (`hidden` would clash with Eloquent's $hidden)
 * @property string|null $rule_id
 * @property string|null $rule_outcome
 * @property Carbon|null $private_reply_at
 * @property string|null $private_reply_by
 * @property string|null $private_reply_text
 * @property string|null $private_reply_message_id
 * @property Carbon|null $public_reply_at
 * @property string|null $public_reply_by
 * @property string|null $public_reply_text
 * @property string|null $public_reply_id
 * @property Carbon $commented_at
 * @property Carbon|null $created_at
 */
final class Comment extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'channels_comments';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_hidden' => 'boolean',
            'private_reply_at' => 'datetime',
            'public_reply_at' => 'datetime',
            'commented_at' => 'datetime',
        ];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'channel' => $this->channel,
            'comment_id' => $this->comment_id,
            'post_id' => $this->post_id,
            'parent_id' => $this->parent_id,
            'author' => ['id' => $this->author_id, 'name' => $this->author_name],
            'text' => $this->text,
            'status' => $this->status,
            'hidden' => $this->is_hidden,
            'rule_id' => $this->rule_id,
            'rule_outcome' => $this->rule_outcome,
            'private_reply' => $this->private_reply_at === null ? null : [
                'at' => $this->private_reply_at->toIso8601String(), 'by' => $this->private_reply_by, 'text' => $this->private_reply_text, 'automatic' => $this->private_reply_by === null,
            ],
            'public_reply' => $this->public_reply_at === null ? null : [
                'at' => $this->public_reply_at->toIso8601String(), 'by' => $this->public_reply_by, 'text' => $this->public_reply_text, 'automatic' => $this->public_reply_by === null,
            ],
            'commented_at' => $this->commented_at->toIso8601String(),
        ];
    }
}
