<?php

declare(strict_types=1);

namespace Modules\Developer\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One event to one subscription (#285): attempts, the next try, the last answer (status and 290 characters).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $subscription_id
 * @property string $event
 * @property string $event_id
 * @property array<string, mixed> $payload
 * @property string $status pending | delivered | failed
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property int|null $response_status
 * @property string|null $response_excerpt
 * @property string|null $error
 * @property int|null $duration_ms
 * @property Carbon|null $delivered_at
 * @property Carbon $created_at
 */
final class WebhookDelivery extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'developer_webhook_deliveries';

    protected $fillable = ['subscription_id', 'event', 'event_id', 'payload', 'status', 'attempts', 'next_attempt_at', 'response_status', 'response_excerpt', 'error', 'duration_ms', 'delivered_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'array', 'attempts' => 'integer', 'next_attempt_at' => 'datetime', 'delivered_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }
}
