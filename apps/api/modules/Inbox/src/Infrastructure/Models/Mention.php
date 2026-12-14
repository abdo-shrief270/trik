<?php

declare(strict_types=1);

namespace Modules\Inbox\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A team member mentioned in a note (#62).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $note_id
 * @property string $conversation_id
 * @property string $user_id
 * @property string $author_id
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 */
final class Mention extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'inbox_mentions';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
