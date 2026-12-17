<?php

declare(strict_types=1);

namespace Modules\Developer\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A webhook subscription (#285): an https address, its signing secret (encrypted, shown once) and the events it wants.
 * `source`: `app` (made in the seller app or the API), `hook` (a Zapier/Make/n8n REST hook, made with a key).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $url
 * @property string $secret
 * @property list<string> $events
 * @property string|null $description
 * @property string $source
 * @property string|null $key_id
 * @property bool $active
 * @property int $consecutive_failures
 * @property Carbon|null $failing_since
 * @property Carbon|null $disabled_at
 * @property string|null $disabled_reason
 * @property Carbon|null $last_delivery_at
 * @property string|null $created_by
 * @property Carbon $created_at
 */
final class WebhookSubscription extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'developer_webhook_subscriptions';

    protected $fillable = ['url', 'secret', 'events', 'description', 'source', 'key_id', 'active', 'consecutive_failures', 'failing_since', 'disabled_at', 'disabled_reason', 'last_delivery_at', 'created_by'];

    protected $hidden = ['secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'secret' => 'encrypted', 'events' => 'array', 'active' => 'boolean', 'consecutive_failures' => 'integer',
            'failing_since' => 'datetime', 'disabled_at' => 'datetime', 'last_delivery_at' => 'datetime', 'created_at' => 'datetime',
        ];
    }
}
