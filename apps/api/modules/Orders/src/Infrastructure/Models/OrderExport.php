<?php

declare(strict_types=1);

namespace Modules\Orders\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A CSV export of the orders list or the confirmation board (W3, W5).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $requested_by
 * @property string $kind orders|board
 * @property string $status queued|running|ready|failed|expired
 * @property array<string, mixed> $filters normalized (OrderListFilters, BoardFilters), emptied once the file is built
 * @property string $disk
 * @property string|null $path
 * @property int|null $size
 * @property int|null $rows
 * @property bool $with_phones the file has customers' phones in clear
 * @property bool $with_profit the file has the profit columns
 * @property string|null $error
 * @property Carbon|null $ready_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 */
final class OrderExport extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'orders_exports';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['filters' => 'array', 'size' => 'integer', 'rows' => 'integer', 'with_phones' => 'boolean', 'with_profit' => 'boolean', 'ready_at' => 'datetime', 'expires_at' => 'datetime'];
    }
}
