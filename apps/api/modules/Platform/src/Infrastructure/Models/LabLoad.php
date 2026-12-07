<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Models;

use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A System Lab load run (#439).
 *
 * @property string $id
 * @property string $environment_id
 * @property string $workspace_id
 * @property string $status queued, sending, draining, done, stopped, failed
 * @property string|null $started_by
 * @property array{rate: int, seconds: int, mix: array{text: int, statuses: int, orders: int}} $params
 * @property array<string, mixed> $state
 * @property list<array<string, int|float|null>> $series one point per second
 * @property array<string, mixed>|null $summary
 * @property string|null $stop_reason
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
final class LabLoad extends Model
{
    use HasUuids;
    use OnCatalog;

    public const array ACTIVE = ['queued', 'sending', 'draining'];

    protected $table = 'platform_lab_loads';

    protected $fillable = ['environment_id', 'workspace_id', 'status', 'started_by', 'params', 'state', 'series', 'summary', 'stop_reason', 'started_at', 'finished_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['params' => 'array', 'state' => 'array', 'series' => 'array', 'summary' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
