<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An internal note on a conversation (#62): the team's, never sent to the customer.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $author_id
 * @property string $body
 * @property list<string> $mentions
 * @property Carbon|null $edited_at
 * @property Carbon $created_at
 */
final class Note extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /**
     * The author id of a note the AI agent wrote (its hand-off summary): not a person, so nobody can edit it, it mentions
     * nobody, and the API marks it `author_kind: ai_agent`. A fixed id no user can have (users get random v7 ids).
     */
    public const string AI_AGENT_AUTHOR = '00000000-0000-4000-8000-0000000000a1';

    protected $table = 'inbox_notes';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['edited_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /** @return list<string> */
    public function getMentionsAttribute(mixed $value): array
    {
        $raw = is_string($value) ? trim($value, '{}') : '';

        return $raw === '' ? [] : explode(',', $raw);
    }

    /** @param list<string> $ids */
    public function setMentionsAttribute(array $ids): void
    {
        $this->attributes['mentions'] = '{'.implode(',', $ids).'}';
    }

    /** @return 'user'|'ai_agent' */
    public function authorKind(): string
    {
        return $this->author_id === self::AI_AGENT_AUTHOR ? 'ai_agent' : 'user';
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'author_id' => $this->author_id,
            'author_kind' => $this->authorKind(),
            'body' => $this->body,
            'mentions' => $this->mentions,
            'edited_at' => $this->edited_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
