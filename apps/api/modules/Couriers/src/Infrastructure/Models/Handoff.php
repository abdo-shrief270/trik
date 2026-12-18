<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A bulk handoff (#195): many confirmed orders sent to couriers at once, each booked by its own job.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $account_id
 * @property string $status running | done
 * @property int $total
 * @property int $booked
 * @property int $failed
 * @property array<string, array<string, mixed>> $results order id => {status, tracking_number?, error?}
 * @property string|null $requested_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $finished_at
 */
final class Handoff extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'couriers_handoffs';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['results' => 'array', 'finished_at' => 'datetime', 'total' => 'integer', 'booked' => 'integer', 'failed' => 'integer'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        $results = [];
        foreach ($this->results as $orderId => $result) {
            $results[] = ['order_id' => $orderId, ...$result];
        }

        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'status' => $this->status,
            'total' => $this->total,
            'booked' => $this->booked,
            'failed' => $this->failed,
            'results' => $results,
            'created_at' => $this->created_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
