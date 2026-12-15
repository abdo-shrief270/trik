<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Where Trik sends a store's signed order events (#121).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $store_id
 * @property string $url
 * @property string $secret encrypted at rest, shown once
 * @property list<string> $events
 * @property bool $active
 * @property int $consecutive_failures
 * @property Carbon|null $last_delivery_at
 * @property string|null $created_by
 * @property Carbon $created_at
 */
final class WebhookEndpoint extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'commerce_webhook_endpoints';

    protected $fillable = ['store_id', 'url', 'secret', 'events', 'active', 'consecutive_failures', 'last_delivery_at', 'created_by'];

    protected $hidden = ['secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'events' => 'array', 'active' => 'boolean', 'consecutive_failures' => 'integer', 'last_delivery_at' => 'datetime'];
    }
}
