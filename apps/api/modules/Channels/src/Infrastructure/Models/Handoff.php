<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A website visitor's "continue on WhatsApp" (#275): its code rides in the wa.me message.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $identity_id
 * @property string $chat_link_id
 * @property string $code
 * @property string|null $contact_id
 * @property Carbon|null $claimed_at
 * @property Carbon $expires_at
 * @property Carbon $created_at
 */
final class Handoff extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'channels_handoffs';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['claimed_at' => 'datetime', 'expires_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
