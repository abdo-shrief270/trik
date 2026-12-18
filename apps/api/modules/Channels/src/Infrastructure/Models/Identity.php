<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Channels\Domain\Channel;

/**
 * A person on one account: an Instagram-scoped id, a Page-scoped id or a website visitor.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $account_id
 * @property Channel $channel
 * @property string $external_id
 * @property string|null $name
 * @property string|null $username
 * @property string|null $contact_id the customer a person linked it to
 * @property string|null $linked_by
 * @property Carbon|null $linked_at
 * @property string|null $suggested_contact_id a WhatsApp hand-off's customer (#275)
 * @property Carbon|null $last_inbound_at
 * @property Carbon|null $created_at
 */
final class Identity extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'channels_identities';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['channel' => Channel::class, 'linked_at' => 'datetime', 'last_inbound_at' => 'datetime'];
    }
}
